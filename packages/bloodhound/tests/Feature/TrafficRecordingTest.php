<?php

declare(strict_types=1);

// Job #394: bloodhound keeps its own traffic figures, so load is known rather
// than hunted for. This is the hot-path half: every announce and scrape is
// counted in Redis, in its UTC hour and minute, with refusals by code and
// distinct addresses and members of answered announces.

use Illuminate\Http\Request;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Marque\Bloodhound\Http\Middleware\RefuseBrowsers;
use Marque\Bloodhound\Services\TrafficRecorder;
use Marque\Bloodhound\Support\Refuse;
use Marque\Bloodhound\Tests\TestUser;
use Marque\Trove\Models\Torrent;

beforeEach(function () {
    Redis::connection(config('threepio.redis.connection', 'default'))->flushdb();
    config(['bloodhound.anti_cheat.enabled' => false]);

    $this->user = TestUser::create(['name' => 'Peer', 'email' => 'traffic@example.com', 'password' => 'password']);
    issueAnnounceKey($this->user, 'aaaabbbbccccddddeeeeffffgggghhhh');

    $this->torrent = Torrent::create([
        'name' => 'Traffic Torrent',
        'info_hash' => str_repeat('b', 40),
        'size' => 4_000_000_000,
        'user_id' => $this->user->id,
    ]);

    // 14:25:30 UTC: the hour bucket is 14:00, the minute bucket 14:25.
    $this->at = Carbon::parse('2026-12-02 14:25:30', 'UTC');
    $this->travelTo($this->at);
    $this->hour = TrafficRecorder::hourOf($this->at->getTimestamp());
});

/**
 * @param  array<string, mixed>  $overrides
 */
function trafficAnnounce(object $test, array $overrides = [], ?string $key = null): TestResponse
{
    $query = http_build_query(array_filter([
        'info_hash' => hex2bin($test->torrent->info_hash),
        'peer_id' => '-qB4210-aaaaaaaaaaaa',
        'port' => 51413,
        'uploaded' => 0,
        'downloaded' => 0,
        'left' => 0,
        'compact' => 1,
        ...$overrides,
    ], fn ($value) => $value !== null));

    return trackerRequest($test, '/announce/'.($key ?? 'aaaabbbbccccddddeeeeffffgggghhhh')."?{$query}");
}

function trafficHour(object $test): ?array
{
    return app(TrafficRecorder::class)->hour($test->hour);
}

it('counts an answered announce in its UTC hour and minute, with its address and member', function () {
    trafficAnnounce($this)->assertOk();

    expect(trafficHour($this))->toMatchArray([
        'announces' => 1,
        'scrapes' => 0,
        'refusals' => [],
        'distinct_ips' => 1,
        'distinct_members' => 1,
        'busiest_minute' => Carbon::parse('2026-12-02 14:25:00', 'UTC')->getTimestamp(),
        'busiest_minute_announces' => 1,
    ]);
});

it('counts a scrape', function () {
    trackerRequest($this, '/scrape/aaaabbbbccccddddeeeeffffgggghhhh?'.http_build_query(['info_hash' => hex2bin($this->torrent->info_hash)]))->assertOk();

    expect(trafficHour($this))->toMatchArray(['announces' => 0, 'scrapes' => 1]);
});

it('counts members and addresses once however often they announce', function () {
    trafficAnnounce($this)->assertOk();
    $this->travel(30)->minutes();
    trafficAnnounce($this)->assertOk();

    expect(trafficHour($this))->toMatchArray(['announces' => 2, 'distinct_ips' => 1, 'distinct_members' => 1]);
});

it('finds the busiest minute of the hour', function () {
    trafficAnnounce($this)->assertOk();                     // 14:25, one
    $this->travelTo(Carbon::parse('2026-12-02 14:40:05', 'UTC'));
    trafficAnnounce($this, ['event' => 'stopped'])->assertOk();
    trafficAnnounce($this, ['event' => 'started'])->assertOk();
    trafficAnnounce($this, ['event' => 'stopped'])->assertOk(); // 14:40, three

    expect(trafficHour($this))->toMatchArray([
        'announces' => 4,
        'busiest_minute' => Carbon::parse('2026-12-02 14:40:00', 'UTC')->getTimestamp(),
        'busiest_minute_announces' => 3,
    ]);
});

