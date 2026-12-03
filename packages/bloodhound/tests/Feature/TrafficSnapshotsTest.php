<?php

declare(strict_types=1);

// Job #394: the hourly fold of the Redis traffic counters into
// tracker_traffic, one row an hour and one a day, kept independently of
// announce_log's retention.

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Marque\Bloodhound\Models\TrackerTraffic;
use Marque\Bloodhound\Services\TrafficRecorder;
use Marque\Bloodhound\Services\TrafficSnapshots;
use Marque\Bloodhound\Support\RefusalCode;
use Marque\Bloodhound\Tests\TestUser;
use Marque\Trove\Models\Torrent;

beforeEach(function () {
    Redis::connection(config('threepio.redis.connection', 'default'))->flushdb();

    // The fold runs at 15:00:30 UTC; the hour just ended is 14:00.
    $this->now = Carbon::parse('2026-12-02 15:00:30', 'UTC');
    $this->travelTo($this->now);
    $this->hour = Carbon::parse('2026-12-02 14:00:00', 'UTC')->getTimestamp();
    $this->day = Carbon::parse('2026-12-02 00:00:00', 'UTC')->getTimestamp();
    $this->recorder = app(TrafficRecorder::class);

    $owner = TestUser::create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'password']);
    foreach ([[10, 2], [3, 0], [0, 0]] as $i => [$seeders, $leechers]) {
        Torrent::query()->forceCreate([
            'name' => "Torrent {$i}", 'info_hash' => sha1("traffic{$i}"), 'size' => 1_000,
            'user_id' => $owner->id, 'seeders' => $seeders, 'leechers' => $leechers,
        ]);
    }
});

function trafficAt(int $at, string $kind = 'announce', ?RefusalCode $refusal = null, ?string $ip = '203.0.113.1', int|string|null $member = 1): void
{
    app(TrafficRecorder::class)->record($kind, $refusal, $refusal === null ? $ip : null, $refusal === null ? $member : null, $at);
}

it('folds the hour just ended into a row, with the swarm as it stands', function () {
    trafficAt($this->hour + 60, ip: '203.0.113.1', member: 1);
    trafficAt($this->hour + 61, ip: '203.0.113.2', member: 2);
    trafficAt($this->hour + 62, ip: '203.0.113.2', member: 2);
    trafficAt($this->hour + 600, 'scrape', ip: null, member: null);
    trafficAt($this->hour + 700, refusal: RefusalCode::TooFrequent);
    trafficAt($this->hour + 701, refusal: RefusalCode::TooFrequent);
    trafficAt($this->hour + 702, refusal: RefusalCode::UnknownKey);

    expect(app(TrafficSnapshots::class)->run())->toBe(1);

    $row = TrackerTraffic::query()->hours()->where('period_start', $this->hour)->sole();

    expect($row->only([
        'announces', 'scrapes', 'refused', 'refusals', 'distinct_ips', 'distinct_members',
        'busiest_minute_at', 'busiest_minute_announces', 'busiest_minute_scrapes',
        'peers', 'seeders', 'leechers', 'active_torrents',
    ]))->toBe([
        'announces' => 6,
        'scrapes' => 1,
        'refused' => 3,
        'refusals' => ['too_frequent' => 2, 'unknown_key' => 1],
        'distinct_ips' => 2,
        'distinct_members' => 2,
        'busiest_minute_at' => $this->hour + 60,
        'busiest_minute_announces' => 3,
        'busiest_minute_scrapes' => 1,
        'peers' => 15,
        'seeders' => 13,
        'leechers' => 2,
        'active_torrents' => 2,
    ]);
});

it('rewrites rather than adds when run twice', function () {
    trafficAt($this->hour + 60);

    app(TrafficSnapshots::class)->run();
    app(TrafficSnapshots::class)->run();

    expect(TrackerTraffic::query()->hours()->count())->toBe(1)
        ->and(TrackerTraffic::query()->hours()->sole()->announces)->toBe(1);
});

