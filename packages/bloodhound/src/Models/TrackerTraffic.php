<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/**
 * One hour or one day of the tracker's traffic (Job #394).
 *
 * Written only by TrafficSnapshots, through upsert, so it has no fillable
 * list. period_start is a UTC Unix timestamp; start() gives it as a date.
 *
 * On an hour row, peers, seeders, leechers and active_torrents are the swarm
 * as the fold saw it at the end of that hour, or null when the hour was
 * folded late and the swarm then is unknown. On a day row they are the
 * day's peaks across its hours.
 *
 * @property int $id
 * @property string $period
 * @property int $period_start
 * @property int $announces
 * @property int $scrapes
 * @property int $completions
 * @property int $refused
 * @property array<string, int>|null $refusals
 * @property int|null $distinct_ips
 * @property int|null $distinct_members
 * @property int|null $busiest_minute_at
 * @property int $busiest_minute_announces
 * @property int $busiest_minute_scrapes
 * @property int|null $peers
 * @property int|null $seeders
 * @property int|null $leechers
 * @property int|null $active_torrents
 */
class TrackerTraffic extends Model
{
    public const HOUR = 'hour';

    public const DAY = 'day';

    protected $table = 'tracker_traffic';

    protected function casts(): array
    {
        return [
            'period_start' => 'integer',
            'announces' => 'integer',
            'scrapes' => 'integer',
            'completions' => 'integer',
            'refused' => 'integer',
            'distinct_ips' => 'integer',
            'distinct_members' => 'integer',
            'busiest_minute_at' => 'integer',
            'busiest_minute_announces' => 'integer',
            'busiest_minute_scrapes' => 'integer',
            'peers' => 'integer',
            'seeders' => 'integer',
            'leechers' => 'integer',
            'active_torrents' => 'integer',
        ];
    }

    /**
     * Refusals by code, in code order. Sorted on read because MySQL's JSON
     * type stores object keys in its own order, not the order written.
     *
     * @return Attribute<array<string, int>, never>
     */
    protected function refusals(): Attribute
    {
        return Attribute::get(function (mixed $value): array {
            $decoded = is_string($value) ? json_decode($value, true) : $value;
            $refusals = array_map('intval', is_array($decoded) ? $decoded : []);
            ksort($refusals);

            return $refusals;
        });
    }

    public function start(): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestampUTC($this->period_start);
    }

    /**
     * @param  Builder<TrackerTraffic>  $query
     * @return Builder<TrackerTraffic>
     */
    public function scopeHours(Builder $query): Builder
    {
        return $query->where('period', self::HOUR);
    }

    /**
     * @param  Builder<TrackerTraffic>  $query
     * @return Builder<TrackerTraffic>
     */
    public function scopeDays(Builder $query): Builder
    {
        return $query->where('period', self::DAY);
    }
}
