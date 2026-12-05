<?php

namespace App\Support\Messaging;

use App\Exceptions\ApiException;
use App\Models\Contact;
use App\Models\Message;
use App\Models\MessageStatusHistory;
use App\Models\WhatsAppDevice;
use App\Support\Billing\PlanLimits;
use App\Support\ErrorCode;
use App\Support\PublicId;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Accepting a message intent and getting it onto the dispatch queue.
 *
 * This is the Laravel half of the pipeline described in `PROMPT.md` §19 steps
 * 1–13. The Rust gateway does 14–20 and the webhook workers do 21; this class
 * stops at `QUEUED`, and that boundary is the point: a public API request must
 * never wait for WhatsApp.
 *
 * ## What `QUEUED` claims, and what it does not
 *
 * It claims exactly one thing: the intent was validated, persisted, and handed to
 * the dispatcher. It does **not** claim the device was reachable, the engine
 * accepted it, or that anything was sent. Those arrive later as status events.
 * Returning anything more optimistic would mean the API told a customer their
 * message went out before it did.
 *
 * ## The validation order is the prompt's order, and it matters
 *
 * Cheap, local checks run before expensive ones, and each produces a distinct code
 * so a client can react correctly:
 *
 *   device ownership   404   (resolved by tenant scope before we are called)
 *   device connected   409   a state problem the operator can fix
 *   recipient format   422   a request problem
 *   consent/suppression 409  a policy refusal, not a client bug
 *   plan quota         402   a billing limit — send them to the upgrade page
 *
 * ## Quota is checked here, not at dispatch
 *
 * `messages_month` is a plan limit; the device's `daily_quota` is its own ceiling.
 * Both are checked before the row is written, so a refused send does not consume
 * quota and does not appear in the sent list as a failed message.
 */
final class MessageService
{
    public function __construct(
        private readonly PhoneNumber $phones,
        private readonly ConsentGate $consent,
        private readonly Dispatcher $dispatcher,
    ) {}

    /**
     * Persists an outbound message and queues it for dispatch.
     *
     * @param  array{
     *     type: string,
     *     to: string,
     *     body_text?: string|null,
     *     payload?: array<string, mixed>,
     *     contact?: Contact|null,
     *     media?: array{bucket: string, object_key: string, mime: string, bytes: int, sha256: string, caption?: string|null}|null
     * }  $intent
     * @param  string|null  $defaultCountry  Used to resolve a national-format number
     */
    public function send(WhatsAppDevice $device, array $intent, ?string $defaultCountry = null): Message
    {
        // A device that is not connected cannot send. Checked here rather than at
        // dispatch so the caller gets a 409 with a fixable cause instead of a
        // message that sits in the queue until someone notices.
        if (! $device->isConnected()) {
            throw new ApiException(
                ErrorCode::DEVICE_NOT_CONNECTED,
                sprintf('Device "%s" is not connected.', $device->name),
                ['reason' => 'device_not_connected', 'status' => $device->status],
            );
        }

        $refusal = MessageTypes::refusalFor($intent['type']);

        if ($refusal !== null) {
            throw new ApiException(
                ErrorCode::UNSUPPORTED_CAPABILITY,
                sprintf('Sending a %s message is not supported.', $intent['type']),
                [
                    'reason' => 'unsupported_send_type',
                    'type' => $intent['type'],
                    'capability' => $refusal['capability'],
                    'limitation_ref' => $refusal['limitation_ref'],
                ],
            );
        }

        $phone = $this->phones->normalize($intent['to'], $defaultCountry);

        // The consent gate can also hand back the contact it found, which saves a
        // second query and — more importantly — guarantees the row attached to the
        // message is the same one that was checked.
        $contact = $intent['contact'] ?? null;

        if ($contact === null) {
            $contact = $this->consent->check($phone, $this->enforceConsent())['contact'];
        }

        $this->assertWithinQuota($device);

        $message = DB::transaction(function () use ($device, $intent, $phone, $contact): Message {
            $message = new Message;
            $message->forceFill([
                'public_id' => PublicId::generate('message'),
                'device_id' => $device->getKey(),
                'contact_id' => $contact?->getKey(),
                'direction' => 'OUT',
                'type' => $intent['type'],
                'status' => 'QUEUED',
                'to_phone_e164' => $phone,
                'to_jid' => $this->phones->toJidUser($phone).'@s.whatsapp.net',
                'body_text' => $intent['body_text'] ?? null,
                'payload' => $this->normalisedPayload($intent),
                'command_id' => (string) Str::ulid(),
                'correlation_id' => (string) Str::ulid(),
                'queued_at' => now(),
            ]);
            $message->save();

            // The first history row records the intent's acceptance. Without it the
            // history would start at SENT and there would be no evidence of when
            // the platform took ownership.
            MessageStatusHistory::create([
                'message_id' => $message->getKey(),
                'status' => 'QUEUED',
                'source' => 'system',
                'detail' => ['type' => $message->type],
            ]);

            if (isset($intent['media']) && $intent['media'] !== null) {
                $message->media()->create([
                    'bucket' => $intent['media']['bucket'],
                    'object_key' => $intent['media']['object_key'],
                    'mime' => $intent['media']['mime'],
                    'bytes' => $intent['media']['bytes'],
                    'sha256' => $intent['media']['sha256'],
                    'caption' => $intent['media']['caption'] ?? null,
                ]);
            }

            return $message;
        });

        // Outside the transaction on purpose. If the push fails, the message is
        // marked FAILED with a pre-transmission class — which is truthful, because
        // it definitively was not sent — and the caller is told.
        $this->dispatcher->push($message, $device);

        return $message->fresh();
    }