it('writes a silent hour as zeros, not a gap', function () {
    app(TrafficSnapshots::class)->run();

    expect(TrackerTraffic::query()->hours()->where('period_start', $this->hour)->sole())
        ->announces->toBe(0)
        ->peers->toBe(15);
});

it('catches up an hour a missed run left behind, without inventing its swarm', function () {
    $missed = $this->hour - 3 * 3_600;
    trafficAt($missed + 60);

    app(TrafficSnapshots::class)->run();

    expect(TrackerTraffic::query()->hours()->where('period_start', $missed)->sole())
        ->announces->toBe(1)
        ->peers->toBeNull();
});

it('keeps an hour\'s swarm when a later run re-folds it', function () {
    trafficAt($this->hour + 60);
    app(TrafficSnapshots::class)->run();

    Torrent::query()->update(['seeders' => 0, 'leechers' => 0]);
    trafficAt($this->hour + 120);
    $this->travel(1)->hours();
    app(TrafficSnapshots::class)->run();

    expect(TrackerTraffic::query()->hours()->where('period_start', $this->hour)->sole())
        ->announces->toBe(2)
        ->peers->toBe(15);
});

it('writes the day from its hours, with distinct counts from the day itself and the day\'s peaks', function () {
    $earlier = $this->hour - 3_600;
    trafficAt($earlier + 60, ip: '203.0.113.1', member: 1);
    trafficAt($this->hour + 60, ip: '203.0.113.1', member: 1);
    trafficAt($this->hour + 61, ip: '203.0.113.2', member: 2);
    trafficAt($this->hour + 62, refusal: RefusalCode::TooFrequent);

    $this->travelTo(Carbon::parse('2026-12-02 14:00:30', 'UTC'));
    app(TrafficSnapshots::class)->run();
    $this->travelTo($this->now);
    app(TrafficSnapshots::class)->run();

    $day = TrackerTraffic::query()->days()->where('period_start', $this->day)->sole();

    expect($day->only(['announces', 'refused', 'refusals', 'distinct_ips', 'distinct_members', 'busiest_minute_announces', 'peers']))->toBe([
        'announces' => 4,
        'refused' => 1,
        'refusals' => ['too_frequent' => 1],
        // Two addresses and two members across the day: hourly distinct
        // counts (1 and 2) would add up to 3.
        'distinct_ips' => 2,
        'distinct_members' => 2,
        'busiest_minute_announces' => 3,
        'peers' => 15,
    ]);
});

it('keeps rows forever by default, and prunes past retention_days when set', function () {
    TrackerTraffic::query()->forceCreate(['period' => 'hour', 'period_start' => $this->hour - 400 * 86_400]);

    app(TrafficSnapshots::class)->run();
    expect(TrackerTraffic::query()->where('period_start', $this->hour - 400 * 86_400)->exists())->toBeTrue();

    config(['bloodhound.traffic.retention_days' => 365]);
    app(TrafficSnapshots::class)->run();
    expect(TrackerTraffic::query()->where('period_start', $this->hour - 400 * 86_400)->exists())->toBeFalse();
});

it('is scheduled hourly, after sync-swarm-counts', function () {
    $commands = collect(app(Schedule::class)->events())
        ->map(fn ($event) => $event->command)
        ->filter()
        ->values();

    $sync = $commands->search(fn ($c) => str_contains($c, 'bloodhound:sync-swarm-counts'));
    $fold = $commands->search(fn ($c) => str_contains($c, 'bloodhound:fold-traffic'));

    expect($fold)->not->toBeFalse()
        ->and($fold)->toBeGreaterThan($sync)
        ->and(app(Schedule::class)->events()[$fold]->expression)->toBe('0 * * * *');
});

it('folds from the command', function () {
    trafficAt($this->hour + 60);

    $this->artisan('bloodhound:fold-traffic')->expectsOutputToContain('Folded')->assertSuccessful();

    expect(TrackerTraffic::query()->hours()->count())->toBe(1);
});
