<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Services;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Marque\Bloodhound\Support\RefusalCode;
use Throwable;

/**
 * Counts the tracker's own traffic in Redis, for the hourly figures (Job #394).
 *
 * What one request costs: one pipeline, a single round trip, of a few
 * HINCRBY/PFADD/EXPIRE commands. Buckets are UTC epoch hours, minutes and
 * days, never the app's timezone, so a daylight-saving change can't fold two
 * hours into one or open a gap.
 *
 * Keys, under threepio's prefix, each kept three days so a fold that missed
 * a run or two can still catch up:
 *
 * - traffic:h:{hour}      hash: announces, scrapes, completions, refused:{code}
 * - traffic:m:{minute}    hash: announces, scrapes (for the busiest minute)
 * - traffic:ip:h:{hour}   HyperLogLog of answered announcers' addresses
 * - traffic:ip:d:{day}    the same, for the UTC day
 * - traffic:mem:h:{hour}  HyperLogLog of members whose announce was answered
 * - traffic:mem:d:{day}   the same, for the UTC day
 *
 * Distinct counts are HyperLogLog: 12 KB a key whatever the swarm's size, with
 * a standard error of 0.81%. A day's distinct count has its own key because
 * hourly distinct counts can't be added up.
 *
 * Nothing here may fail or slow an announce. A Redis error loses the figure
 * and is reported once per process; the announce has already been answered.
 */
class TrafficRecorder
{
    public const TTL = 259_200;

    private static bool $reported = false;

    /**
     * Count one announce or scrape.
     *
     * @param  'announce'|'scrape'  $kind
     * @param  RefusalCode|null  $refusal  why it was refused, or null if answered
     * @param  string|null  $ip  an answered announcer's address
     * @param  int|string|null  $member  an answered announcer's user id
     * @param  int|null  $at  when, as a Unix timestamp; now if null
     */
    public function record(string $kind, ?RefusalCode $refusal, ?string $ip = null, int|string|null $member = null, ?int $at = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        $at ??= now()->getTimestamp();
        [$hour, $minute, $day] = [self::hourOf($at), intdiv($at, 60) * 60, intdiv($at, 86_400) * 86_400];
        $field = $kind === 'scrape' ? 'scrapes' : 'announces';
        $prefix = $this->prefix();

        $this->safely(function (Connection $redis) use ($refusal, $ip, $member, $hour, $minute, $day, $field, $prefix): void {
            $redis->pipeline(function ($pipe) use ($refusal, $ip, $member, $hour, $minute, $day, $field, $prefix): void {
                $hourKey = "{$prefix}traffic:h:{$hour}";
                $minuteKey = "{$prefix}traffic:m:{$minute}";

                $pipe->hincrby($hourKey, $field, 1);
                $pipe->hincrby($minuteKey, $field, 1);

                if ($refusal !== null) {
                    $pipe->hincrby($hourKey, 'refused:'.$refusal->value, 1);
                }

                $pipe->expire($hourKey, self::TTL);
                $pipe->expire($minuteKey, self::TTL);

                foreach (['ip' => $ip, 'mem' => $member] as $name => $value) {
                    if ($value === null || $value === '') {
                        continue;
                    }

                    foreach (["{$prefix}traffic:{$name}:h:{$hour}", "{$prefix}traffic:{$name}:d:{$day}"] as $key) {
                        $pipe->pfadd($key, [(string) $value]);
                        $pipe->expire($key, self::TTL);
                    }
                }
            });
        });
    }

    /**
     * Count a completion the ledger counted: called where a torrent's
     * times_completed actually moves, so a client re-sending `completed`
     * isn't counted twice.
     */
    public function completion(): void
    {
        if (! $this->enabled()) {
            return;
        }

        $hourKey = $this->prefix().'traffic:h:'.self::hourOf(now()->getTimestamp());

        $this->safely(function (Connection $redis) use ($hourKey): void {
            $redis->pipeline(function ($pipe) use ($hourKey): void {
                $pipe->hincrby($hourKey, 'completions', 1);
                $pipe->expire($hourKey, self::TTL);
            });
        });
    }

