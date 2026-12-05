<?php

namespace App\Support\Messaging;

use App\Models\Message;
use App\Models\MessageStatusHistory;
use Illuminate\Support\Facades\DB;

/**
 * The one place a message's status changes.
 *
 * `messages.status` is a cache of the newest `message_status_history` row. Every
 * write goes through here so the two cannot drift: the column and the history row
 * are written in the same transaction, and there is no code path that moves the
 * column alone.
 *
 * ## Timestamps are stamped with the status, not by the caller
 *
 * The schema enforces that a `SENT` row has `sent_at`, a `FAILED` one `failed_at`,
 * and so on. Stamping here means a caller cannot produce a row the constraint
 * rejects, and a UI timeline can never find a `SENT` message with no send time.
 *
 * ## `event_id` is the duplicate guard
 *
 * An engine event delivered twice — the contract allows it — carries the same
 * `event_id`. The unique index on that column makes the second insert a no-op, so
 * this method does not need to check first. A duplicate that slips through would
 * inflate a timeline and, worse, could overwrite a newer status with an older one.
 */
final class MessageStatusWriter
{
    /**
     * Applies a status transition.
     *
     * @param  array<string, mixed>  $detail
     * @param  string|null  $eventId  The engine event that caused this, when there was one
     */
    public function transition(
        Message $message,
        string $status,
        string $source,
        array $detail = [],
        ?string $eventId = null,
        ?string $occurredAt = null,
    ): void {
        DB::transaction(function () use ($message, $status, $source, $detail, $eventId, $occurredAt): void {
            $attributes = ['status' => $status];

            // The constraint requires the matching timestamp, so it is set here
            // rather than left to each caller.
            match ($status) {
                'SENT' => $attributes['sent_at'] = $message->sent_at ?? now(),
                'DELIVERED' => $attributes['delivered_at'] = $message->delivered_at ?? now(),
                'READ' => $attributes['read_at'] = $message->read_at ?? now(),
                'FAILED' => $attributes['failed_at'] = $message->failed_at ?? now(),
                default => null,
            };

            $message->forceFill($attributes)->save();

            // `occurred_at` may be the engine's own timestamp, which is
            // second-precision and can tie with the previous row. The id is a v7
            // uuid, so a reader ordering by `(message_id, occurred_at, id)` — which
            // the timeline endpoint does — still sees insertion order.
            MessageStatusHistory::create([
                'message_id' => $message->getKey(),
                'status' => $status,
                'source' => $source,
                'event_id' => $eventId,
                'detail' => $detail,
                'occurred_at' => $occurredAt !== null ? $occurredAt : now(),
            ]);
        });
    }

    /**
     * Whether this engine event has already been applied.
     *
     * Used by the inbound and status pipelines before doing any work, so a
     * redelivered event costs one indexed lookup instead of a full re-application
     * that would then be rolled back by the unique index anyway.
     */
    public function alreadyApplied(string $eventId): bool
    {
        return MessageStatusHistory::query()->where('event_id', $eventId)->exists();
    }
}
