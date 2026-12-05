<?php

namespace App\Support\Messaging;

use App\Models\DispatchAttempt;
use App\Models\Message;
use App\Models\ReconciliationTask;
use App\Models\Tenant;
use App\Support\Tenancy\TenantSession;
use Illuminate\Support\Facades\DB;

/**
 * Finds dispatch attempts that never reached an outcome and makes them honest.
 *
 * The dispatcher writes a `DISPATCHING` row, calls the gateway, and records what
 * came back. A process that dies between those steps, or a gateway that never
 * answers, leaves a row that says "in progress" forever. That is not a message
 * that failed — it is a message whose fate nobody knows, and the difference
 * matters more than anything else in this class.
 *
 * ## The two deadlines
 *
 *   DISPATCHING older than the accept deadline
 *       the call may never have reached the engine at all
 *
 *   DISPATCHED older than the outcome deadline
 *       the engine accepted it, and no status event ever arrived
 *
 * Both become `UNKNOWN` with an open reconciliation task. Neither is retried.
 * Retrying an attempt whose outcome was not observed is how a real person gets
 * the same WhatsApp message twice.
 *
 * ## It cannot race the dispatcher into a wrong answer
 *
 * The update is guarded by `status IN ('DISPATCHING','DISPATCHED')` in the WHERE
 * clause. If the dispatcher finishes while the scan is running, its write lands
 * first and this update affects nothing. If two reconcilers run at once — a
 * scheduled job and an operator's manual run — the second finds nothing left to
 * do, because marking one `UNKNOWN` removes it from the set the scan selects.
 *
 * ## Why this is not in Rust
 *
 * `messages.status` has exactly one writer. The gateway owns the transmission
 * facts in `dispatch_attempts`, but the message lifecycle belongs to this service,
 * where `MessageStatusWriter` already enforces that the column and its history
 * row move together. A second writer would eventually disagree with the first.
 */
final class DispatchReconciler
{
    public function __construct(
        private readonly TenantSession $session,
        private readonly MessageStatusWriter $statuses,
    ) {}

    /**
     * Runs one reconciliation pass across every workspace.
     *
     * @return array{dispatching: int, dispatched: int, tasks_opened: int}
     */
    public function run(?int $acceptDeadlineSeconds = null, ?int $outcomeDeadlineSeconds = null): array
    {
        $accept = $acceptDeadlineSeconds ?? (int) config('elena.messaging.accept_deadline_seconds', 120);
        $outcome = $outcomeDeadlineSeconds ?? (int) config('elena.messaging.outcome_deadline_seconds', 120);

        // The scan is deliberately platform-wide: one stuck attempt in one
        // workspace is exactly as urgent as a hundred. The bypass is needed
        // because `dispatch_attempts` is RLS-protected, and the rows found are
        // then handled one tenant at a time below — the bypass is not carried
        // into the writes.
        $stale = $this->session->asSystem(fn (): array => $this->staleAttempts($accept, $outcome));

        $report = ['dispatching' => 0, 'dispatched' => 0, 'tasks_opened' => 0];

        foreach ($stale as $row) {
            $report[$row['status'] === 'DISPATCHING' ? 'dispatching' : 'dispatched']++;

            if ($this->resolve($row)) {
                $report['tasks_opened']++;
            }
        }

        return $report;
    }

    /**
     * Selects attempts past their deadline, with the tenant needed to scope the
     * write.
     *
     * @return list<array{id: string, tenant_id: string, message_id: string, status: string, reason: string}>
     */
    private function staleAttempts(int $acceptSeconds, int $outcomeSeconds): array
    {
        $dispatching = DispatchAttempt::query()
            ->where('status', 'DISPATCHING')
            ->where('dispatch_at', '<', now()->subSeconds($acceptSeconds))
            ->orderBy('dispatch_at')
            ->limit(500)
            ->get(['id', 'tenant_id', 'message_id', 'status']);

        $dispatched = DispatchAttempt::query()
            ->where('status', 'DISPATCHED')
            ->where('dispatch_at', '<', now()->subSeconds($outcomeSeconds))
            ->orderBy('dispatch_at')
            ->limit(500)
            ->get(['id', 'tenant_id', 'message_id', 'status']);

        return $dispatching
            ->map(fn (DispatchAttempt $a): array => [
                'id' => $a->getKey(),
                'tenant_id' => $a->tenant_id,
                'message_id' => $a->message_id,
                'status' => 'DISPATCHING',
                // `worker_died` is the schema's word for "we started and stopped
                // hearing from ourselves"; `no_outcome` for "the engine took it and
                // never told us what happened".
                'reason' => 'worker_died',
            ])
            ->concat($dispatched->map(fn (DispatchAttempt $a): array => [
                'id' => $a->getKey(),
                'tenant_id' => $a->tenant_id,
                'message_id' => $a->message_id,
                'status' => 'DISPATCHED',
                'reason' => 'no_outcome',
            ]))
            ->values()
            ->all();
    }

    /**
     * Marks one stale attempt `UNKNOWN` and opens a task, inside its own tenant.
     *
     * Returns whether a task was opened, so the report can distinguish "this pass
     * did the work" from "a concurrent pass already had".
     *
     * @param  array{id: string, tenant_id: string, message_id: string, status: string, reason: string}  $row
     */
    private function resolve(array $row): bool
    {
        // The tenant is loaded under the platform bypass. `tenants` is RLS-protected
        // by membership, and this is a background job with no user — a plain
        // `find()` here would return null and every write would be skipped, which
        // is a reconciler that silently does nothing.
        $tenant = $this->session->asSystem(
            fn (): ?Tenant => Tenant::query()->find($row['tenant_id']),
        );

        if ($tenant === null) {
            return false;
        }

        return (bool) $this->session->inTenant($tenant, function () use ($row): bool {
            return DB::transaction(function () use ($row): bool {
                // Guarded by the status: a dispatcher that finished between the
                // scan and this write has already moved the row, and this update
                // then affects nothing. That is the whole concurrency story.
                $updated = DispatchAttempt::query()
                    ->whereKey($row['id'])
                    ->whereIn('status', ['DISPATCHING', 'DISPATCHED'])
                    ->update([
                        'status' => 'UNKNOWN',
                        'failure_class' => 'AMBIGUOUS',
                        'error_code' => 'DISPATCH_OUTCOME_UNKNOWN',
                        'error_message' => 'No dispatch outcome was recorded before the deadline.',
                        'completed_at' => now(),
                    ]);

                if ($updated === 0) {
                    return false;
                }

                $message = Message::query()->find($row['message_id']);

                if ($message === null) {
                    return false;
                }

                $message->forceFill([
                    'failure_class' => 'AMBIGUOUS',
                    'error_code' => 'DISPATCH_OUTCOME_UNKNOWN',
                    'error_message' => 'The dispatch outcome could not be established.',
                ])->save();

                // The status writer stamps the matching timestamp and appends the
                // history row, so a reconciler-made `UNKNOWN` looks exactly like one
                // the dispatcher made.
                $this->statuses->transition($message, 'UNKNOWN', 'reconciler', [
                    'reason' => $row['reason'],
                ]);

                // The partial unique index allows one open task per message, so a
                // second pass finds the first one rather than duplicating.
                $existing = $message->reconciliationTask()->where('status', 'OPEN')->first();

                if ($existing !== null) {
                    return false;
                }

                ReconciliationTask::create([
                    'message_id' => $message->getKey(),
                    'device_id' => $message->device_id,
                    'engine_message_id' => $message->engine_message_id,
                    'reason' => $row['reason'],
                    'status' => 'OPEN',
                ]);

                return true;
            });
        });
    }
}
