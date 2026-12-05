<?php

namespace App\Support\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\CampaignRun;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A campaign progress event, broadcast to the workspace.
 *
 * ## The payload is derived from rows, never accumulated
 *
 * Every field here is read from `campaign_recipients` / `campaign_statistics` at the
 * moment of broadcast. Nothing is incremented in memory and pushed. A counter that is
 * incremented is a counter that drifts the first time a send is retried, and a
 * progress bar that drifts is worse than one that updates a second late.
 *
 * ## `seq` is the client's gap detector
 *
 * The client keeps the last `seq` it applied. An event with a higher number is
 * applied; a missing one means it must re-read the event log for that campaign. That
 * is why the sequence comes from the database rather than from a counter here.
 *
 * ## Broadcasting is Phase 7's transport
 *
 * This class defines the payload and the channel; whether it is delivered over
 * Reverb, Redis or nothing at all is a transport decision that Phase 7 makes. Today
 * `BROADCAST_CONNECTION=log`, so an event is written to the log and no socket is
 * opened — the durable half (the `campaign_events` row) is written by
 * `CampaignLifecycle::recordEvent()` either way, and the UI can poll for it.
 */
final class CampaignProgress implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $statistics
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $campaignPublicId,
        public readonly string $eventType,
        public readonly int $seq,
        public readonly array $statistics,
        public readonly ?string $runPublicId = null,
        public readonly ?string $occurredAt = null,
    ) {}

    /**
     * Builds the event from a persisted campaign event row.
     *
     * The row is the source of truth. If the statistics in its payload are stale, the
     * ones passed in from the caller's fresh recomputation win — because the customer
     * is looking at the fresh ones.
     */
    public static function fromEvent(CampaignEvent $event, Campaign $campaign, ?CampaignRun $run, array $statistics): self
    {
        return new self(
            tenantId: $campaign->tenant_id,
            campaignPublicId: $campaign->public_id,
            eventType: $event->event_type,
            seq: (int) $event->seq,
            statistics: $statistics,
            runPublicId: $run?->public_id,
            occurredAt: $event->occurred_at?->toIso8601String(),
        );
    }

    /**
     * The workspace's campaign channel.
     *
     * Private, not public: a progress feed carries a campaign's name and its send
     * counts, which is customer data. The authorisation callback lives in
     * `routes/channels.php` and is registered in Phase 7 alongside the token
     * endpoint that authenticates a socket.
     */
    public function broadcastOn(): Channel
    {
        return new PrivateChannel('tenant.'.$this->tenantId.'.campaigns');
    }

    public function broadcastAs(): string
    {
        return 'campaign.progress';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'campaign_id' => $this->campaignPublicId,
            'run_id' => $this->runPublicId,
            'event_type' => $this->eventType,
            'seq' => $this->seq,
            'statistics' => $this->statistics,
            'occurred_at' => $this->occurredAt ?? now()->toIso8601String(),
        ];
    }
}
