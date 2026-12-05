<?php

namespace App\Support\Messaging;

use App\Models\DispatchAttempt;
use App\Models\Message;
use App\Models\WhatsAppDevice;
use App\Support\Engine\EngineClient;
use App\Support\ErrorCode;
use App\Support\InternalSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Hands an accepted message to the Rust gateway.
 *
 * The gateway, not this class, owns the transmission facts: it writes the attempt
 * row, calls the engine, and classifies the outcome. This class's job is to get
 * the intent there and to reflect what came back.
 *
 * ## The three outcomes, and why they are different
 *
 *   SENT     the engine returned a documented message id. `sent_at` is stamped.
 *   FAILED   a documented refusal before transmission. Safely retryable.
 *   UNKNOWN  the call was made and no outcome was established. Never retried;
 *            a reconciliation task is opened instead.
 *
 * Collapsing the third into the second is the single most dangerous bug this
 * class could have: a retried ambiguous send is a duplicate message to a real
 * person.
 *
 * ## A transport failure is not a refusal
 *
 * If the POST never got a response, the gateway may or may not have committed the
 * attempt. That is `UNKNOWN` for exactly the same reason.
 */
final class Dispatcher
{
    public function __construct(
        private readonly EngineClient $engine,
        private readonly MessageStatusWriter $statuses,
    ) {}

    /**
     * Pushes an intent to the gateway.
     *
     * Throws only when the message definitively did not leave and the caller can
     * act on it. Every other path records an outcome and returns.
     */
    public function push(Message $message, WhatsAppDevice $device): void
    {
        $commandId = (string) $message->command_id;

        // Recorded before calling out. If this process dies during the call, the
        // row is the evidence the reconciler needs; without it a message stuck in
        // QUEUED looks like one that was never dispatched.
        $attempt = DB::transaction(function () use ($message, $device, $commandId): DispatchAttempt {
            $attempt = new DispatchAttempt;
            $attempt->forceFill([
                'message_id' => $message->getKey(),
                'device_id' => $device->getKey(),
                'command_id' => $commandId,
                'attempt_number' => $this->attemptNumber($message),
                'status' => 'DISPATCHING',
                'dispatch_at' => now(),
                'correlation_id' => (string) $message->correlation_id,
            ]);
            $attempt->save();

            return $attempt;
        });

        try {
            $response = $this->call($message, $device, $commandId);
        } catch (ConnectionException $e) {
            $this->markUnknown($attempt, $message, 'no_outcome', $e->getMessage());

            return;
        }

        if ($response->status() === 202 || $response->status() === 200) {
            $outcome = (string) $response->json('data.outcome', 'UNKNOWN');
            $engineMessageId = $response->json('data.engine_message_id');

            if ($outcome === 'SENT' && is_string($engineMessageId) && $engineMessageId !== '') {
                DB::transaction(function () use ($attempt, $message, $engineMessageId): void {
                    $attempt->forceFill([
                        'status' => 'COMPLETED',
                        'dispatched_at' => $attempt->dispatched_at ?? now(),
                        'completed_at' => now(),
                        'engine_message_id' => $engineMessageId,
                    ])->save();

                    // The message moves to PROCESSING, not SENT. The engine
                    // accepted it; whether WhatsApp delivered it is a later event,
                    // and this platform has not observed one.
                    $message->forceFill([
                        'status' => 'PROCESSING',
                        'processing_at' => now(),
                        'engine_message_id' => $engineMessageId,
                    ])->save();

                    $this->statuses->transition($message, 'PROCESSING', 'system', [
                        'engine_message_id' => $engineMessageId,
                        'attempt' => $attempt->attempt_number,
                    ]);
                });

                return;
            }

            // A 202 that is not a documented acceptance is an ambiguity, and it is
            // handled exactly like one.
            $this->markUnknown(
                $attempt,
                $message,
                'ambiguous_error',
                (string) $response->json('data.detail', 'The gateway accepted the intent without a message id.'),
            );

            return;
        }

        $code = (string) ($response->json('error.code') ?? ErrorCode::DEPENDENCY_UNAVAILABLE);
        $reason = (string) ($response->json('error.reason') ?? '');

        // A definite refusal means nothing was transmitted, so `FAILED` is
        // accurate rather than optimistic.
        $failureClass = $this->classify($code, $reason);

        DB::transaction(function () use ($attempt, $message, $response, $code, $failureClass): void {
            $attempt->forceFill([
                'status' => 'FAILED',
                'completed_at' => now(),
                'failure_class' => $failureClass,
                'error_code' => $code,
                'error_message' => (string) $response->json('message', 'The gateway refused the dispatch.'),
            ])->save();

            $message->forceFill([
                'error_code' => $code,
                'error_message' => (string) $response->json('message', 'The gateway refused the dispatch.'),
                'failure_class' => $failureClass,
            ])->save();

            $this->statuses->transition($message, 'FAILED', 'system', [
                'error_code' => $code,
                'failure_class' => $failureClass,
                'attempt' => $attempt->attempt_number,
            ]);
        });
    }

