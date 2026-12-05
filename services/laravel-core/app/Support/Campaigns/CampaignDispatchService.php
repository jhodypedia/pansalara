<?php

namespace App\Support\Campaigns;

use App\Exceptions\ApiException;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\Contact;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\WhatsAppDevice;
use App\Support\ErrorCode;
use App\Support\Messaging\Dispatcher;
use App\Support\Messaging\MessageStatusWriter;
use App\Support\PublicId;
use App\Support\Tenancy\TenantSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Creates and dispatches the message for one campaign recipient.
 *
 * ## Why the scheduler calls this instead of writing `messages` itself
 *
 * `messages.status` has exactly one writer, and it is not Rust. If the scheduler
 * inserted a message row and then classified the outcome, the platform would have
 * two writers that could disagree about the same message — and the customer would
 * see whichever one won. So the scheduler owns *when* and *how fast*; this class
 * owns *what is sent* and *what the platform records about it*.
 *
 * ## Personalisation is resolved here, once, and frozen
 *
 * `{{first_name}}` is filled at this moment and the result is written to
 * `campaign_recipients.rendered_body`. A contact renaming themselves afterwards
 * must not rewrite what was already sent — a recipient log that changes
 * retroactively is worse than no log at all.
 *
 * ## An unresolved placeholder is a SKIP, never a literal send
 *
 * If `{{company}}` has no value for this contact, the recipient becomes `SKIPPED`
 * with the reason and **no message is created**. Sending "Hi {{company}}" to a real
 * person is the single most embarrassing thing a messaging platform can do, and it
 * is always the result of some "it was only a template" shortcut.
 */
final class CampaignDispatchService
{
    public function __construct(
        private readonly TenantSession $session,
        private readonly MessageComposer $composer,
        private readonly Dispatcher $dispatcher,
        private readonly MessageStatusWriter $statuses,
    ) {}

    /**
     * Dispatches one claimed recipient.
     *
     * The caller (the scheduler, over the internal API) has already claimed the
     * recipient and written the attempt row. This method's job is narrower: resolve
     * the body, create the message, and push it to the engine through the same path
     * a single send uses.
     *
     * @return array{outcome: string, message_id: string|null, engine_message_id: string|null, error: array{code: string, message: string}|null, skipped: string|null}
     */
    public function dispatch(string $recipientId): array
    {
        $recipient = $this->loadRecipient($recipientId);

        if ($recipient === null) {
            // The scheduler claimed a row that no longer exists (a cancelled run, a
            // pruned recipient). Answering `refused` rather than throwing means the
            // scheduler records the attempt and moves on instead of retrying a row
            // that will never come back.
            throw new ApiException(
                ErrorCode::NOT_FOUND,
                'The campaign recipient does not exist.',
                ['reason' => 'recipient_not_found'],
            );
        }

        return $this->session->inTenant($recipient->tenant, function () use ($recipient): array {
            return $this->withinTenant($recipient);
        });
    }

    /**
     * @return array{outcome: string, message_id: string|null, engine_message_id: string|null, error: array{code: string, message: string}|null, skipped: string|null}
     */
    private function withinTenant(CampaignRecipient $recipient): array
    {
        // Re-read inside the tenant scope: the row was found under the platform
        // bypass, and every write below must happen with RLS able to check it.
        $recipient = CampaignRecipient::query()->find($recipient->getKey());

        if ($recipient === null) {
            throw new ApiException(ErrorCode::NOT_FOUND, 'The campaign recipient is not visible in its tenant.');
        }

        if ($recipient->status === 'CANCELLED' || $recipient->status === 'SKIPPED') {
            return $this->result('skipped', null, null, null, 'recipient_'.$recipient->status);
        }

        // A recipient with a message already attached is a replay: the scheduler
        // re-dispatched after a lease expiry. Returning the existing outcome rather
        // than sending again is the difference between one message and two.
        if ($recipient->message_id !== null) {
            $existing = Message::query()->find($recipient->message_id);

            return $this->result(
                $this->outcomeFor($existing),
                $existing?->public_id,
                $existing?->engine_message_id,
                $existing?->error_code === null ? null : [
                    'code' => $existing->error_code,
                    'message' => (string) $existing->error_message,
                ],
                null,
            );
        }

        $campaign = Campaign::query()->find($recipient->campaign_id);
        $device = WhatsAppDevice::query()->find($recipient->device_id);

        if ($campaign === null || $device === null) {
            throw new ApiException(
                ErrorCode::NOT_FOUND,
                'The campaign or device for this recipient no longer exists.',
            );
        }

        $contact = $recipient->contact_id === null
            ? null
            : Contact::query()->find($recipient->contact_id);

        $rendered = $this->composer->render($campaign->message_body ?? [], $contact ?? new Contact([
            'phone_e164' => $recipient->phone_e164,
        ]));

        if ($rendered['body'] === null) {
            // No message row, no engine call. The recipient is recorded as skipped
            // with the names of what was missing, which is what lets the customer
            // fix the contact and retry rather than wonder what went out.
            $recipient->forceFill([
                'status' => 'SKIPPED',
                'failure_reason' => $rendered['reason'],
                'completed_at' => now(),
            ])->save();

            Log::info('campaign.recipient.skipped_unresolved', [
                'recipient_id' => $recipient->getKey(),
                'missing' => $rendered['missing'],
            ]);

            return $this->result('skipped', null, null, null, $rendered['reason']);
        }

        $recipient->forceFill(['rendered_body' => $rendered['body']])->save();

        $message = $this->createMessage($campaign, $recipient, $device, $rendered['body']);

        $recipient->forceFill(['message_id' => $message->getKey()])->save();

        // The same push path a single send uses. Nothing about a campaign message's
        // transmission is special, and giving it a second code path would mean two
        // classifications of "did this send" that could drift.
        try {
            $this->dispatcher->push($message, $device);
        } catch (ApiException $e) {
            return $this->result('refused', $message->public_id, null, [
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ], null);
        }

        return $this->result(
            $this->outcomeFor($message->fresh()),
            $message->public_id,
            $message->fresh()->engine_message_id,
            null,
            null,
        );
    }

