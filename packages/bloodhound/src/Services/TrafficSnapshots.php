<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Services;

use Marque\Bloodhound\Models\TrackerTraffic;
use Marque\Trove\Models\Torrent;

/**
 * Folds the Redis traffic counters into tracker_traffic (Job #394).
 *
 * Run hourly. Each run upserts every complete hour of the last
 * CATCH_UP_HOURS whose counters are still in Redis, so a run or two missed
 * catches up and a second run in the same hour rewrites rows rather than
 * counting twice. Then it rewrites the day row of every day it touched, from
 * that day's hour rows, so today's row is always current.
 *
 * The swarm (peers, seeders, leechers, active torrents) is read from the
 * torrents table, which sync-swarm-counts corrects hourly just before this
 * runs, and only written for the hour that has just ended: an hour folded
 * late gets null, not today's swarm.
 */
class TrafficSnapshots
{
    public const CATCH_UP_HOURS = 48;

    public function __construct(
        private readonly TrafficRecorder $recorder,
    ) {}

    /**
     * Fold up to now. Returns the number of hour rows written.
     */
    public function run(?int $now = null): int
    {
        $now ??= now()->getTimestamp();
        $justEnded = TrafficRecorder::hourOf($now) - 3_600;
        $written = 0;
        $days = [];

        for ($hour = $justEnded - (self::CATCH_UP_HOURS - 1) * 3_600; $hour <= $justEnded; $hour += 3_600) {
            if ($this->foldHour($hour, observeSwarm: $hour === $justEnded)) {
                $written++;
                $days[intdiv($hour, 86_400) * 86_400] = true;
            }
        }

        foreach (array_keys($days) as $day) {
            $this->foldDay($day);
        }

        $this->prune($now);

        return $written;
    }

    /**
     * Write one hour's row. An hour whose counters are gone writes nothing,
     * except the hour just ended, which is written even when it was silent:
     * a tracker nobody announced to for an hour is a figure, not a gap.
     */
    public function foldHour(int $hourStart, bool $observeSwarm): bool
    {
        $counts = $this->recorder->hour($hourStart);

        if ($counts === null && ! $observeSwarm) {
            return false;
        }

        $counts ??= [
            'announces' => 0, 'scrapes' => 0, 'completions' => 0, 'refusals' => [],
            'distinct_ips' => 0, 'distinct_members' => 0,
            'busiest_minute' => null, 'busiest_minute_announces' => 0, 'busiest_minute_scrapes' => 0,
        ];

        $row = [
            'period' => TrackerTraffic::HOUR,
            'period_start' => $hourStart,
            'announces' => $counts['announces'],
            'scrapes' => $counts['scrapes'],
            'completions' => $counts['completions'],
            'refused' => array_sum($counts['refusals']),
            'refusals' => json_encode((object) $counts['refusals']),
            'distinct_ips' => $counts['distinct_ips'],
            'distinct_members' => $counts['distinct_members'],
            'busiest_minute_at' => $counts['busiest_minute'],
            'busiest_minute_announces' => $counts['busiest_minute_announces'],
            'busiest_minute_scrapes' => $counts['busiest_minute_scrapes'],
        ];

        $update = array_keys($row);

        if ($observeSwarm) {
            $row += $this->swarm();
            $update = array_keys($row);
        }

        $row['created_at'] = $row['updated_at'] = now();
        $update[] = 'updated_at';

        // Never overwrite an hour's swarm on a later fold: only the fold at
        // the end of the hour saw it.
        TrackerTraffic::query()->upsert([$row], ['period', 'period_start'], array_values(array_diff($update, ['period', 'period_start'])));

        return true;
    }

    /**
     * Rewrite one UTC day's row from its hour rows. Distinct counts come from
     * the day's own HyperLogLog while Redis still has it (hourly distinct
     * counts can't be added up); once it has expired, the stored figure stays.
     */
    public function foldDay(int $dayStart): void
    {
        $hours = TrackerTraffic::query()->hours()
            ->where('period_start', '>=', $dayStart)
            ->where('period_start', '<', $dayStart + 86_400)
            ->get();

        if ($hours->isEmpty()) {
            return;
        }

        $refusals = [];

        foreach ($hours as $hour) {
            foreach ($hour->refusals ?? [] as $code => $n) {
                $refusals[$code] = ($refusals[$code] ?? 0) + (int) $n;
            }
        }

        ksort($refusals);

        $busiest = $hours->sortByDesc('busiest_minute_announces')->first();
        $distinct = $this->recorder->day($dayStart);
        $existing = TrackerTraffic::query()->days()->where('period_start', $dayStart)->first();
        $keepDistinct = $distinct['distinct_ips'] === 0 && $existing !== null;

        TrackerTraffic::query()->upsert([[
            'period' => TrackerTraffic::DAY,
            'period_start' => $dayStart,
            'announces' => (int) $hours->sum('announces'),
            'scrapes' => (int) $hours->sum('scrapes'),
            'completions' => (int) $hours->sum('completions'),
            'refused' => array_sum($refusals),
            'refusals' => json_encode((object) $refusals),
            'distinct_ips' => $keepDistinct ? $existing->distinct_ips : $distinct['distinct_ips'],
            'distinct_members' => $keepDistinct ? $existing->distinct_members : $distinct['distinct_members'],
            'busiest_minute_at' => $busiest?->busiest_minute_at,
            'busiest_minute_announces' => (int) $hours->max('busiest_minute_announces'),
            'busiest_minute_scrapes' => (int) $hours->max('busiest_minute_scrapes'),
            'peers' => $hours->max('peers'),
            'seeders' => $hours->max('seeders'),
            'leechers' => $hours->max('leechers'),
            'active_torrents' => $hours->max('active_torrents'),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['period', 'period_start'], [
            'announces', 'scrapes', 'completions', 'refused', 'refusals', 'distinct_ips', 'distinct_members',
            'busiest_minute_at', 'busiest_minute_announces', 'busiest_minute_scrapes',
            'peers', 'seeders', 'leechers', 'active_torrents', 'updated_at',
        ]);
    }

    /**
     * Drop rows older than bloodhound.traffic.retention_days. Null, the
     * default, keeps them forever: at ~250 bytes a row it is about 2 MB a year.
     */
    public function prune(?int $now = null): int
    {
        $days = config('bloodhound.traffic.retention_days');

        if ($days === null || $days === '' || (int) $days <= 0) {
            return 0;
        }

        $cutoff = ($now ?? now()->getTimestamp()) - (int) $days * 86_400;

        return TrackerTraffic::query()->where('period_start', '<', $cutoff)->delete();
    }

    /**
     * The swarm now: one aggregate over torrents, portable to every engine.
     *
     * @return array{peers: int, seeders: int, leechers: int, active_torrents: int}
     */
    private function swarm(): array
    {
        $row = Torrent::query()->toBase()
            ->selectRaw('COALESCE(SUM(seeders), 0) AS seeders, COALESCE(SUM(leechers), 0) AS leechers')
            ->selectRaw('SUM(CASE WHEN seeders + leechers > 0 THEN 1 ELSE 0 END) AS active')
            ->first();

        $seeders = (int) ($row->seeders ?? 0);
        $leechers = (int) ($row->leechers ?? 0);

        return [
            'peers' => $seeders + $leechers,
            'seeders' => $seeders,
            'leechers' => $leechers,
            'active_torrents' => (int) ($row->active ?? 0),
        ];
    }
}
