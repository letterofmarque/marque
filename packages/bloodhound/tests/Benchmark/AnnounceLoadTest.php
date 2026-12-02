<?php

declare(strict_types=1);

// Job #393: would bloodhound hold up under a real tracker's load? The shape
// is TYT's open opentracker over 37.5 days (HC, 2026-12-02): ~4,300 torrents,
// ~8,500 peers (97% seeds), ~6.4 announces/s with an 1800 s interval, but a
// large share of clients re-announcing every ~10 minutes, ~1,870 completions
// a day. Peaks weren't measured.
//
// This replays an hour of that through the real HTTP kernel, in process
// (routing, middleware, bencoding, Redis, the announce_log write), then folds
// the ledger, and reports throughput, latency, Redis memory and table growth.
// It runs outside the per-test transaction, so rows commit as they would.
//
// Not part of the suite: tests/Benchmark is in no phpunit.xml testsuite, and
// it skips unless asked for. On the local stack (docker compose up -d mysql):
//
//   cd packages/bloodhound
//   BLOODHOUND_BENCH=1 DB_CONNECTION=mysql DB_PORT=13306 PAO_DISABLE=1 \
//       php8.5 vendor/bin/pest tests/Benchmark
//
// BENCH_SCALE (default 1) multiplies the swarm; BENCH_REPORT names the JSON
// report (default: the system temp dir).

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Marque\Bloodhound\Models\AnnounceKey;
use Marque\Bloodhound\Models\AnnounceLog;
use Marque\Bloodhound\Tests\TestUser;
use Marque\Threepio\Http\Middleware\BlockBrowsers;
use Marque\Trove\Models\Torrent;

