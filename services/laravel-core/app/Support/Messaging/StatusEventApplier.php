<?php

namespace App\Support\Messaging;

use App\Models\DispatchAttempt;
use App\Models\Message;
use App\Models\Tenant;
use App\Support\Tenancy\TenantSession;
use Carbon\CarbonImmutable;

/**
 * Applies engine events to the platform's own tables.
 *
 * ## Statuses only move forward
 *
 * A `SENT` event arriving after a `DELIVERED` one is out of order, and applying it
 * would move the message backwards. The rank table below is what stops that. It is
 * not paranoia: events arrive over a network and are retried, so ordering is not
 * guaranteed.
 *
 * ## `DELIVERED` and `READ` are accepted but the platform says so separately
 *
 * The ledger has not closed O3/O4, so the engine does not emit those events yet.
 * This class will apply one if it ever arrives — refusing it would drop evidence —
 * but the capability document reports `delivered_supported: false`, so no client
 * waits for a status that may never come.
 *
 * ## `UNKNOWN` is terminal until a human resolves it
 *
 * A reconciliation outcome is applied by an operator action, not an event, so an
 * event cannot move a message out of `UNKNOWN`. That is the guard against a late
 * `SENT` event silently declaring an ambiguous send successful.
 */
final class StatusEventApplier
{
    /** Higher wins. Only a forward move is applied. */
    private const RANK = [
        'QUEUED' => 0,
        'PROCESSING' => 1,
        'SENT' => 2,
        'DELIVERED' => 3,
        'READ' => 4,
    ];

    public function __construct(
        private readonly TenantSession $session,
        private readonly MessageStatusWriter $writer,
    ) {}

    /**
     * Applies a `message.status` event.
     *
     * @param  array{
     *     engine_message_id: string,
     *     command_id?: string|null,
     *     status: string,
     *     failure_class?: string|null,
     *     error_code?: string|null,
     *     error_message?: string|null,
     *     event_id: string,
     *     occurred_at?: string|null
     * }  $event
     * @return array{applied: bool, reason: string, message_id: string|null}
     */
    public function apply(array $event): array
    {
        // The message is resolved first, because every table this class touches is
        // tenant-owned: `message_status_history` is RLS-protected, so a duplicate
        // check outside a tenant context would run against zero rows and always
        // report "not applied" — which looks like a working deduplicator until the
        // second delivery writes a second row.
        $message = $this->resolveMessage($event['engine_message_id'], $event['command_id'] ?? null);

        if ($message === null) {
            return ['applied' => false, 'reason' => 'unknown_message', 'message_id' => null];
        }

        return $this->session->inTenant($message->tenant, function () use ($message, $event): array {
            $message->refresh();

            // Duplicate check before any write. The unique index would reject the
            // history row anyway, but checking here avoids a transaction that is
            // guaranteed to roll back.
            if ($this->writer->alreadyApplied($event['event_id'])) {
                return ['applied' => false, 'reason' => 'duplicate_event', 'message_id' => $message->public_id];
            }

            $status = (string) $event['status'];

            if ($message->status === 'UNKNOWN') {
                // A human has not resolved the ambiguity. An event that claims an
                // outcome would be overwriting that decision.
                return ['applied' => false, 'reason' => 'awaiting_reconciliation', 'message_id' => $message->public_id];
            }

            if (! $this->isForward($message->status, $status)) {
                return ['applied' => false, 'reason' => 'status_not_forward', 'message_id' => $message->public_id];
            }

            if ($status === 'FAILED') {
                $message->forceFill([
                    'failure_class' => $event['failure_class'] ?? 'TRANSMISSION_REJECTED',
                    'error_code' => $event['error_code'] ?? null,
                    'error_message' => $event['error_message'] ?? null,
                ])->save();
            }

            if ($status === 'SENT' && isset($event['engine_message_id'])) {
                $message->forceFill(['engine_message_id' => $event['engine_message_id']])->save();
            }

            $this->writer->transition(
                $message->fresh(),
                $status,
                'engine_event',
                array_filter([
                    'failure_class' => $event['failure_class'] ?? null,
                    'error_code' => $event['error_code'] ?? null,
                ], static fn ($value) => $value !== null),
                $event['event_id'],
                isset($event['occurred_at']) ? CarbonImmutable::parse($event['occurred_at']) : null,
            );

            // Close the outstanding attempt with the message's final outcome, so
            // the attempt log and the message agree.
            DispatchAttempt::query()
                ->where('message_id', $message->getKey())
                ->whereIn('status', ['DISPATCHING', 'DISPATCHED'])
                ->update([
                    'status' => 'COMPLETED',
                    'completed_at' => now(),
                ]);

            return ['applied' => true, 'reason' => 'ok', 'message_id' => $message->public_id];
        });
    }

    /**
     * Whether `$to` is a forward move from `$from`.
     *
     * `FAILED` is not in the rank table: a message that definitively failed has no
     * accepted transmission to move past, and a late `SENT` for it would mean the
     * platform sent something twice.
     */
    private function isForward(string $from, string $to): bool
    {
        if ($to === 'FAILED') {
            return in_array($from, ['QUEUED', 'PROCESSING'], true);
        }

        if (! isset(self::RANK[$from], self::RANK[$to])) {
            return false;
        }

        return self::RANK[$to] > self::RANK[$from];
    }

    /**
     * Finds the message a status event belongs to.
     *
     * By the engine's message id when it has one, falling back to the command id
     * for an event that carries the provisional id instead (the engine emits a
     * provisional `pending:` id when `sendMessage` resolved without a key).
     */
    private function resolveMessage(string $engineMessageId, ?string $commandId): ?Message
    {
        return $this->session->asSystem(function () use ($engineMessageId, $commandId): ?Message {
            $message = Message::query()
                ->where('engine_message_id', $engineMessageId)
                ->first();

            if ($message === null && $commandId !== null) {
                $message = Message::query()->where('command_id', $commandId)->first();
            }

            if ($message === null) {
                return null;
            }

            // The tenant is loaded here, inside the platform scope, rather than
            // lazily later. `Tenant` is RLS-protected by membership, and by the
            // time this message is scoped back to its tenant the user GUC is empty
            // — so a lazy `$message->tenant` would find nothing and the caller
            // would get an empty tenant rather than the row it already holds the id
            // for. Setting the relation directly also means the returned model is
            // safe to read outside any scope.
            $message->setRelation('tenant', Tenant::query()->find($message->tenant_id));

            return $message;
        });
    }
}