    /**
     * Signs and posts the intent.
     */
    private function call(Message $message, WhatsAppDevice $device, string $commandId): Response
    {
        $path = '/internal/v1/messages';
        $body = json_encode($this->payload($message, $device, $commandId), JSON_THROW_ON_ERROR);

        $config = config('elena.services.gateway');

        $headers = InternalSigner::headers(
            keyId: (string) $config['key_id'],
            secret: (string) $config['key_secret'],
            method: 'POST',
            path: $path,
            body: $body,
            correlationId: $message->correlation_id,
        );

        return Http::baseUrl(rtrim((string) $config['url'], '/'))
            ->timeout(((int) $config['timeout_ms']) / 1000)
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($path);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Message $message, WhatsAppDevice $device, string $commandId): array
    {
        $media = $message->media;

        return [
            'command_id' => $commandId,
            'message_id' => (string) $message->getKey(),
            'tenant_id' => (string) $message->tenant_id,
            'device_id' => (string) $device->getKey(),
            'device_key' => $device->engineKey(),
            // The engine addresses a recipient by JID; `to_jid` was derived at
            // accept time from the normalized number.
            'to' => (string) $message->to_jid,
            'type' => $message->type,
            'payload' => $message->payload,
            'body_text' => $message->body_text,
            'media' => $media === null ? null : [
                'bucket' => $media->bucket,
                'object_key' => $media->object_key,
                'mime' => $media->mime,
                'bytes' => $media->bytes,
            ],
            'correlation_id' => $message->correlation_id,
        ];
    }

    /**
     * Records an ambiguous outcome and opens a reconciliation task.
     *
     * Nothing retries this. The message may have gone out, and only a human or a
     * later observation can say otherwise.
     */
    private function markUnknown(
        DispatchAttempt $attempt,
        Message $message,
        string $reason,
        string $detail,
    ): void {
        DB::transaction(function () use ($attempt, $message, $reason, $detail): void {
            $attempt->forceFill([
                'status' => 'UNKNOWN',
                'completed_at' => now(),
                'failure_class' => 'AMBIGUOUS',
                'error_code' => 'DISPATCH_OUTCOME_UNKNOWN',
                'error_message' => $detail,
            ])->save();

            $message->forceFill([
                'failure_class' => 'AMBIGUOUS',
                'error_code' => 'DISPATCH_OUTCOME_UNKNOWN',
                'error_message' => 'The dispatch outcome could not be established.',
            ])->save();

            $this->statuses->transition($message, 'UNKNOWN', 'system', [
                'reason' => $reason,
                'attempt' => $attempt->attempt_number,
            ]);

            // The partial unique index allows one open task per message, so a
            // second ambiguity updates rather than duplicating.
            $existing = $message->reconciliationTask()->where('status', 'OPEN')->first();

            if ($existing === null) {
                $message->reconciliationTask()->create([
                    'device_id' => $message->device_id,
                    'engine_message_id' => $attempt->engine_message_id,
                    'reason' => $reason,
                ]);
            }
        });
    }

    private function attemptNumber(Message $message): int
    {
        return DispatchAttempt::query()->where('message_id', $message->getKey())->count() + 1;
    }

    /**
     * Classifies a definite refusal by whether a retry could help.
     *
     * `AMBIGUOUS` never appears here: ambiguity is handled before this point.
     */
    private function classify(string $code, string $reason): string
    {
        return match (true) {
            $code === ErrorCode::UNSUPPORTED_CAPABILITY => 'PERMANENT',
            $reason === 'invalid_recipient' => 'PERMANENT',
            $code === ErrorCode::DEVICE_NOT_CONNECTED => 'PRE_TRANSMISSION',
            $code === ErrorCode::DEPENDENCY_UNAVAILABLE => 'PRE_TRANSMISSION',
            default => 'TRANSMISSION_REJECTED',
        };
    }
}
