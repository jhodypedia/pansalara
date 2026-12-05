<?php

namespace App\Http\Controllers\Messages;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Messages\SendLocationRequest;
use App\Http\Requests\Messages\SendMediaRequest;
use App\Http\Requests\Messages\SendTextRequest;
use App\Models\Message;
use App\Models\WhatsAppDevice;
use App\Support\ApiResponse;
use App\Support\ErrorCode;
use App\Support\Messaging\Idempotency;
use App\Support\Messaging\MediaInspector;
use App\Support\Messaging\MediaStore;
use App\Support\Messaging\MessageService;
use App\Support\Messaging\MessageTypes;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Single-message sends and the message log.
 *
 * ## Every send answers `202`, never `200`
 *
 * The response says "accepted and queued". It does not say "sent", and the status
 * field in the body says `QUEUED`. A caller that needs to know when it actually
 * went out subscribes to the event feed or polls the message — which is the
 * truthful model, because the platform genuinely does not know at this point.
 *
 * ## Idempotency is offered, not required
 *
 * `Idempotency-Key` is honoured when present. A client that guards its own
 * double-submit does not need it; an API integration retrying on timeout
 * absolutely does, and it is the difference between one message and two.
 */
final class MessageController extends Controller
{
    public function __construct(
        private readonly MessageService $messages,
        private readonly MediaInspector $inspector,
        private readonly MediaStore $media,
        private readonly Idempotency $idempotency,
    ) {}

    public function sendText(SendTextRequest $request): JsonResponse
    {
        return $this->idempotency->run($request, 'messages.send-text', function () use ($request): JsonResponse {
            $device = $this->resolveDevice($request->string('device_id')->toString());

            $message = $this->messages->send($device, [
                'type' => 'text',
                'to' => $request->string('to')->toString(),
                'body_text' => $request->string('text')->toString(),
            ], $this->defaultCountry());

            return $this->accepted($message);
        });
    }

    public function sendLocation(SendLocationRequest $request): JsonResponse
    {
        return $this->idempotency->run($request, 'messages.send-location', function () use ($request): JsonResponse {
            $device = $this->resolveDevice($request->string('device_id')->toString());

            $message = $this->messages->send($device, [
                'type' => 'location',
                'to' => $request->string('to')->toString(),
                'payload' => [
                    'latitude' => (float) $request->input('latitude'),
                    'longitude' => (float) $request->input('longitude'),
                    'name' => $request->input('name'),
                    'address' => $request->input('address'),
                ],
            ], $this->defaultCountry());

            return $this->accepted($message);
        });
    }

    public function sendImage(SendMediaRequest $request): JsonResponse
    {
        return $this->sendMedia($request, 'image');
    }

    public function sendVideo(SendMediaRequest $request): JsonResponse
    {
        return $this->sendMedia($request, 'video');
    }

    public function sendDocument(SendMediaRequest $request): JsonResponse
    {
        return $this->sendMedia($request, 'document');
    }

    /**
     * The shared media path.
     *
     * The declared type is checked against what the bytes actually are, and the
     * endpoint's expected kind is checked against both. Sending an image to
     * `/send-document` is refused rather than silently sent as the other type,
     * because the recipient's client renders it differently.
     */
    private function sendMedia(SendMediaRequest $request, string $expectedKind): JsonResponse
    {
        return $this->idempotency->run($request, 'messages.send-'.$expectedKind, function () use ($request, $expectedKind): JsonResponse {
            $device = $this->resolveDevice($request->string('device_id')->toString());

            $file = $request->file('file');

            if ($file === null) {
                throw new ApiException(ErrorCode::VALIDATION_ERROR, 'A file is required.', [
                    'reason' => 'file_required',
                ]);
            }

            $declaredMime = $request->string('mime')->toString();

            if (! isset(MessageTypes::MEDIA_MIME[$declaredMime])) {
                throw new ApiException(
                    ErrorCode::VALIDATION_ERROR,
                    sprintf('The type "%s" cannot be sent.', $declaredMime),
                    [
                        'reason' => 'mime_not_allowed',
                        'mime' => $declaredMime,
                        'allowed' => array_keys(MessageTypes::MEDIA_MIME),
                    ],
                );
            }

            $detected = $this->inspector->detect(
                $file->getRealPath(),
                $declaredMime,
                (int) $request->input('bytes', 0),
            );

            if ($detected->kind !== $expectedKind) {
                throw new ApiException(
                    ErrorCode::VALIDATION_ERROR,
                    sprintf(
                        'This endpoint sends %s files, but the upload is a %s.',
                        $expectedKind,
                        $detected->kind,
                    ),
                    ['reason' => 'media_kind_mismatch', 'expected' => $expectedKind, 'actual' => $detected->kind],
                );
            }

            $stored = $this->media->store($file->getRealPath(), $detected);

            $message = $this->messages->send($device, [
                'type' => $expectedKind,
                'to' => $request->string('to')->toString(),
                'payload' => [
                    'caption' => $request->input('caption'),
                    'file_name' => $request->input('file_name') ?? $file->getClientOriginalName(),
                ],
                'media' => $stored + ['caption' => $request->input('caption')],
            ], $this->defaultCountry());

            return $this->accepted($message);
        });
    }

