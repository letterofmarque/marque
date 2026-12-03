<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Console\Commands;

use Illuminate\Console\Command;
use Marque\Bloodhound\Services\TrafficSnapshots;

/**
 * Folds the tracker's traffic counters into tracker_traffic (Job #394).
 *
 * Scheduled hourly, after sync-swarm-counts so the swarm it records is
 * the corrected one. Safe to run by hand or twice: it rewrites rows, never
 * adds to them, and catches up on hours a missed run left behind.
 */
class FoldTraffic extends Command
{
    protected $signature = 'bloodhound:fold-traffic';

    protected $description = 'Fold the tracker\'s traffic counters into hourly and daily rows';

    public function handle(TrafficSnapshots $snapshots): int
    {
        $written = $snapshots->run();

        $this->info("Folded {$written} hour(s) of traffic.");

        return self::SUCCESS;
    }
}
