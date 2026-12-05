<?php

namespace App\Support\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Publishes campaign progress derived from the base tables.
 *
 * ## One event per recipient would be a denial of service against the customer
 *
 * A 50,000-recipient campaign would emit 50,000 broadcasts, and the browser would
 * spend its whole time re-rendering a counter. So a progress tick is throttled per
 * run: at most one event every `THROTTLE_MS`, with terminal states always emitted
 * regardless. The customer sees a progress bar that moves, not one that strobes.
 *
 * ## The numbers are always recomputed, never accumulated
 *
 * Every payload is a fresh `GROUP BY` over `campaign_recipients`, exposed through
 * `CampaignMaterializer::recomputeStatistics()`. A counter incremented per send would
 * drift on the first retry, and a drifted progress bar is indistinguishable from a
 * stalled campaign.
 *
 * ## Throttling is per run and short-lived
 *
 * The cache key carries the run id and is written with the throttle window as its
 * TTL, so it expires on its own and no cleanup is needed. If the cache is unavailable
 * the tick is still emitted — losing a throttle must not lose the event.
 */
final class CampaignProgressReporter
{
    /**
     * How often a running campaign may emit an event, in milliseconds.
     *
     * One per second is faster than a person can read and slow enough that the
     * message volume is bounded by the duration of the campaign rather than by the
     * size of the audience.
     */
    public const THROTTLE_MS = 1000;

    public function __construct(private readonly CampaignMaterializer $materializer) {}

    /**
     * Reports the current state of a run.
     *
     * @return CampaignProgress|null Null when the tick was throttled away.
     */
    public function report(Campaign $campaign, CampaignRun $run, bool $force = false): ?CampaignProgress
    {
        if (! $this->shouldEmit($run, $force)) {
            return null;
        }

        // Recomputed *before* the event row is written, so the row's payload and the
        // statistics a client reads afterwards describe the same instant.
        $this->materializer->recomputeStatistics($run);

        $statistics = $this->statistics($run);

        // The durable half: a client that was disconnected reads this back and
        // catches up. `seq` is picked from the row, so the broadcast and the log can
        // never disagree about which event came first.
        $event = app(CampaignLifecycle::class)->recordEvent(
            $campaign,
            'progress',
            'system',
            null,
            ['run_id' => $run->getKey(), 'statistics' => $statistics],
        );

        // `seq` is assigned by the database (`bigserial`), so the returned model does
        // not carry it until the row is re-read. Broadcasting without this would put
        // `0` on every event and break the client's gap detection.
        $event->refresh();

        $broadcast = new CampaignProgress(
            tenantId: $campaign->tenant_id,
            campaignPublicId: $campaign->public_id,
            eventType: 'progress',
            seq: (int) $event->seq,
            statistics: $statistics,
            runPublicId: $run->public_id,
            occurredAt: $event->occurred_at?->toIso8601String(),
        );

        $this->broadcast($broadcast);

        return $broadcast;
    }

    /**
     * Emits only when the throttle window has passed, or when told to.
     */
    private function shouldEmit(CampaignRun $run, bool $force): bool
    {
        if ($force) {
            return true;
        }

        $key = 'campaign.progress.'.$run->getKey();

        try {
            // `add` is atomic: only the first caller within the window wins, so two
            // workers finishing at once emit one event between them rather than two.
            return Cache::add($key, 1, now()->addMilliseconds(self::THROTTLE_MS));
        } catch (\Throwable $e) {
            // A cache outage must not silence progress. Emitting is the safe failure:
            // the worst case is a chatty feed, not a stuck one.
            Log::warning('campaign.progress.throttle_unavailable', ['error' => $e->getMessage()]);

            return true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function statistics(CampaignRun $run): array
    {
        $statistics = $run->statistics()->first();

        if ($statistics === null) {
            return [];
        }

        return [
            'total' => $statistics->total,
            'queued' => $statistics->queued,
            'processing' => $statistics->processing,
            'sent' => $statistics->sent,
            'failed' => $statistics->failed,
            'skipped' => $statistics->skipped,
            'cancelled' => $statistics->cancelled,
            'unknown' => $statistics->unknown,
            'remaining' => $statistics->remaining,
        ];
    }

    private function broadcast(CampaignProgress $progress): void
    {
        try {
            broadcast($progress);
        } catch (\Throwable $e) {
            // The durable row is already written. A transport failure means a live
            // client is one tick behind, not that progress was lost — so it is logged
            // and swallowed rather than failing the dispatch that triggered it.
            Log::warning('campaign.progress.broadcast_failed', ['error' => $e->getMessage()]);
        }
    }
}
