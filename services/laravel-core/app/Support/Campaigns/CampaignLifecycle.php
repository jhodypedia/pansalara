<?php

namespace App\Support\Campaigns;

use App\Exceptions\ApiException;
use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\CampaignRun;
use App\Models\DeviceQueueState;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * The one place a campaign's status changes.
 *
 * ## Why a service instead of a status column write
 *
 * A campaign's state decides whether the scheduler will touch it, whether its
 * statistics mean anything, and what the customer sees. Letting a controller set
 * `status` directly would allow a completed campaign to be marked running again,
 * which would then be counted as live by the scheduler's own query. So every
 * transition is checked against an explicit table and recorded as an event in the
 * same transaction.
 *
 * ## Pausing is not the same as stopping
 *
 * `PAUSING` exists because a pause takes effect over time: no *new* claims are
 * made, but an attempt already in flight finishes and is recorded. Jumping
 * straight to `PAUSED` would either abandon that attempt (creating ambiguity, which
 * the platform refuses to fabricate) or leave the customer believing nothing is
 * sending while a message is on the wire. `PAUSING` is the honest middle state, and
 * the run becomes `PAUSED` once its lanes have no work in flight.
 *
 * ## Cancelling never aborts a transmission in progress
 *
 * For the same reason: an aborted send whose outcome is unknown is indistinguishable
 * from a sent one, and the platform does not guess. A cancelled campaign lets the
 * in-flight attempt finish and records what happened; everything not yet claimed is
 * cancelled.
 */
