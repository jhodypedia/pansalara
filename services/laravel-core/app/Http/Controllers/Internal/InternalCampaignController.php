<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Support\ApiResponse;
use App\Support\Campaigns\CampaignDispatchService;
use App\Support\Campaigns\CampaignProgressReporter;
use App\Support\Tenancy\TenantSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The campaign dispatch surface the Rust scheduler calls.
 *
 * ## One message, one attempt
 *
 * The scheduler has already claimed the recipient and written the attempt row by
 * the time it calls this. So this endpoint is not "start a campaign" — it is
 * "dispatch the recipient I hold", and it must be safe to call twice for the same
 * recipient. It is: the recipient's `message_id` is checked first, and a replay
 * returns the recorded outcome rather than creating a second message.
 *
 * ## Why the scheduler does not call the engine directly
 *
 * Because `messages.status` has one writer. If Rust wrote message rows, the
 * platform would have two writers that could disagree, and the customer would see
 * one of them at random. Rust decides *when*; this endpoint decides *what is
 * recorded*.
 *
 * ## Progress is reported here, after the outcome is durable
 *
 * The statistics a customer watches are a `GROUP BY` over `campaign_recipients`, and
 * this is the place that recipient's outcome is written. Reporting from anywhere else
 * would be reporting a number that has not been computed yet.
 */
final class InternalCampaignController extends Controller
{
    public function __construct(
        private readonly CampaignDispatchService $dispatcher,
        private readonly CampaignProgressReporter $progress,
        private readonly TenantSession $session,
    ) {}

    /**
     * Dispatches one claimed campaign recipient.
     */
    public function dispatch(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipient_id' => ['required', 'uuid'],
        ]);

        $result = $this->dispatcher->dispatch($validated['recipient_id']);

        // A progress tick is a side effect of a successful dispatch, not a part of
        // it: a failure to report must never turn a recorded send into a 500 that
        // makes the scheduler retry a recipient that was already messaged.
        try {
            $this->report($validated['recipient_id']);
        } catch (\Throwable $e) {
            Log::warning('campaign.progress.report_failed', [
                'recipient_id' => $validated['recipient_id'],
                'error' => $e->getMessage(),
            ]);
        }

        return ApiResponse::success(
            $result,
            'Campaign recipient dispatched.',
            status: 202,
        );
    }

    /**
     * Reports the run this recipient belongs to.
     */
    private function report(string $recipientId): void
    {
        $recipient = $this->session->asSystem(
            static fn () => CampaignRecipient::query()->find($recipientId),
        );

        if (! $recipient instanceof CampaignRecipient) {
            return;
        }

        $this->session->inTenant($recipient->tenant, function () use ($recipient): void {
            $campaign = Campaign::query()->find($recipient->campaign_id);
            $run = CampaignRun::query()->find($recipient->campaign_run_id);

            if ($campaign === null || $run === null) {
                return;
            }

            $this->progress->report($campaign, $run);
        });
    }
}
