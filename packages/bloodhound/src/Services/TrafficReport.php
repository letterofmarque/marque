<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Services;

use Illuminate\Support\Collection;
use Marque\Bloodhound\Models\TrackerTraffic;

/**
 * The read side of the traffic figures (Job #394): what bloodhound:stats
 * prints and what an admin screen shows. Nothing else should query
 * tracker_traffic or the Redis counters directly.
 *
 * Rows come back oldest first. Rates are per second over the period, and
 * the peaks are the busiest hour and minute across the rows asked for, so
 * an operator sees how bad it got, not only how it averaged.
 */
class TrafficReport
{
    public function __construct(
        private readonly TrafficRecorder $recorder,
    ) {}

    /**
     * The last $count complete hours that have rows.
     *
     * @return Collection<int, TrackerTraffic>
     */
    public function hours(int $count = 24, ?int $now = null): Collection
    {
        $since = TrafficRecorder::hourOf($now ?? now()->getTimestamp()) - max(1, $count) * 3_600;

        return TrackerTraffic::query()->hours()
            ->where('period_start', '>=', $since)
            ->orderBy('period_start')
            ->get();
    }

    /**
     * The last $count UTC days that have rows, today (so far) included.
     *
     * @return Collection<int, TrackerTraffic>
     */
    public function days(int $count = 14, ?int $now = null): Collection
    {
        $today = intdiv($now ?? now()->getTimestamp(), 86_400) * 86_400;

        return TrackerTraffic::query()->days()
            ->where('period_start', '>', $today - max(1, $count) * 86_400)
            ->orderBy('period_start')
            ->get();
    }

    /**
     * The hour in progress, from the live counters, or null if nothing has
     * been counted in it yet.
     *
     * @return array{period_start: int, announces: int, scrapes: int, completions: int, refusals: array<string, int>, distinct_ips: int, distinct_members: int, busiest_minute: ?int, busiest_minute_announces: int, busiest_minute_scrapes: int}|null
     */
    public function currentHour(?int $now = null): ?array
    {
        $hour = TrafficRecorder::hourOf($now ?? now()->getTimestamp());
        $counts = $this->recorder->hour($hour);

        return $counts === null ? null : ['period_start' => $hour] + $counts;
    }

    /**
     * The worst moments across some rows.
     *
     * @param  Collection<int, TrackerTraffic>  $rows
     * @return array{busiest_hour: ?TrackerTraffic, busiest_minute_at: ?int, busiest_minute_announces: int, peak_peers: ?int, announces: int, refusals: array<string, int>}
     */
    public function peaks(Collection $rows): array
    {
        $busiestMinute = $rows->sortByDesc('busiest_minute_announces')->first();
        $refusals = [];

        foreach ($rows as $row) {
            foreach ($row->refusals as $code => $n) {
                $refusals[$code] = ($refusals[$code] ?? 0) + $n;
            }
        }

        arsort($refusals);

        return [
            'busiest_hour' => $rows->where('period', TrackerTraffic::HOUR)->sortByDesc('announces')->first(),
            'busiest_minute_at' => $busiestMinute?->busiest_minute_at,
            'busiest_minute_announces' => (int) ($busiestMinute->busiest_minute_announces ?? 0),
            'peak_peers' => $rows->max('peers'),
            'announces' => (int) $rows->sum('announces'),
            'refusals' => $refusals,
        ];
    }

    /**
     * Requests a second, over a period of $seconds.
     */
    public static function perSecond(int $count, int $seconds): float
    {
        return $seconds > 0 ? round($count / $seconds, 2) : 0.0;
    }
}