final class CampaignLifecycle
{
    /**
     * Moves a campaign to a new status, refusing an illegal transition.
     *
     * @param  array<string, mixed>  $payload  recorded on the event
     */
    public function transition(
        Campaign $campaign,
        string $status,
        string $actorType = 'system',
        ?string $actorId = null,
        array $payload = [],
    ): Campaign {
        if (! in_array($status, Campaign::STATUSES, true)) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'Unknown campaign status.',
                ['reason' => 'invalid_status', 'status' => $status],
            );
        }

        if ($campaign->status === $status) {
            // Idempotent on purpose: a scheduler that retries a transition, or a
            // double-clicked button, must not produce two events for one change.
            return $campaign;
        }

        if (! $campaign->canTransitionTo($status)) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                "A campaign cannot move from {$campaign->status} to {$status}.",
                [
                    'reason' => 'illegal_transition',
                    'from' => $campaign->status,
                    'to' => $status,
                ],
            );
        }

        return DB::transaction(function () use ($campaign, $status, $actorType, $actorId, $payload): Campaign {
            $previous = $campaign->status;

            $campaign->forceFill(['status' => $status])->save();

            $this->recordEvent($campaign, $this->eventTypeFor($status), $actorType, $actorId, [
                'from' => $previous,
                'to' => $status,
                ...$payload,
            ]);

            return $campaign;
        });
    }

    /**
     * Moves a run, and its lanes, into a paused state.
     *
     * The run becomes `PAUSING` when any lane still has an attempt in flight, and
     * `PAUSED` when none does. Lanes that are holding the device move to `PAUSED`
     * so the one-active-lane index keeps them queued ahead of a second campaign.
     */
    public function pause(Campaign $campaign, CampaignRun $run, string $actorType = 'user', ?string $actorId = null): CampaignRun
    {
        if (! $run->canTransitionTo('PAUSING') && $run->status !== 'PAUSING') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                "A run cannot be paused from {$run->status}.",
                ['reason' => 'illegal_transition', 'from' => $run->status, 'to' => 'PAUSING'],
            );
        }

        return DB::transaction(function () use ($campaign, $run, $actorType, $actorId): CampaignRun {
            $inflight = DeviceQueueState::query()
                ->where('campaign_run_id', $run->getKey())
                ->sum('inflight_count');

            $status = $inflight > 0 ? 'PAUSING' : 'PAUSED';

            $run->forceFill([
                'status' => $status,
                'paused_at' => now(),
            ])->save();

            // Lanes stop being claimable immediately, whichever status the run is
            // in. This is the part that actually stops work: the run's status is
            // informational, the lane's status is what the scheduler queries.
            DeviceQueueState::query()
                ->where('campaign_run_id', $run->getKey())
                ->whereIn('status', ['QUEUED', 'RUNNING'])
                ->update(['status' => 'PAUSED', 'lease_owner' => null, 'lease_expires_at' => null]);

            // The campaign mirrors the run's *resolved* status, not the intent.
            // Writing `PAUSING` unconditionally would leave a campaign stuck in
            // "pausing" with nothing in flight — a state the resume path would then
            // have to accept, and the UI would show a spinner forever.
            if ($campaign->canTransitionTo($status)) {
                $campaign->forceFill(['status' => $status])->save();
            }

            $this->recordEvent($campaign, 'paused', $actorType, $actorId, [
                'run_id' => $run->getKey(),
                'inflight' => (int) $inflight,
                'run_status' => $status,
            ]);

            return $run;
        });
    }

    /**
     * Resumes a paused run.
     *
     * `next_eligible_at` becomes `max(persisted, now)` for every lane. The
     * persisted value is preserved so a short pause does not silently reset the
     * cadence, and the `max` is what prevents a long pause from producing a burst:
     * a lane that has been paused for an hour resumes with **one** send, not sixty.
     */
    public function resume(Campaign $campaign, CampaignRun $run, string $actorType = 'user', ?string $actorId = null): CampaignRun
    {
        if ($run->status !== 'PAUSED' && $run->status !== 'PAUSING') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                "A run cannot be resumed from {$run->status}.",
                ['reason' => 'illegal_transition', 'from' => $run->status, 'to' => 'RUNNING'],
            );
        }

        return DB::transaction(function () use ($campaign, $run, $actorType, $actorId): CampaignRun {
            $run->forceFill([
                'status' => 'RUNNING',
                'resumed_at' => now(),
            ])->save();

            // One statement, so the `max` is evaluated against each lane's own
            // persisted instant rather than a value computed in PHP and written back
            // with a race window.
            DB::statement(
                <<<'SQL'
                UPDATE device_queue_state
                   SET status = 'RUNNING',
                       next_eligible_at = GREATEST(next_eligible_at, now()),
                       updated_at = now()
                 WHERE campaign_run_id = ?
                   AND status IN ('PAUSED', 'PAUSED_DEVICE', 'PAUSED_ENGINE', 'QUEUED')
                SQL,
                [$run->getKey()],
            );

            $campaign->forceFill(['status' => 'RUNNING'])->save();

            $this->recordEvent($campaign, 'resumed', $actorType, $actorId, [
                'run_id' => $run->getKey(),
            ]);

            return $run;
        });
    }

    /**
     * Cancels a run: nothing new is claimed, everything unclaimed is cancelled.
     *
     * An attempt already in flight is deliberately left alone. It completes and is
     * recorded — a send whose outcome nobody observed is not a cancellation, it is
     * an ambiguity.
     */
    public function cancel(Campaign $campaign, CampaignRun $run, string $actorType = 'user', ?string $actorId = null): CampaignRun
    {
        if (! $run->canTransitionTo('CANCELLED')) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                "A run cannot be cancelled from {$run->status}.",
                ['reason' => 'illegal_transition', 'from' => $run->status, 'to' => 'CANCELLED'],
            );
        }

        return DB::transaction(function () use ($campaign, $run, $actorType, $actorId): CampaignRun {
            $run->forceFill([
                'status' => 'CANCELLED',
                'cancelled_at' => now(),
            ])->save();

            DeviceQueueState::query()
                ->where('campaign_run_id', $run->getKey())
                ->whereIn('status', ['QUEUED', 'RUNNING', 'PAUSED', 'PAUSED_DEVICE', 'PAUSED_ENGINE'])
                ->update(['status' => 'CANCELLED', 'lease_owner' => null, 'lease_expires_at' => null]);

            // Only unclaimed recipients. A `PROCESSING` recipient has an attempt on
            // the wire and must be resolved by its outcome, not overwritten here.
            DB::statement(
                <<<'SQL'
                UPDATE campaign_recipients
                   SET status = 'CANCELLED',
                       completed_at = now(),
                       updated_at = now()
                 WHERE campaign_run_id = ?
                   AND status IN ('QUEUED', 'RETRY_READY')
                SQL,
                [$run->getKey()],
            );

            $campaign->forceFill(['status' => 'CANCELLED'])->save();

            $this->recordEvent($campaign, 'cancelled', $actorType, $actorId, [
                'run_id' => $run->getKey(),
            ]);

            return $run;
        });
    }

    /**
     * Appends a campaign event.
     *
     * Also the realtime path's durable half: a client that was disconnected reads
     * these rows to catch up.
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordEvent(
        Campaign $campaign,
        string $eventType,
        string $actorType = 'system',
        ?string $actorId = null,
        array $payload = [],
    ): CampaignEvent {
        return CampaignEvent::create([
            'campaign_id' => $campaign->getKey(),
            'campaign_run_id' => $payload['run_id'] ?? null,
            'event_type' => $eventType,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'payload' => $payload,
            'occurred_at' => now(),
        ]);
    }

    private function eventTypeFor(string $status): string
    {
        return match ($status) {
            'SCHEDULED' => 'scheduled',
            'RUNNING' => 'started',
            'PAUSING', 'PAUSED' => 'paused',
            'CANCELLED' => 'cancelled',
            'COMPLETED' => 'completed',
            'FAILED' => 'failed',
            'ARCHIVED' => 'archived',
            default => 'updated',
        };
    }
}