it('buckets by UTC whatever the app timezone, across a daylight-saving change', function () {
    // Sydney leaves DST at 03:00 local on 2027-04-04, so 02:00-03:00 local
    // happens twice. Two announces an hour apart, both at 02:30 on the wall,
    // are two hours: a bucket by local time would put both in one.
    //
    // Called with explicit instants rather than through the test clock:
    // Carbon's test clock, with the default timezone Sydney, resolves an
    // ambiguous wall time to the later instant, so it can't stand at the
    // first 02:30 at all. Real requests read the real clock.
    $first = Carbon::parse('2027-04-03 15:30:00', 'UTC')->getTimestamp(); // 02:30 AEDT
    $second = Carbon::parse('2027-04-03 16:30:00', 'UTC')->getTimestamp(); // 02:30 AEST

    config(['app.timezone' => 'Australia/Sydney']);
    date_default_timezone_set('Australia/Sydney');

    try {
        $recorder = app(TrafficRecorder::class);
        $recorder->record('announce', null, '203.0.113.7', 1, $first);
        $recorder->record('announce', null, '203.0.113.7', 1, $second);

        expect($recorder->hour(TrafficRecorder::hourOf($first))['announces'] ?? null)->toBe(1)
            ->and($recorder->hour(TrafficRecorder::hourOf($second))['announces'] ?? null)->toBe(1);
    } finally {
        date_default_timezone_set('UTC');
    }
});

it('counts a refusal by its code, and not as a member or address', function (array $overrides, ?string $key, string $code) {
    trafficAnnounce($this, $overrides, $key)->assertOk();

    expect(trafficHour($this))->toMatchArray([
        'announces' => 1,
        'refusals' => [$code => 1],
        'distinct_ips' => 0,
        'distinct_members' => 0,
    ]);
})->with([
    'unknown key' => [[], str_repeat('z', 32), 'unknown_key'],
    'missing parameter' => [['port' => null], null, 'bad_request'],
    'invalid port' => [['port' => 70000], null, 'bad_request'],
    'bad info_hash' => [['info_hash' => 'short'], null, 'bad_request'],
    'bad peer_id' => [['peer_id' => 'short'], null, 'bad_request'],
    'unregistered torrent' => [['info_hash' => hex2bin(str_repeat('c', 40))], null, 'unregistered_torrent'],
]);

it('counts a disabled account as account_disabled', function () {
    $this->user->forceFill(['status' => 'banned'])->save();

    trafficAnnounce($this)->assertOk();

    expect(trafficHour($this)['refusals'])->toBe(['account_disabled' => 1]);
});

it('counts a client outside the whitelist as client_not_allowed', function () {
    config(['bloodhound.client_validation.enabled' => true, 'bloodhound.client_validation.mode' => 'whitelist', 'bloodhound.whitelist' => []]);

    trafficAnnounce($this, ['peer_id' => '-XX0001-aaaaaaaaaaaa'])->assertOk();

    expect(trafficHour($this)['refusals'])->toBe(['client_not_allowed' => 1]);
});

it('counts a peer id another member holds as peer_id_clash', function () {
    trafficAnnounce($this)->assertOk();

    $other = makeTrackerUser('iiiijjjjkkkkllllmmmmnnnnoooopppp', 'other@example.com');
    trafficAnnounce($this, [], keyOf($other))->assertOk();

    expect(trafficHour($this)['refusals'])->toBe(['peer_id_clash' => 1]);
});

it('counts an announce inside the minimum gap as too_frequent', function () {
    config(['bloodhound.anti_cheat.enabled' => true, 'bloodhound.anti_cheat.min_announce_gap' => 60]);

    trafficAnnounce($this)->assertOk();
    $this->travel(10)->seconds();
    trafficAnnounce($this)->assertOk();

    expect(trafficHour($this)['refusals'])->toBe(['too_frequent' => 1]);
});

it('counts a blacklisted port as port_blacklisted', function () {
    config(['bloodhound.anti_cheat.enabled' => true, 'threepio.blacklisted_ports' => [6881]]);

    trafficAnnounce($this, ['port' => 6881])->assertOk();

    expect(trafficHour($this)['refusals'])->toBe(['port_blacklisted' => 1]);
});

