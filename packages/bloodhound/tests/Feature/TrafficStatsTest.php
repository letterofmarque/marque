<?php

declare(strict_types=1);

// Job #394: bloodhound:stats shows recent hours and days from tracker_traffic,
// with the peaks, so an operator sees how bad it got and not only averages.

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Redis;
use Marque\Bloodhound\Models\TrackerTraffic;
use Marque\Bloodhound\Services\TrafficRecorder;
use Marque\Bloodhound\Services\TrafficReport;

beforeEach(function () {
    Redis::connection(config('threepio.redis.connection', 'default'))->flushdb();

    $this->travelTo(Carbon::parse('2026-12-02 15:20:00', 'UTC'));
    $this->h14 = Carbon::parse('2026-12-02 14:00:00', 'UTC')->getTimestamp();
    $this->h13 = $this->h14 - 3_600;
    $this->day = Carbon::parse('2026-12-02 00:00:00', 'UTC')->getTimestamp();
});

function trafficRow(string $period, int $start, array $figures = []): TrackerTraffic
{
    return TrackerTraffic::query()->forceCreate([
        'period' => $period,
        'period_start' => $start,
        'refusals' => json_encode((object) ($figures['refusals'] ?? [])),
        ...array_diff_key($figures, ['refusals' => true]),
    ]);
}

it('says what to check when nothing has been recorded', function () {
    $this->artisan('bloodhound:stats')
        ->expectsOutputToContain('No traffic recorded yet')
        ->assertSuccessful();
});

it('shows recent hours with their rates, and the peaks across them', function () {
    trafficRow('hour', $this->h13, ['announces' => 7_200, 'busiest_minute_at' => $this->h13 + 600, 'busiest_minute_announces' => 300, 'peers' => 8_400, 'refusals' => ['too_frequent' => 4]]);
    trafficRow('hour', $this->h14, ['announces' => 3_600, 'busiest_minute_at' => $this->h14 + 60, 'busiest_minute_announces' => 120, 'peers' => 8_500, 'refusals' => ['too_frequent' => 1, 'unknown_key' => 9]]);

    $this->artisan('bloodhound:stats')
        ->expectsOutputToContain('Busiest minute: Wed 2 Dec 13:10, 300 announces (5/s).')
        ->expectsOutputToContain('Busiest hour: Wed 2 Dec 13:00, 7,200 announces (2/s).')
        ->expectsOutputToContain('Most peers: 8,500.')
        ->expectsOutputToContain('Refused: unknown_key 9, too_frequent 5.')
        ->assertSuccessful();
});

it('shows times in the app timezone', function () {
    config(['app.timezone' => 'Australia/Sydney']);
    trafficRow('hour', $this->h14, ['announces' => 60, 'busiest_minute_at' => $this->h14 + 60, 'busiest_minute_announces' => 6]);

    // 14:01 UTC is 01:01 the next day in Sydney (AEDT, +11).
    $this->artisan('bloodhound:stats')
        ->expectsOutputToContain('Times in Australia/Sydney.')
        ->expectsOutputToContain('Busiest minute: Thu 3 Dec 01:01, 6 announces (0.1/s).')
        ->assertSuccessful();
});

it('shows the hour in progress from the live counters', function () {
    app(TrafficRecorder::class)->record('announce', null, '203.0.113.1', 1);
    app(TrafficRecorder::class)->record('announce', null, '203.0.113.2', 2);

    $this->artisan('bloodhound:stats')
        ->expectsOutputToContain('This hour so far (from 15:00): 2 announces, 0 scrapes, 0 refused, 2 members')
        ->assertSuccessful();
});

it('prints JSON for scripts', function () {
    trafficRow('hour', $this->h14, ['announces' => 10, 'refusals' => ['unknown_key' => 2]]);
    trafficRow('day', $this->day, ['announces' => 10]);

    Artisan::call('bloodhound:stats', ['--json' => true]);
    $json = json_decode(Artisan::output(), true);

    expect($json['hours'])->toHaveCount(1)
        ->and($json['hours'][0])->toMatchArray(['period_start' => $this->h14, 'announces' => 10, 'refusals' => ['unknown_key' => 2], 'start' => '2026-12-02T14:00:00+00:00'])
        ->and($json['days'])->toHaveCount(1);
});

it('limits to the hours and days asked for', function () {
    trafficRow('hour', $this->h14 - 30 * 3_600, ['announces' => 1]);
    trafficRow('hour', $this->h14, ['announces' => 2]);
    trafficRow('day', $this->day - 20 * 86_400, ['announces' => 1]);
    trafficRow('day', $this->day, ['announces' => 2]);

    $report = app(TrafficReport::class);

    expect($report->hours(24)->pluck('announces')->all())->toBe([2])
        ->and($report->hours(48)->pluck('announces')->all())->toBe([1, 2])
        ->and($report->days(14)->pluck('announces')->all())->toBe([2])
        ->and($report->days(30)->pluck('announces')->all())->toBe([1, 2]);
});

it('rates today over the part of it so far, and labels days by their local start', function () {
    config(['app.timezone' => 'Australia/Sydney']);
    // 15:20 UTC: today is 55,200 seconds old, so 55,200 announces is 1/s, not 0.64.
    trafficRow('day', $this->day, ['announces' => 55_200]);

    Artisan::call('bloodhound:stats');
    $output = Artisan::output();

    expect($output)->toContain('UTC days, shown from their local start')
        ->toMatch('/\|\s*Wed 2 Dec 11:00\s*\|\s*55,200\s*\|\s*1\s*\|/');
});