    /**
     * The message log for the tenant.
     *
     * Filterable by device, direction, status and type — the four things a support
     * engineer actually asks for. Paged because a busy workspace has hundreds of
     * thousands.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Message::query()->orderByDesc('created_at');

        foreach (['direction', 'status', 'type'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->string($field)->toString());
            }
        }

        if ($request->filled('device_id')) {
            $device = WhatsAppDevice::query()
                ->where('public_id', $request->string('device_id')->toString())
                ->first();

            // An unknown device id yields an empty list rather than a 404: a filter
            // is not a lookup, and a list endpoint that errors on one bad filter is
            // awkward to use from a UI.
            $query->where('device_id', $device?->getKey() ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($request->filled('contact_id')) {
            $query->where('contact_id', $request->string('contact_id')->toString());
        }

        $page = $query->paginate(min((int) $request->integer('per_page', 25), 100));

        return ApiResponse::success(
            ['messages' => collect($page->items())->map(fn (Message $m) => $this->summarise($m))->all()],
            meta: ['pagination' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ]],
        );
    }

    public function show(string $message): JsonResponse
    {
        $message = $this->resolveMessage($message);

        return ApiResponse::success(['message' => $this->detail($message)]);
    }

    /**
     * Retries a definitively failed message.
     *
     * `UNKNOWN` is refused by `MessageService::retry()` with a 409 that explains
     * why. This endpoint exists so a customer does not have to recreate the
     * message by hand, not so an ambiguous one can be pushed through twice.
     */
    public function retry(string $message): JsonResponse
    {
        $message = $this->resolveMessage($message);

        $retried = $this->messages->retry($message);

        return ApiResponse::success(
            ['message' => $this->summarise($retried)],
            'Message re-queued for dispatch.',
            status: 202,
        );
    }

    /**
     * The message types this platform can and cannot send.
     *
     * Served from the API rather than hard-coded in each client, so a client that
     * renders a composer reads the same list the server enforces. A UI that offers a
     * type the API refuses is worse than one that does not offer it.
     */
    public function capabilities(): JsonResponse
    {
        return ApiResponse::success([
            'supported' => array_keys(MessageTypes::SUPPORTED),
            'refused' => MessageTypes::allRefusals(),
            'media_mime' => array_keys(MessageTypes::MEDIA_MIME),
            'max_media_bytes' => MediaInspector::MAX_BYTES,
            // `DELIVERED` and `READ` stay false until ledger O3/O4 close. Reporting
            // them as available would make a client wait for a status that will
            // never arrive.
            'delivered_supported' => false,
            'read_supported' => false,
        ]);
    }

    private function accepted(Message $message): JsonResponse
    {
        return ApiResponse::success(
            ['message' => $this->summarise($message)],
            'Message accepted and queued for dispatch.',
            status: 202,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function summarise(Message $message): array
    {
        return [
            'id' => $message->public_id,
            'direction' => $message->direction,
            'type' => $message->type,
            'status' => $message->status,
            'to' => $message->to_phone_e164,
            'body_text' => $message->body_text,
            'device_id' => $message->device?->public_id,
            'error_code' => $message->error_code,
            'error_message' => $message->error_message,
            'queued_at' => $message->queued_at?->toIso8601String(),
            'sent_at' => $message->sent_at?->toIso8601String(),
            'failed_at' => $message->failed_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * The detail payload, including the status history and the attempt log.
     *
     * The history is what makes an `UNKNOWN` actionable: it shows the attempt was
     * made and no outcome arrived, rather than leaving an operator to guess.
     *
     * @return array<string, mixed>
     */
    private function detail(Message $message): array
    {
        return $this->summarise($message) + [
            'payload' => $message->payload,
            'engine_message_id' => $message->engine_message_id,
            'failure_class' => $message->failure_class,
            'delivered_at' => $message->delivered_at?->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
            // Explicitly null rather than a fabricated timestamp: the ledger has not
            // confirmed the receipt event shape, so the platform cannot report one.
            'delivery_supported' => false,
            // Ordered by insertion, not by the engine's timestamp: `occurred_at`
            // is second-precision, and two transitions in the same second would
            // otherwise come back in an arbitrary order. The id is a v7 uuid, so it
            // is insertion order.
            'history' => $message->statusHistory()
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->get()
                ->map(fn ($h) => [
                    'status' => $h->status,
                    'source' => $h->source,
                    'detail' => $h->detail,
                    'occurred_at' => $h->occurred_at?->toIso8601String(),
                ])
                ->all(),
            'attempts' => $message->attempts()
                ->orderBy('attempt_number')
                ->get()
                ->map(fn ($a) => [
                    'attempt_number' => $a->attempt_number,
                    'status' => $a->status,
                    'failure_class' => $a->failure_class,
                    'error_code' => $a->error_code,
                    'dispatched_at' => $a->dispatched_at?->toIso8601String(),
                    'completed_at' => $a->completed_at?->toIso8601String(),
                ])
                ->all(),
            'media' => $message->media === null ? null : [
                'mime' => $message->media->mime,
                'bytes' => $message->media->bytes,
                'caption' => $message->media->caption,
            ],
            'reconciliation' => $message->reconciliationTask === null ? null : [
                'status' => $message->reconciliationTask->status,
                'reason' => $message->reconciliationTask->reason,
            ],
        ];
    }

    private function resolveDevice(string $publicId): WhatsAppDevice
    {
        return WhatsAppDevice::query()->where('public_id', $publicId)->firstOrFail();
    }

    private function resolveMessage(string $publicId): Message
    {
        return Message::query()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * The workspace's country, used to resolve a national-format number.
     *
     * From `settings.default_country`, not from a request field: a client choosing
     * the country per message would make the same number resolve differently
     * depending on who called.
     */
    private function defaultCountry(): ?string
    {
        $context = app(TenantContext::class);

        if (! $context->has()) {
            return null;
        }

        $settings = (array) ($context->tenant()->settings ?? []);
        $country = $settings['default_country'] ?? null;

        return is_string($country) && $country !== '' ? $country : null;
    }
}