it('holds up under TYT\'s tracker load', function () {
    $scale = max(1, (int) (getenv('BENCH_SCALE') ?: 1));
    $users = 2_000 * $scale;
    $torrents = 4_300 * $scale;
    $peers = 8_500 * $scale;
    $leecherShare = 0.03;
    $reannouncerShare = 0.18; // 18% at 10 minutes + 82% at 30 gives ~6.4/s for 8,500 peers
    $completionsPerHour = (int) round(77 * $scale);

    $redis = Redis::connection(config('threepio.redis.connection', 'default'));
    $redis->flushdb();
    $prefix = config('threepio.redis.prefix', 'marque:');

    $t0 = CarbonImmutable::parse('2026-12-02 00:00:00');
    $this->travelTo($t0);

    // ── seed: members with keys, and the torrents ────────────────────────
    $seedStart = hrtime(true);
    $now = $t0->toDateTimeString();
    foreach (array_chunk(range(1, $users), 1_000) as $chunk) {
        TestUser::query()->insert(array_map(fn ($i) => [
            'name' => "member{$i}", 'email' => "member{$i}@example.com", 'password' => 'x',
            'email_verified_at' => $now,
        ], $chunk));
    }
    $userIds = TestUser::query()->orderBy('id')->pluck('id')->all();
    foreach (array_chunk($userIds, 1_000) as $chunk) {
        AnnounceKey::query()->insert(array_map(fn ($id) => [
            'user_id' => $id, 'key' => substr(hash('sha256', "key{$id}"), 0, 32),
            'created_at' => $now,
        ], $chunk));
    }
    foreach (array_chunk(range(1, $torrents), 1_000) as $chunk) {
        Torrent::query()->insert(array_map(fn ($i) => [
            'name' => "Torrent {$i}", 'info_hash' => sha1("torrent{$i}"), 'size' => 4_000_000_000,
            'user_id' => $userIds[$i % count($userIds)], 'created_at' => $now, 'updated_at' => $now,
        ], $chunk));
    }
    $torrentRows = Torrent::query()->orderBy('id')->get(['id', 'info_hash'])->all();
    $keys = AnnounceKey::query()->pluck('key', 'user_id')->all();
    $seedSeconds = (hrtime(true) - $seedStart) / 1e9;

    // ── the peers: one per (member, torrent), each member on its own IP ───
    $swarm = [];
    for ($i = 0; $i < $peers; $i++) {
        $torrent = $torrentRows[$i % $torrents];
        $userId = $userIds[(intdiv($i, $torrents) + $i) % $users];
        $leecher = ($i % 100) < (int) round($leecherShare * 100);
        $swarm[] = [
            'key' => $keys[$userId],
            'info_hash' => hex2bin($torrent->info_hash),
            'peer_id' => '-qB4210-'.substr(md5((string) $i), 0, 12),
            'ip' => '10.'.(($userId >> 16) & 255).'.'.(($userId >> 8) & 255).'.'.($userId & 255),
            'interval' => ($i % 100) < (int) round($reannouncerShare * 100) ? 600 : 1_800,
            'start' => ($i * 7) % 1_800,
            'uploaded' => 0,
            'downloaded' => 0,
            'left' => $leecher ? 2_000_000_000 : 0,
        ];
    }

    $announce = function (array &$peer, ?string $event, CarbonImmutable $at) {
        $this->travelTo($at);
        $query = http_build_query(array_filter([
            'info_hash' => $peer['info_hash'], 'peer_id' => $peer['peer_id'], 'port' => 51413,
            'uploaded' => $peer['uploaded'], 'downloaded' => $peer['downloaded'], 'left' => $peer['left'],
            'compact' => 1, 'numwant' => 50, 'event' => $event,
        ], fn ($v) => $v !== null));

        $started = hrtime(true);
        // Without BlockBrowsers, as the rest of the suite runs: Symfony's test
        // requests carry Accept-Language and Accept-Charset, which it rightly
        // refuses as a browser. Its cost is a header check and a few regexes.
        $response = $this->withoutMiddleware(BlockBrowsers::class)
            ->withServerVariables(['REMOTE_ADDR' => $peer['ip']])
            ->withHeaders(['User-Agent' => 'qBittorrent/4.6.0'])
            ->get("/announce/{$peer['key']}?{$query}");
        $elapsed = (hrtime(true) - $started) / 1e6;

        $body = $response->getContent();

        return [$elapsed, $response->status() === 200 && ! str_contains((string) $body, 'failure reason'), $body];
    };

    // ── warm-up: every peer starts, spread over one interval ─────────────
    $warmStart = hrtime(true);
    $order = range(0, $peers - 1);
    usort($order, fn ($a, $b) => $swarm[$a]['start'] <=> $swarm[$b]['start']);
    $warmFailures = 0;
    foreach ($order as $p) {
        [, $ok, $body] = $announce($swarm[$p], 'started', $t0->addSeconds($swarm[$p]['start']));
        if (! $ok) {
            $warmFailures++;
            if ($warmFailures <= 3) {
                fwrite(STDERR, 'warm-up failure: '.substr((string) $body, 0, 200)."\n");
            }
        }
    }
    $warmSeconds = (hrtime(true) - $warmStart) / 1e9;

    // ── the hour: every peer re-announces on its own clock ───────────────
    $windowStart = $t0->addSeconds(1_800);
    $windowEnd = $windowStart->addHour();
    $events = [];
    foreach ($swarm as $p => $peer) {
        for ($at = $peer['start'] + $peer['interval']; $at < 1_800 + 3_600; $at += $peer['interval']) {
            if ($at >= 1_800) {
                $events[] = [$at, $p];
            }
        }
    }
    usort($events, fn ($a, $b) => $a[0] <=> $b[0]);

    $leechers = array_keys(array_filter($swarm, fn ($peer) => $peer['left'] > 0));
    $completing = array_flip(array_slice($leechers, 0, $completionsPerHour));

    $latencies = [];
    $failures = 0;
    $completed = 0;
    $hourStart = hrtime(true);
    foreach ($events as [$offset, $p]) {
        $peer = &$swarm[$p];
        $peer['uploaded'] += random_int(0, $peer['interval'] * 50_000);
        $event = null;
        if ($peer['left'] > 0) {
            $step = min($peer['left'], random_int(0, $peer['interval'] * 200_000));
            $peer['downloaded'] += $step;
            $peer['left'] -= $step;
            if (isset($completing[$p])) {
                $peer['downloaded'] += $peer['left'];
                $peer['left'] = 0;
                $event = 'completed';
                $completed++;
                unset($completing[$p]);
            }
        }
        [$ms, $ok] = $announce($peer, $event, $t0->addSeconds($offset));
        unset($peer);
        $latencies[] = $ms;
        if (! $ok) {
            $failures++;
        }
    }
    $hourSeconds = (hrtime(true) - $hourStart) / 1e9;

    // ── the ledger fold for that hour ────────────────────────────────────
    // The scheduled fold works through the head the PREVIOUS run recorded (a
    // minute's lag, so in-flight announces commit first), and the first run on
    // a fresh database only records it. So run it once to set the horizon,
    // then time the run that folds everything announced.
    $this->travelTo($windowEnd);
    Artisan::call('bloodhound:aggregate-ledger', ['--batch' => 1_000]);
    $this->travelTo($windowEnd->addMinute());
    $foldStart = hrtime(true);
    $foldExit = Artisan::call('bloodhound:aggregate-ledger', ['--batch' => 1_000]);
    $foldSeconds = (hrtime(true) - $foldStart) / 1e9;
    $foldOutput = trim(Artisan::output());

    // ── what it cost ─────────────────────────────────────────────────────
    // Raw commands, so neither the client's own key prefix nor its key
    // handling gets in the way: SCAN for every key under threepio's prefix,
    // MEMORY USAGE on each, as Redis itself counts them.
    $client = $redis->client();
    $clientPrefix = method_exists($client, 'getOption') ? (string) $client->getOption(\Redis::OPT_PREFIX) : '';
    $redisBytes = 0;
    $redisKeys = 0;
    $cursor = '0';
    do {
        [$cursor, $found] = $client->rawCommand('SCAN', $cursor, 'MATCH', $clientPrefix.$prefix.'*', 'COUNT', '1000');
        foreach ($found as $key) {
            $redisKeys++;
            $redisBytes += (int) $client->rawCommand('MEMORY', 'USAGE', $key);
        }
    } while ((string) $cursor !== '0');

    $logRows = AnnounceLog::query()->count();
    $hourRows = AnnounceLog::query()->where('created_at', '>=', $windowStart)->count();
    $tableBytes = null;
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        DB::statement('ANALYZE TABLE announce_log');
        $tableBytes = (int) DB::scalar('SELECT data_length + index_length FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['announce_log']);
    }

    sort($latencies);
    $pct = fn (float $q) => round($latencies[(int) floor($q * (count($latencies) - 1))], 2);
    $throughput = count($latencies) / $hourSeconds;

    $report = [
        'driver' => DB::getDriverName(),
        'server' => DB::scalar(DB::getDriverName() === 'sqlite' ? 'select sqlite_version()' : 'select version()'),
        'php' => PHP_VERSION,
        'scale' => $scale,
        'swarm' => ['members' => $users, 'torrents' => $torrents, 'peers' => $peers, 'leechers' => count($leechers)],
        'seed_seconds' => round($seedSeconds, 1),
        'warmup' => ['announces' => $peers, 'seconds' => round($warmSeconds, 1), 'failures' => $warmFailures],
        'hour' => [
            'announces' => count($latencies),
            'announces_per_second_needed' => round(count($latencies) / 3_600, 2),
            'completions' => $completed,
            'failures' => $failures,
            'seconds' => round($hourSeconds, 1),
            'throughput_per_second_one_process' => round($throughput, 1),
            'headroom_x_one_process' => round($throughput / (count($latencies) / 3_600), 1),
            'latency_ms' => ['p50' => $pct(0.50), 'p95' => $pct(0.95), 'p99' => $pct(0.99), 'max' => round(end($latencies), 2)],
        ],
        'ledger_fold' => ['seconds' => round($foldSeconds, 2), 'exit' => $foldExit, 'output' => $foldOutput],
        'redis' => ['keys' => $redisKeys, 'bytes' => $redisBytes, 'bytes_per_peer' => (int) round($redisBytes / max(1, $peers))],
        'announce_log' => [
            'rows_total' => $logRows,
            'rows_in_hour' => $hourRows,
            'rows_per_day_at_this_rate' => $hourRows * 24,
            'table_bytes' => $tableBytes,
            'bytes_per_row' => $tableBytes ? (int) round($tableBytes / max(1, $logRows)) : null,
        ],
    ];

    $path = getenv('BENCH_REPORT') ?: sys_get_temp_dir().'/bloodhound-load.json';
    file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT)."\n");
    fwrite(STDERR, "\n".json_encode($report, JSON_PRETTY_PRINT)."\nreport: {$path}\n");

    expect($warmFailures)->toBe(0)
        ->and($failures)->toBe(0);
})->skip(fn () => ! getenv('BLOODHOUND_BENCH'), 'a benchmark: set BLOODHOUND_BENCH=1 to run it');
