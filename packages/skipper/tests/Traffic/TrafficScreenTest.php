<?php

declare(strict_types=1);

// Job #394: bloodhound's traffic figures, on an admin screen skipper hosts
// for it. Asserted through direct requests to the screen's URL.

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Marque\Bloodhound\Models\TrackerTraffic;
use Marque\Bloodhound\Services\TrafficRecorder;
use Marque\Skipper\Screens\Traffic;
use Marque\Skipper\Tests\TestUser;
use Marque\Trove\Enums\Role;
use Marque\Trove\Registry\AdminScreenRegistry;

beforeEach(function () {
    Redis::connection('default')->flushdb();
    $this->travelTo(Carbon::parse('2026-12-02 15:20:00', 'UTC'));
    $this->h14 = Carbon::parse('2026-12-02 14:00:00', 'UTC')->getTimestamp();
});

function trafficScreenRow(array $figures): TrackerTraffic
{
    return TrackerTraffic::query()->forceCreate([
        'refusals' => json_encode((object) ($figures['refusals'] ?? [])),
        ...array_diff_key($figures, ['refusals' => true]),
    ]);
}

function adminUser(Role $role = Role::Admin): TestUser
{
    return TestUser::factory()->create(['role' => $role->value]);
}

it('is registered when bloodhound is installed', function () {
    expect(app(AdminScreenRegistry::class)->find('bloodhound-traffic'))
        ->not->toBeNull()
        ->path->toBe('admin/traffic')
        ->minimumRole->toBe(Role::Admin);
});

it('shows an admin the hours, the days and the peaks', function () {
    trafficScreenRow(['period' => 'hour', 'period_start' => $this->h14, 'announces' => 7_200, 'busiest_minute_at' => $this->h14 + 600, 'busiest_minute_announces' => 300, 'peers' => 8_500, 'active_torrents' => 4_290, 'refused' => 5, 'refusals' => ['too_frequent' => 5]]);
    trafficScreenRow(['period' => 'day', 'period_start' => Carbon::parse('2026-12-02', 'UTC')->getTimestamp(), 'announces' => 70_000]);
    app(TrafficRecorder::class)->record('announce', null, '203.0.113.1', 1);

    $this->actingAs(adminUser())
        ->get('/admin/traffic')
        ->assertOk()
        ->assertSee('Traffic')
        ->assertSee('data-traffic-section="hours"', false)
        ->assertSee('data-traffic-section="days"', false)
        ->assertSee('7,200')
        ->assertSee('70,000')
        ->assertSee('5/s')            // busiest minute: 300 in 60 s
        ->assertSee('8,500')
        ->assertSee('too_frequent 5')
        ->assertSee('announces, 1 members', false);
});

it('says what to check when nothing has been recorded', function () {
    $this->actingAs(adminUser())
        ->get('/admin/traffic')
        ->assertOk()
        ->assertSee('data-traffic-empty', false)
        ->assertSee('bloodhound:fold-traffic');
});

it('refuses anyone below admin', function (Role $role) {
    $this->actingAs(adminUser($role))
        ->get('/admin/traffic')
        ->assertForbidden();
})->with([Role::User, Role::Uploader, Role::Moderator]);

it('sends a guest to sign in', function () {
    $this->get('/admin/traffic')->assertRedirect();
});

it('refuses a non-admin at the component too, since a Livewire update skips the route', function () {
    Livewire\Livewire::actingAs(adminUser(Role::Moderator))
        ->test(Traffic::class)
        ->assertForbidden();
});