it('counts the declined-family answer as an announce, not a refusal', function () {
    config(['bloodhound.address_families' => 'ipv6']);

    trafficAnnounce($this)->assertOk();

    expect(trafficHour($this))->toMatchArray(['announces' => 1, 'refusals' => []]);
});

it('counts a completion once, where the ledger counts it', function () {
    trafficAnnounce($this, ['left' => 1000, 'event' => 'started'])->assertOk();
    $this->travel(5)->minutes();
    trafficAnnounce($this, ['event' => 'completed'])->assertOk();
    $this->travel(1)->minutes();
    // A client re-sending `completed` within the cooldown: one download.
    trafficAnnounce($this, ['event' => 'completed', 'peer_id' => '-qB4210-bbbbbbbbbbbb'])->assertOk();

    expect($this->torrent->fresh()->times_completed)->toBe(1)
        ->and(trafficHour($this)['completions'])->toBe(1);
});

it('records nothing when turned off', function () {
    config(['bloodhound.traffic.enabled' => false]);

    trafficAnnounce($this)->assertOk();

    expect(trafficHour($this))->toBeNull();
});

it('answers the announce when Redis refuses the figures', function () {
    app()->instance(TrafficRecorder::class, new class extends TrafficRecorder
    {
        protected function redis(): Connection
        {
            throw new RuntimeException('Redis is down');
        }
    });

    $response = trafficAnnounce($this)->assertOk();

    expect(decodeTracker($response))->not->toHaveKey('failure reason');
});

it('never refuses from bloodhound without a code', function () {
    // Every refusal goes through Refuse::with(), which tags its code. One that
    // called TrackerResponse::error() directly would be counted unclassified.
    $offenders = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src')) as $file) {
        if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'Support/Refuse.php')) {
            continue;
        }

        if (str_contains(file_get_contents($file->getPathname()), 'TrackerResponse::error(')) {
            $offenders[] = $file->getFilename();
        }
    }

    expect($offenders)->toBe([]);
});

// Found by the independent check: threepio's BlockBrowsers refused a browser
// without a code, so every browser or crawler on an announce URL counted as
// unclassified. These requests keep BlockBrowsers on; trackerRequest() and
// trafficAnnounce() turn it off.
it('counts a browser turned away at the door as browser, not unclassified', function (array $headers) {
    $this->withHeaders($headers)->get('/announce/aaaabbbbccccddddeeeeffffgggghhhh')->assertOk();
    $this->withHeaders($headers)->get('/scrape/aaaabbbbccccddddeeeeffffgggghhhh')->assertOk();

    expect(trafficHour($this))->toMatchArray([
        'announces' => 1,
        'scrapes' => 1,
        'refusals' => ['browser' => 2],
    ]);
})->with([
    'browser user agent' => [['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0']],
    'cookie header' => [['User-Agent' => 'qBittorrent/4.5.0', 'Cookie' => 'session=x']],
]);

it('lets a real client past the browser check without a refusal code', function () {
    // Built by hand: the HTTP test client always sends Accept-Language and
    // Accept-Charset, which BlockBrowsers refuses, so it can't stand in for a
    // BitTorrent client here.
    $request = new Request(server: ['HTTP_USER_AGENT' => 'qBittorrent/4.5.0', 'REQUEST_URI' => '/announce/x']);
    $passed = false;

    app(RefuseBrowsers::class)->handle($request, function () use (&$passed) {
        $passed = true;

        return response('answered');
    });

    expect($passed)->toBeTrue()
        ->and(Refuse::codeOf($request))->toBeNull();
});

it('counts a client past the per-torrent client limit as client_limit', function () {
    config(['bloodhound.anti_cheat.enabled' => true, 'bloodhound.anti_cheat.max_clients_per_torrent' => 1]);

    trafficAnnounce($this)->assertOk();
    trafficAnnounce($this, ['peer_id' => '-qB4210-bbbbbbbbbbbb'])->assertOk();

    expect(trafficHour($this)['refusals'])->toBe(['client_limit' => 1]);
});