    /**
     * Creates the outbound message row for a campaign recipient.
     *
     * Mirrors `MessageService::send()`'s persistence, minus the gates that have
     * already run: the audience was filtered by the eligibility view, and the
     * scheduler checked the device before claiming.
     *
     * @param  array<string, mixed>  $body
     */
    private function createMessage(
        Campaign $campaign,
        CampaignRecipient $recipient,
        WhatsAppDevice $device,
        array $body,
    ): Message {
        return DB::transaction(function () use ($campaign, $recipient, $device, $body): Message {
            $message = new Message;
            $message->forceFill([
                'public_id' => PublicId::generate('message'),
                'device_id' => $device->getKey(),
                'contact_id' => $recipient->contact_id,
                'campaign_id' => $campaign->getKey(),
                'campaign_recipient_id' => $recipient->getKey(),
                'direction' => 'OUT',
                'type' => $campaign->message_type,
                'status' => 'QUEUED',
                'to_phone_e164' => $recipient->phone_e164,
                'to_jid' => $this->jid($recipient->phone_e164),
                'body_text' => $campaign->message_type === 'text'
                    ? ($body['text'] ?? null)
                    : null,
                'payload' => $body,
                // The campaign's correlation id, so every message from one run can
                // be traced together in a log search.
                'command_id' => (string) Str::ulid(),
                'correlation_id' => $this->runCorrelationId($recipient),
                'queued_at' => now(),
            ]);
            $message->save();

            $this->statuses->transition($message, 'QUEUED', 'system', [
                'campaign_id' => $campaign->getKey(),
                'campaign_run_id' => $recipient->campaign_run_id,
                'recipient_id' => $recipient->getKey(),
            ]);

            return $message;
        });
    }

    /**
     * Maps a message's current state onto the outcome word the scheduler records.
     *
     * `PROCESSING` and `SENT` both mean "the platform handed it over and knows the
     * engine's id". `UNKNOWN` stays `UNKNOWN` all the way through: the scheduler
     * must never see it as a success.
     */
    private function outcomeFor(?Message $message): string
    {
        if ($message === null) {
            return 'unknown';
        }

        return match ($message->status) {
            'SENT', 'DELIVERED', 'READ', 'PROCESSING' => 'sent',
            'FAILED' => 'refused',
            'SKIPPED', 'CANCELLED' => 'skipped',
            default => 'unknown',
        };
    }

    private function loadRecipient(string $recipientId): ?CampaignRecipient
    {
        return $this->session->asSystem(function () use ($recipientId): ?CampaignRecipient {
            $recipient = CampaignRecipient::query()->find($recipientId);

            if ($recipient === null) {
                return null;
            }

            // The tenant is loaded here, inside the platform scope. `tenants`
            // admits nothing without a tenant or user GUC, so a lazy `->tenant`
            // access after this callback returns would be null.
            $tenant = Tenant::query()->find($recipient->tenant_id);

            if ($tenant === null) {
                return null;
            }

            $recipient->setRelation('tenant', $tenant);

            return $recipient;
        });
    }

    private function runCorrelationId(CampaignRecipient $recipient): string
    {
        $run = CampaignRun::query()->find($recipient->campaign_run_id);

        return (string) ($run?->correlation_id ?? Str::ulid());
    }

    private function jid(string $phone): string
    {
        return ltrim($phone, '+').'@s.whatsapp.net';
    }

    /**
     * @param  array{code: string, message: string}|null  $error
     * @return array{outcome: string, message_id: string|null, engine_message_id: string|null, error: array{code: string, message: string}|null, skipped: string|null}
     */
    private function result(
        string $outcome,
        ?string $messageId,
        ?string $engineMessageId,
        ?array $error,
        ?string $skipped,
    ): array {
        return [
            'outcome' => $outcome,
            'message_id' => $messageId,
            'engine_message_id' => $engineMessageId,
            'error' => $error,
            'skipped' => $skipped,
        ];
    }
}
