<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\Messaging\InboundProcessor;
use App\Support\Messaging\StatusEventApplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The internal surface other Elena services call.
 *
 * ## Not a public API
 *
 * Every route here is behind `VerifyInternalSignature`. Nothing in this controller
 * is reachable with a user's bearer token, and nothing here takes a tenant from the
 * request. A caller proves it holds the internal key; the tenant is derived from
 * the device or message the event concerns.
 *
 * ## `202` for a duplicate is not an error
 *
 * Engine events are at-least-once by design. A redelivered event is the system
 * working as specified, so it answers `202` with `applied: false` and a reason —
 * never a `4xx` that would make the caller's retry logic escalate.
 */
final class InternalMessagingController extends Controller
{
    public function __construct(
        private readonly InboundProcessor $inbound,
        private readonly StatusEventApplier $statuses,
    ) {}

    /**
     * Applies an inbound message event.
     *
     * The body is the normalizer's shape, not the package's raw event: turning a
     * Baileys message into this is the engine's job, and keeping the platform away
     * from wrapper-specific shapes is what makes the adapter replaceable.
     */
    public function inbound(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => ['required', 'string', 'max:128'],
            'device_key' => ['required', 'string', 'max:255'],
            'engine_message_id' => ['required', 'string', 'max:255'],
            'remote_jid' => ['required', 'string', 'max:255'],
            'from_me' => ['sometimes', 'boolean'],
            'content_type' => ['required', 'string', 'max:64'],
            'text' => ['sometimes', 'nullable', 'string', 'max:65536'],
            'caption' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'occurred_at' => ['sometimes', 'nullable', 'date'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        // The event id is recorded as the inbound message's status history source
        // so a duplicate is detectable even for an inbound row: the unique index
        // on `engine_message_id` per device already guards the message itself.
        $message = $this->inbound->process($validated);

        if ($message === null) {
            return ApiResponse::success(
                ['applied' => false, 'reason' => 'duplicate_or_unknown_device'],
                'The event produced no change.',
                status: 202,
            );
        }

        // `conversation_id` is read inside the processor and returned with the
        // message shape, not lazy-loaded here: the processor has already restored
        // the previous tenant context, so a relation access on this line would run
        // without one and throw rather than return null.
        return ApiResponse::success(
            [
                'applied' => true,
                'message_id' => $message->public_id,
                'conversation_id' => $message->getAttribute('conversation_id'),
            ],
            'Inbound message recorded.',
            status: 202,
        );
    }

    /**
     * Applies a `message.status` event.
     */
    public function status(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'event_id' => ['required', 'string', 'max:128'],
            'engine_message_id' => ['required', 'string', 'max:255'],
            'command_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'status' => ['required', 'string', 'in:SENT,DELIVERED,READ,FAILED,UNKNOWN'],
            'failure_class' => ['sometimes', 'nullable', 'string', 'max:64'],
            'error_code' => ['sometimes', 'nullable', 'string', 'max:128'],
            'error_message' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'occurred_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $result = $this->statuses->apply($validated);

        return ApiResponse::success(
            $result,
            $result['applied'] ? 'Status applied.' : 'Status event was not applied.',
            status: 202,
        );
    }
}