    /**
     * Retries a message that failed *definitively*.
     *
     * The single most important rule in this method: `UNKNOWN` is not retryable.
     * An ambiguous send may already have reached the recipient, and retrying it is
     * how someone receives the same message twice. Ambiguity goes to a
     * reconciliation task for a human, never back onto the queue.
     */
    public function retry(Message $message): Message
    {
        if (! $message->isOutbound()) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'Only outbound messages can be retried.',
                ['reason' => 'not_outbound'],
            );
        }

        if ($message->status === 'UNKNOWN') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This message has an unknown outcome and is awaiting reconciliation. Retrying could send it twice.',
                ['reason' => 'ambiguous_outcome_not_retryable'],
            );
        }

        if (! $message->isRetryable()) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                sprintf('A message in state %s cannot be retried.', $message->status),
                ['reason' => 'status_not_retryable', 'status' => $message->status],
            );
        }

        $device = $message->device;

        if ($device === null) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'The device this message was sent from no longer exists.',
                ['reason' => 'device_missing'],
            );
        }

        if (! $device->isConnected()) {
            throw new ApiException(
                ErrorCode::DEVICE_NOT_CONNECTED,
                sprintf('Device "%s" is not connected.', $device->name),
                ['reason' => 'device_not_connected', 'status' => $device->status],
            );
        }

        return DB::transaction(function () use ($message, $device): Message {
            // A retry is a new attempt on the same row, with a new command id so the
            // gateway cannot mistake it for a replay of the first attempt.
            $message->forceFill([
                'status' => 'QUEUED',
                'command_id' => (string) Str::ulid(),
                'error_code' => null,
                'error_message' => null,
                'failure_class' => null,
                'failed_at' => null,
                'queued_at' => now(),
            ])->save();

            MessageStatusHistory::create([
                'message_id' => $message->getKey(),
                'status' => 'QUEUED',
                'source' => 'operator',
                'detail' => ['retry' => true],
            ]);

            $this->dispatcher->push($message, $device);

            return $message->fresh();
        });
    }

    /**
     * Marks a message FAILED for a reason established locally.
     *
     * Used by the dispatcher when the queue itself is unavailable: the message
     * definitively did not leave, so `FAILED` is accurate rather than optimistic.
     */
    public function markPreTransmissionFailure(Message $message, string $code, string $detail): void
    {
        DB::transaction(function () use ($message, $code, $detail): void {
            $message->forceFill([
                'status' => 'FAILED',
                'error_code' => $code,
                'error_message' => $detail,
                'failure_class' => 'PRE_TRANSMISSION',
                'failed_at' => now(),
            ])->save();

            MessageStatusHistory::create([
                'message_id' => $message->getKey(),
                'status' => 'FAILED',
                'source' => 'system',
                'detail' => ['error_code' => $code, 'failure_class' => 'PRE_TRANSMISSION'],
            ]);
        });
    }

    /**
     * The content actually stored on the message.
     *
     * Media bytes are never stored here — only the caption and the descriptor. A
     * base64 blob in a jsonb column would make every message list query drag
     * megabytes.
     *
     * @param  array<string, mixed>  $intent
     * @return array<string, mixed>
     */
    private function normalisedPayload(array $intent): array
    {
        return match ($intent['type']) {
            'text' => ['type' => 'text', 'text' => $intent['body_text'] ?? ''],
            'location' => [
                'type' => 'location',
                'latitude' => $intent['payload']['latitude'] ?? null,
                'longitude' => $intent['payload']['longitude'] ?? null,
                'name' => $intent['payload']['name'] ?? null,
                'address' => $intent['payload']['address'] ?? null,
            ],
            default => array_merge(
                ['type' => $intent['type']],
                array_filter([
                    'caption' => $intent['payload']['caption'] ?? null,
                    'file_name' => $intent['payload']['file_name'] ?? null,
                    'mime' => $intent['media']['mime'] ?? null,
                ], static fn ($value) => $value !== null),
            ),
        };
    }

    /**
     * Enforces the plan's monthly message allowance and the device's daily quota.
     *
     * Both, because they answer different questions. The plan limit is what the
     * customer pays for; the device quota is a safety ceiling on one number, and it
     * is the one that protects them from a ban.
     */
    private function assertWithinQuota(WhatsAppDevice $device): void
    {
        $context = app(TenantContext::class);

        if (! $context->has()) {
            throw new ApiException(ErrorCode::FORBIDDEN, 'No workspace is active.');
        }

        $limits = new PlanLimits($context->tenant());
        $monthLimit = $limits->limit('messages_month');

        if ($monthLimit !== PlanLimits::UNLIMITED) {
            $usedThisMonth = Message::query()
                ->where('direction', 'OUT')
                ->where('created_at', '>=', now()->startOfMonth())
                // Only messages that were actually attempted or are in progress.
                // A refused send must not consume the allowance.
                ->whereIn('status', ['QUEUED', 'PROCESSING', 'SENT', 'DELIVERED', 'READ', 'UNKNOWN'])
                ->count();

            if ($usedThisMonth >= $monthLimit) {
                throw new ApiException(
                    ErrorCode::QUOTA_EXCEEDED,
                    sprintf('Your plan allows %d messages per month. Upgrade to send more.', $monthLimit),
                    [
                        'reason' => 'message_month_limit_reached',
                        'limit' => $monthLimit,
                        'used' => $usedThisMonth,
                    ],
                );
            }
        }

        $sentToday = Message::query()
            ->where('device_id', $device->getKey())
            ->where('direction', 'OUT')
            ->where('created_at', '>=', now()->startOfDay())
            ->whereIn('status', ['QUEUED', 'PROCESSING', 'SENT', 'DELIVERED', 'READ', 'UNKNOWN'])
            ->count();

        if ($sentToday >= $device->daily_quota) {
            throw new ApiException(
                ErrorCode::QUOTA_EXCEEDED,
                sprintf('Device "%s" has reached its daily limit of %d messages.', $device->name, $device->daily_quota),
                [
                    'reason' => 'device_daily_quota_reached',
                    'limit' => $device->daily_quota,
                    'used' => $sentToday,
                ],
            );
        }
    }

    /**
     * Whether this workspace requires recorded consent.
     *
     * Stored in the tenant's `settings` jsonb. Defaults to `true`: a workspace that
     * has never thought about it gets the safe behaviour, and opting out is a
     * deliberate act with a record.
     */
    private function enforceConsent(): bool
    {
        $context = app(TenantContext::class);

        if (! $context->has()) {
            return true;
        }

        $settings = (array) ($context->tenant()->settings ?? []);

        return (bool) ($settings['require_consent'] ?? true);
    }
}
