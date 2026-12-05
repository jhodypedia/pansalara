<?php

namespace App\Console\Commands;

use App\Support\Messaging\DispatchReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Runs the dispatch reconciler.
 *
 * Scheduled every minute rather than every 5s as the architecture sketch says:
 * the deadlines are two minutes, so a one-minute cadence resolves a stuck attempt
 * within three minutes of it starting, and a tick that costs one indexed query is
 * cheap enough to be safe on a busy box. Running it more often would not resolve
 * anything sooner, because the deadline is what gates the scan.
 *
 * It is a command as well as a schedule entry so an operator can run one pass by
 * hand while diagnosing an incident, with the same code path.
 */
final class ReconcileDispatches extends Command
{
    protected $signature = 'elena:reconcile-dispatches
                            {--accept= : Override the DISPATCHING deadline in seconds}
                            {--outcome= : Override the DISPATCHED deadline in seconds}';

    protected $description = 'Move dispatch attempts past their deadline to UNKNOWN and open reconciliation tasks';

    public function handle(DispatchReconciler $reconciler): int
    {
        $accept = $this->option('accept');
        $outcome = $this->option('outcome');

        $report = $reconciler->run(
            $accept === null ? null : (int) $accept,
            $outcome === null ? null : (int) $outcome,
        );

        // Logged rather than only printed: this runs from the scheduler, where
        // stdout goes nowhere an operator will look.
        if ($report['dispatching'] > 0 || $report['dispatched'] > 0) {
            Log::warning('Dispatch reconciliation moved attempts to UNKNOWN.', $report);
        }

        $this->line(sprintf(
            'Reconciled: %d stale dispatching, %d stale dispatched, %d task(s) opened.',
            $report['dispatching'],
            $report['dispatched'],
            $report['tasks_opened'],
        ));

        return self::SUCCESS;
    }
}
