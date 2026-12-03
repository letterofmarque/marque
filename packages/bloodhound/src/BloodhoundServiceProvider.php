<?php

declare(strict_types=1);

namespace Marque\Bloodhound;

use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;
use Marque\Bloodhound\Console\Commands\AcceptTotals;
use Marque\Bloodhound\Console\Commands\AdjustTotals;
use Marque\Bloodhound\Console\Commands\AggregateLedger;
use Marque\Bloodhound\Console\Commands\AuditLedger;
use Marque\Bloodhound\Console\Commands\BackfillLedger;
use Marque\Bloodhound\Console\Commands\CheckRedis;
use Marque\Bloodhound\Console\Commands\DetectLocationSharing;
use Marque\Bloodhound\Console\Commands\EnforceHitAndRun;
use Marque\Bloodhound\Console\Commands\EnforceRatio;
use Marque\Bloodhound\Console\Commands\FoldTraffic;
use Marque\Bloodhound\Console\Commands\IssueAnnounceKeys;
use Marque\Bloodhound\Console\Commands\ListLedgerAdjustments;
use Marque\Bloodhound\Console\Commands\ManageSeedboxes;
use Marque\Bloodhound\Console\Commands\ManageStanding;
use Marque\Bloodhound\Console\Commands\PruneAnnounceLog;
use Marque\Bloodhound\Console\Commands\RebuildTotals;
use Marque\Bloodhound\Console\Commands\ReconcileLedger;
use Marque\Bloodhound\Console\Commands\RecordPrunedHistory;
use Marque\Bloodhound\Console\Commands\SyncSwarmCounts;
use Marque\Bloodhound\Console\Commands\TrafficStats;
use Marque\Bloodhound\Contracts\AnnounceLogServiceInterface;
use Marque\Bloodhound\Contracts\LocationJudge;
use Marque\Bloodhound\Contracts\SeedboxRegistry;
use Marque\Bloodhound\Events\TorrentCompleted;
use Marque\Bloodhound\Exceptions\RemovedConfiguration;
use Marque\Bloodhound\Listeners\IssueAnnounceKeyOnVerification;
use Marque\Bloodhound\Listeners\RecordCompletion;
use Marque\Bloodhound\Models\AnnounceLog;
use Marque\Bloodhound\Services\AnnounceLogService;
use Marque\Bloodhound\Services\AnnounceService;
use Marque\Bloodhound\Services\AntiCheatService;
use Marque\Bloodhound\Services\ClientValidationService;
use Marque\Bloodhound\Services\RatioDownloadGate;
use Marque\Bloodhound\Services\RatioEnforcer;
use Marque\Bloodhound\Services\RedisDurability;
use Marque\Bloodhound\Services\Seedboxes;
use Marque\Bloodhound\Services\SeedingObligations;
use Marque\Bloodhound\Services\TorrentFilePolicy;
use Marque\Bloodhound\Services\TrackerSessions;
use Marque\Bloodhound\Services\TrackerStatsService;
use Marque\Bloodhound\Services\TrafficRecorder;
use Marque\Bloodhound\Support\DefaultLocationJudge;
use Marque\Bloodhound\Support\PeerIdColumn;
use Marque\Threepio\Services\PeerService;
use Marque\Trove\Contracts\DownloadGateInterface;
use Marque\Trove\Contracts\SeedboxesInterface;
use Marque\Trove\Contracts\SeedingObligationsInterface;
use Marque\Trove\Contracts\TorrentFilePolicyInterface;
use Marque\Trove\Contracts\TrackerSessionsInterface;
use Marque\Trove\Contracts\TrackerStatsInterface;
use Throwable;

class BloodhoundServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/bloodhound.php', 'bloodhound');
        $this->fillPublishedBlocks();

        // Register services as singletons
        $this->app->singleton(ClientValidationService::class);
        $this->app->singleton(AntiCheatService::class);
        $this->app->singleton(AnnounceService::class);
        $this->app->singleton(TrafficRecorder::class);

        // Bound to the interface (matching trove's TorrentServiceInterface
        // pattern) so a consumer can swap the query implementation — e.g. to
        // read the log from a warehouse rather than the table itself.
        $this->app->bind(AnnounceLogServiceInterface::class, AnnounceLogService::class);

        // trove declares the contract; bloodhound fulfils it (Spec #119). This
        // binding IS the capability: without bloodhound nothing binds, and
        // consumers asking app()->bound() get a clean "no tracker here".
        // Unconditional on purpose — the figures exist in every ratio_mode.
        $this->app->singleton(TrackerStatsInterface::class, TrackerStatsService::class);

        // What downloads and uploads need from this tracker (#10947): the
        // member's keyed announce URL, and private torrents by default.
        $this->app->singleton(TorrentFilePolicyInterface::class, TorrentFilePolicy::class);

        // The ratio rule's half of downloads (#10732): no .torrent for a member
        // whose downloading is paused, for a torrent they aren't already in.
        // Bound in every ratio_mode; with enforcement off it refuses nobody.
        $this->app->singleton(DownloadGateInterface::class, RatioDownloadGate::class);

        // A member's seeding obligations under hit-and-run (Job #256), for a
        // frontend to show. Bound always; an empty list when the rule is off.
        $this->app->singleton(SeedingObligationsInterface::class, SeedingObligations::class);

        // Members' seedboxes (Job #193): one store, two faces. trove's
        // SeedboxesInterface is what a frontend manages them through;
        // SeedboxRegistry is the question the announce path asks.
        $this->app->singleton(Seedboxes::class);
        $this->app->singleton(SeedboxesInterface::class, fn ($app) => $app->make(Seedboxes::class));
        $this->app->singleton(SeedboxRegistry::class, fn ($app) => $app->make(Seedboxes::class));

        // Where a peer is, for the location limits. Bind your own in an app
        // service provider to judge by better evidence (ASN, say).
        $this->app->singleton(LocationJudge::class, DefaultLocationJudge::class);

        // A member's live sessions, and ending one (Job #193, D8), for a
        // frontend to show: the leeching limit is only fair with it.
        $this->app->singleton(TrackerSessionsInterface::class, TrackerSessions::class);

        // Teach threepio's peer store to recover a lost baseline from the
        // ledger (Spec #99 CP3).
        //
        // threepio cannot do this itself: bloodhound depends on threepio, so
        // threepio has no access to announce_log and no notion of a durable
        // record. It exposes the seam; the private tracker fills it. hound
        // leaves it unfilled and keeps the old behaviour, which is right —
        // a public tracker has no ledger and nothing to recover from.
        //
        // Since Job #193 Redis is a required, durable store, so the ledger is
        // read for a baseline only in a recovery window, opened when Redis has
        // actually been lost (RedisDurability::recovering()). And an expired
        // peer's record is kept as its baseline for baseline_retention, so a
        // member back from a crash without having sent `stopped` is credited
        // what they moved in between.
        $this->app->singleton(RedisDurability::class);

        $this->app->extend(PeerService::class, function (PeerService $peers) {
            $peers->retainBaselinesFor((int) config('bloodhound.baseline_retention', 7 * 86_400));
            $peers->resolveBaselineUsing(fn (int $torrentId, string $peerId, ?int $userId = null) => $this->app->make(RedisDurability::class)->recovering()
                ? $this->recoverBaselineFromLedger($torrentId, $peerId, $userId)
                : null);

            return $peers;
        });
    }

    /**
     * Recover a peer's last known cumulative counters from the ledger.
     *
     * Called only when Redis has no record of the peer, so this is the outage
     * path, not the hot path — a warm session never reaches it. Scoped to the
     * exact (user, torrent, peer): a different peer_id is a different client
     * session, a different torrent is unrelated, and another member's
     * counters are never this member's baseline (F15).
     *
     * The baseline is the last row that took part in the session: a refusal
     * credited nothing and diffed against nothing, so it is skipped (F5: its
     * counters were never accepted), and an opening balance is not an
     * announce. If that row is a stop, or a session the member ended, the
     * session is over and there is no baseline: the next announce starts a
     * new one.
     *
     * @return array{uploaded: int, downloaded: int, left: int, last_action: int}|null
     */
    protected function recoverBaselineFromLedger(int $torrentId, string $peerId, ?int $userId = null): ?array
    {
        $last = AnnounceLog::query()
            ->where('torrent_id', $torrentId)
            ->where('peer_id', PeerIdColumn::encode($peerId))
            ->where('user_id', $userId)
            ->where('event', '!=', AnnounceLog::EVENT_OPENING_BALANCE)
            ->accepted()
            // No further back than a retained baseline lasts: a peer away
            // longer than that starts a new session, recovery or not.
            ->where('created_at', '>=', now()->subSeconds((int) config('bloodhound.baseline_retention', 7 * 86_400)))
            ->orderByDesc('id')
            ->first();

        if ($last === null || in_array($last->event, AnnounceLog::SESSION_ENDS, true)) {
            return null;
        }

        return [
            'uploaded' => $last->uploaded,
            'downloaded' => $last->downloaded,
            'left' => $last->left,
            'last_action' => $last->created_at->getTimestamp(),
        ];
    }

    public function boot(): void
    {
        $this->refuseRemovedConfiguration();

        $this->loadRoutesFrom(__DIR__.'/../routes/tracker.php');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->registerEventListeners();
        $this->registerConsole();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/bloodhound.php' => config_path('bloodhound.php'),
            ], 'bloodhound-config');

            $this->publishes([
                __DIR__.'/../database/migrations/' => database_path('migrations'),
            ], 'bloodhound-migrations');
        }
    }

    /**
     * Register event listeners.
     */
    protected function registerEventListeners(): void
    {
        Event::listen(TorrentCompleted::class, RecordCompletion::class);
        Event::listen(Verified::class, IssueAnnounceKeyOnVerification::class);
    }

    /**
     * Stop a stale published config from silently changing what the tracker does.
     *
     * announce_log.enabled was removed in 8.0.0: credit is written only to
     * the ledger, so a tracker without it credits nobody anything (F4). A
     * config that still turns it off is refused outright. One that says true
     * is the old default and harmless.
     *
     * max_connections_per_torrent and max_connections_per_ip were replaced
     * (by location limits, and by a per-member client cap on each torrent).
     * Ignoring them changes nothing dangerous, so they are reported once a
     * day, not refused.
     * The retired queue keys are ignored: nothing ever read them in 7.x either.
     */
    public function refuseRemovedConfiguration(): void
    {
        if (config('bloodhound.announce_log.enabled') === false) {
            throw new RemovedConfiguration(
                'bloodhound.announce_log.enabled was removed in 8.0.0: the ledger is always on, because every credit '
                .'is written to it and nowhere else. Delete the key (or BLOODHOUND_ANNOUNCE_LOG) from your config.'
            );
        }

        $warnings = [];

        $replaced = [
            'max_connections_per_torrent' => 'max_seeding_locations_per_torrent and max_leeching_locations_per_torrent',
            'max_connections_per_ip' => 'max_clients_per_torrent (a member\'s clients on one torrent; how many torrents one address seeds is no longer limited)',
        ];

        foreach (array_intersect_key($replaced, (array) config('bloodhound.anti_cheat')) as $key => $instead) {
            $warnings[] = "bloodhound.anti_cheat.{$key} was removed in 8.0.0 and is ignored. Use {$instead}.";
        }

        // Moved to threepio in 2.0.0. A config published before then still
        // sets them, and the tracker quietly runs on threepio's values instead
        // (#11070: 900 configured, 300 in effect, for several majors). So the
        // warning says what is actually in effect, not just where to look.
        //
        // Read as whole arrays, and the names built with implode(), never a
        // dotted string with the key interpolated: tools/check-docs takes any
        // such string as a read of everything beneath its prefix, which here
        // is every key in both configs.
        $bloodhound = (array) config('bloodhound');
        $threepio = (array) config('threepio');

        foreach (self::MOVED_TO_THREEPIO as $key => $env) {
            if (Arr::has($bloodhound, $key)) {
                $old = implode('.', ['bloodhound', $key]);
                $new = implode('.', ['threepio', $key]);
                $configured = json_encode(Arr::get($bloodhound, $key));
                $effective = json_encode(Arr::get($threepio, $key));
                $warnings[] = "{$old} moved to {$new} ({$env}) in 2.0.0 and is ignored: "
                    ."your config says {$configured}, the tracker is using {$effective}. Set it in config/threepio.php or {$env}.";
            }
        }

        // Deprecated in 9.2.0 and still honoured, so this says the number in
        // effect rather than calling it ignored. The 9.0/9.1 default that every
        // config published then carries is not a choice anyone made, and is
        // ignored without a word (RatioEnforcer::graceBytes()).
        $graceBytes = Arr::get($bloodhound, 'enforcement.grace_bytes');

        if (RatioEnforcer::graceBytesChosen($graceBytes)) {
            $gb = round(max(0, (int) $graceBytes) / 1024 ** 3, 2);
            $said = json_encode($graceBytes);
            $warnings[] = "bloodhound.enforcement.grace_bytes is deprecated since 9.2.0 and still honoured: your config says {$said} bytes ({$gb} GB). "
                .'Set enforcement.grace_gb (BLOODHOUND_RATIO_GRACE_GB) to the number of GB instead, and remove grace_bytes.';
        }

        if (config()->has('bloodhound.logging')) {
            $warnings[] = 'bloodhound.logging was replaced by bloodhound.announce_log in 4.1.0 and is ignored.';
        }

        if (config()->has('bloodhound.queue')) {
            $warnings[] = 'bloodhound.queue was removed in 8.0.0 and is ignored: the ledger folds on the scheduler.';
        }

        if ($warnings !== [] && $this->firstToday('bloodhound:removed-config-reported')) {
            foreach ($warnings as $warning) {
                Log::warning($warning);
            }
        }
    }

    /**
     * Give a published block the keys it lacks, from the shipped config, env
     * vars included.
     *
     * The merge is top-level only, so a config published on an earlier
     * release has the block without the keys added since, and their env vars
     * do nothing until the operator edits the file: BLOODHOUND_RATIO_GRACE_GB
     * (9.2, `enforcement`), BLOODHOUND_AMBIGUOUS_LOCATIONS and its neighbours
     * (11.0, `anti_cheat`). Every tracker marque:install built has a
     * published config. A key the file does set always wins. Only these
     * blocks: a list an operator edits (the client whitelist, say) must not
     * get back what they removed. Skipped when the config is cached, as
     * mergeConfigFrom is: the cache already holds the filled blocks.
     */
    private function fillPublishedBlocks(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }

        $shipped = require __DIR__.'/../config/bloodhound.php';

        // By name, each: the blocks whose keys grow between releases.
        $published = ['enforcement' => config('bloodhound.enforcement'), 'anti_cheat' => config('bloodhound.anti_cheat')];

        if (is_array($published['enforcement'])) {
            config(['bloodhound.enforcement' => $published['enforcement'] + $shipped['enforcement']]);
        }

        if (is_array($published['anti_cheat'])) {
            config(['bloodhound.anti_cheat' => $published['anti_cheat'] + $shipped['anti_cheat']]);
        }
    }

    /**
     * Settings bloodhound held before 2.0.0, now threepio's, with the env var
     * threepio reads them from.
     */
    private const MOVED_TO_THREEPIO = [
        'announce_interval' => 'THREEPIO_ANNOUNCE_INTERVAL',
        'min_announce_interval' => 'THREEPIO_MIN_ANNOUNCE_INTERVAL',
        'max_peers_per_announce' => 'THREEPIO_MAX_PEERS',
        'peer_expiry' => 'THREEPIO_PEER_EXPIRY',
        'redis.connection' => 'THREEPIO_REDIS_CONNECTION',
        'redis.prefix' => 'THREEPIO_REDIS_PREFIX',
    ];

    /**
     * Whether this is the first time today, by the cache. With the cache down,
     * yes: an extra log line beats a boot that fails on a cache outage.
     */
    private function firstToday(string $key): bool
    {
        try {
            return Cache::add($key, true, 86_400);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Register Artisan commands and their schedules.
     *
     * The prune schedule is registered unconditionally rather than gated on
     * announce_log.enabled: config can change after boot (and an operator who
     * disables logging still wants the existing rows aged out), and the
     * command already no-ops when there's no retention window. A scheduled
     * task that decides at run time is more predictable than one whose
     * existence depends on boot-time config.
     */
    protected function registerConsole(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            AcceptTotals::class,
            AdjustTotals::class,
            AggregateLedger::class,
            AuditLedger::class,
            BackfillLedger::class,
            CheckRedis::class,
            DetectLocationSharing::class,
            EnforceHitAndRun::class,
            EnforceRatio::class,
            FoldTraffic::class,
            IssueAnnounceKeys::class,
            ListLedgerAdjustments::class,
            ManageSeedboxes::class,
            ManageStanding::class,
            PruneAnnounceLog::class,
            RebuildTotals::class,
            RecordPrunedHistory::class,
            ReconcileLedger::class,
            SyncSwarmCounts::class,
            TrafficStats::class,
        ]);

        // Every minute. This is the fallback that makes the queue optional
        // rather than load-bearing: even if every queued job were lost, this
        // tick folds the ledger and the totals catch up. Cheap when there is
        // nothing pending — one indexed lookup against the cursor.
        Schedule::command('bloodhound:aggregate-ledger')->everyMinute()->withoutOverlapping();

        Schedule::command('bloodhound:prune-announce-log')->daily();

        // Hourly, not daily: this corrects torrents whose peers expired without
        // a stopped announce, and until it runs they show a swarm they no
        // longer have. A day of that is a catalogue full of torrents claiming
        // seeders that left yesterday.
        Schedule::command('bloodhound:sync-swarm-counts')->hourly();

        // Hourly, and after sync-swarm-counts: commands due in the same minute
        // run in the order they are defined, so the swarm this records is the
        // one just corrected (Job #394).
        Schedule::command('bloodhound:fold-traffic')->hourly()->withoutOverlapping();

        // Daily. This is the mechanism that turns a wrong number from
        // permanent-and-invisible into something an operator is told about,
        // so it runs unconditionally rather than being something to enable.
        Schedule::command('bloodhound:reconcile-ledger')->daily();

        // Daily, over the last day: account-sharing patterns only the ledger
        // shows (#11133). Reports and fires events; changes nothing.
        Schedule::command('bloodhound:detect-location-sharing')->daily();

        // Hourly, and before enforce-ratio: its strikes feed the restricted
        // standing that enforce-ratio decides, and commands due in the same
        // minute run in the order they are defined, so a strike counts at once
        // rather than an hour later (Job #256).
        Schedule::command('bloodhound:enforce-hit-and-run')->hourly()->withoutOverlapping();

        // Hourly. The ratio rule is judged from folded totals, which move every
        // minute, and a restriction lifts here once a member has seeded back
        // up, so an hour is the longest a recovered member waits (#10732).
        Schedule::command('bloodhound:enforce-ratio')->hourly()->withoutOverlapping();
    }
}