    /**
     * Everything counted in one UTC hour, or null if nothing was (or the
     * keys have expired).
     *
     * @return array{announces: int, scrapes: int, completions: int, refusals: array<string, int>, distinct_ips: int, distinct_members: int, busiest_minute: ?int, busiest_minute_announces: int, busiest_minute_scrapes: int}|null
     */
    public function hour(int $hourStart): ?array
    {
        $prefix = $this->prefix();
        $redis = $this->redis();

        $counts = $redis->hgetall("{$prefix}traffic:h:{$hourStart}") ?: [];

        if ($counts === []) {
            return null;
        }

        $minutes = $redis->pipeline(function ($pipe) use ($prefix, $hourStart): void {
            for ($m = 0; $m < 60; $m++) {
                $pipe->hgetall($prefix.'traffic:m:'.($hourStart + $m * 60));
            }
        });

        // The busiest minute is the one with the most announces; scrapes'
        // busiest minute is reported beside it, wherever it fell.
        $busiest = null;
        $busiestAnnounces = 0;
        $busiestScrapes = 0;

        foreach ($minutes as $m => $minute) {
            $announces = (int) (($minute ?: [])['announces'] ?? 0);
            $scrapes = (int) (($minute ?: [])['scrapes'] ?? 0);

            if ($announces > $busiestAnnounces) {
                [$busiest, $busiestAnnounces] = [$hourStart + $m * 60, $announces];
            }

            $busiestScrapes = max($busiestScrapes, $scrapes);
        }

        $refusals = [];

        foreach ($counts as $field => $value) {
            if (str_starts_with((string) $field, 'refused:')) {
                $refusals[substr((string) $field, 8)] = (int) $value;
            }
        }

        ksort($refusals);

        return [
            'announces' => (int) ($counts['announces'] ?? 0),
            'scrapes' => (int) ($counts['scrapes'] ?? 0),
            'completions' => (int) ($counts['completions'] ?? 0),
            'refusals' => $refusals,
            'distinct_ips' => (int) $redis->pfcount("{$prefix}traffic:ip:h:{$hourStart}"),
            'distinct_members' => (int) $redis->pfcount("{$prefix}traffic:mem:h:{$hourStart}"),
            'busiest_minute' => $busiest,
            'busiest_minute_announces' => $busiestAnnounces,
            'busiest_minute_scrapes' => $busiestScrapes,
        ];
    }

    /**
     * Distinct addresses and members across one UTC day.
     *
     * @return array{distinct_ips: int, distinct_members: int}
     */
    public function day(int $dayStart): array
    {
        $prefix = $this->prefix();
        $redis = $this->redis();

        return [
            'distinct_ips' => (int) $redis->pfcount("{$prefix}traffic:ip:d:{$dayStart}"),
            'distinct_members' => (int) $redis->pfcount("{$prefix}traffic:mem:d:{$dayStart}"),
        ];
    }

    public static function hourOf(int $timestamp): int
    {
        return intdiv($timestamp, 3_600) * 3_600;
    }

    protected function redis(): Connection
    {
        return Redis::connection(config('threepio.redis.connection', 'default'));
    }

    private function prefix(): string
    {
        return (string) config('threepio.redis.prefix', 'marque:');
    }

    private function enabled(): bool
    {
        return (bool) config('bloodhound.traffic.enabled', true);
    }

    /**
     * @param  callable(Connection): void  $write
     */
    private function safely(callable $write): void
    {
        try {
            $write($this->redis());
        } catch (Throwable $e) {
            // Once per process: a Redis that is down fails every request, and
            // a report per announce would bury the log it is reported to.
            if (! self::$reported) {
                self::$reported = true;
                report($e);
            }
        }
    }
}
