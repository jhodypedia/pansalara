<?php

namespace App\Http\Controllers\Devices;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Devices\ConnectDeviceRequest;
use App\Http\Requests\Devices\ResetDeviceSessionRequest;
use App\Http\Requests\Devices\StoreDeviceRequest;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppDevice;
use App\Models\WhatsAppDeviceEvent;
use App\Support\ApiResponse;
use App\Support\Audit\AuditLogger;
use App\Support\Devices\DeviceService;
use App\Support\Engine\EngineClient;
use App\Support\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Device management.
 *
 * Every route here is tenant-scoped: the device is resolved through the tenant
 * scope, so a device id from another workspace resolves to 404 rather than to
 * someone else's phone. That is the reason `findOrFail` is used with no extra
 * tenant argument — adding one would suggest the scope might not apply.
 *
 * Nothing in this controller returns credentials. There is no field to return:
 * the session lives in the engine's sealed archive, and the pairing code is
 * returned exactly once, from the connect call, to the caller who asked for it.
 */
final class DeviceController extends Controller
{
    public function __construct(
        private readonly DeviceService $devices,
        private readonly EngineClient $engine,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $devices = WhatsAppDevice::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('search'), function ($q) use ($request): void {
                $search = $request->string('search')->toString();
                $q->where(fn ($inner) => $inner
                    ->where('name', 'ilike', "%{$search}%")
                    ->orWhere('phone_e164', 'ilike', "%{$search}%"));
            })
            ->orderByDesc('created_at')
            ->paginate(min((int) $request->integer('per_page', 25), 100));

        return ApiResponse::success(
            ['devices' => collect($devices->items())->map(fn (WhatsAppDevice $d) => $this->summarise($d))->all()],
            meta: [
                'pagination' => [
                    'page' => $devices->currentPage(),
                    'per_page' => $devices->perPage(),
                    'total' => $devices->total(),
                    'last_page' => $devices->lastPage(),
                ],
            ],
        );
    }

    public function store(StoreDeviceRequest $request): JsonResponse
    {
        $device = $this->devices->create($request->validated());

        return ApiResponse::success(['device' => $this->summarise($device)], 'Device created.', status: 201);
    }

    public function show(string $device): JsonResponse
    {
        $device = $this->resolve($device);

        // The detail view is the one place a caller may ask for a live read. It is
        // opt-in (`?refresh=1`) rather than automatic: an engine round-trip on
        // every page load would make the UI depend on the engine being up just to
        // render a name and a quota.
        if (request()->boolean('refresh')) {
            $device = $this->devices->refresh($device);
        }

        return ApiResponse::success(['device' => $this->detail($device)]);
    }

    public function update(Request $request, string $device): JsonResponse
    {
        $device = $this->resolve($device);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:80'],
            'default_delay_ms' => ['sometimes', 'integer', 'min:250', 'max:86400000'],
            'daily_quota' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ]);

        $before = array_intersect_key($device->only(array_keys($validated)), $validated);

        $device->fill($validated)->save();

        // Only the attributes that actually changed. A rename that changed nothing
        // should not produce an audit row claiming it did.
        $changed = array_keys($device->getChanges());
        unset($changed[array_search('updated_at', $changed, true)]);

        if ($changed !== []) {
            app(AuditLogger::class)->record(
                action: 'device.updated',
                resourceType: 'whatsapp_device',
                resourceId: (string) $device->getKey(),
                before: array_intersect_key($before, array_flip($changed)),
                after: $device->only($changed),
            );
        }

        return ApiResponse::success(['device' => $this->summarise($device->fresh())], 'Device updated.');
    }

    public function destroy(string $device): JsonResponse
    {
        $device = $this->resolve($device);

        // A connected device is not deleted: the engine holds a live socket, and
        // removing the row would orphan it. Disconnect first, which the error
        // message says, so the operator knows the next step rather than seeing a
        // bare conflict.
        if ($device->isConnected()) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'Disconnect the device before deleting it.',
                ['reason' => 'device_connected'],
            );
        }

        app(AuditLogger::class)->record(
            action: 'device.deleted',
            resourceType: 'whatsapp_device',
            resourceId: (string) $device->getKey(),
            before: ['name' => $device->name, 'status' => $device->status],
        );

        $device->delete();

        return ApiResponse::success(null, 'Device deleted.');
    }

    public function connect(ConnectDeviceRequest $request, string $device): JsonResponse
    {
        $device = $this->resolve($device);

        $result = $this->devices->connect(
            $device,
            $request->string('method')->toString(),
            $request->input('phone'),
        );

        $payload = [
            'device' => $this->summarise($result['device']),
        ];

        // Returned once, never stored: it is a short-lived credential and the
        // response is the only copy. The expiry is included because a user who
        // waits too long gets a confusing failure otherwise.
        if ($result['pairing_code'] !== null) {
            $payload['pairing_code'] = $result['pairing_code'];
            $payload['expires_in_s'] = $result['expires_in_s'];
        }

        return ApiResponse::success($payload, 'Connection started. Enter the pairing code on the phone.', status: 202);
    }

    public function disconnect(string $device): JsonResponse
    {
        $device = $this->resolve($device);

        return ApiResponse::success(
            ['device' => $this->summarise($this->devices->disconnect($device))],
            'Device disconnected. The session is kept for reconnecting.',
        );
    }

    public function resetSession(ResetDeviceSessionRequest $request, string $device): JsonResponse
    {
        $device = $this->resolve($device);

        return ApiResponse::success(
            ['device' => $this->summarise($this->devices->resetSession($device))],
            'Session reset. The phone must be paired again.',
        );
    }

    /**
     * The connection log for one device.
     *
     * Paged because a device that flaps its connection overnight can produce
     * thousands of rows, and a UI that loads them all would stall on a phone.
     */
    public function connections(string $device): JsonResponse
    {
        $device = $this->resolve($device);

        $rows = WhatsAppConnection::query()
            ->where('device_id', $device->getKey())
            ->orderByDesc('occurred_at')
            ->paginate(min((int) request()->integer('per_page', 50), 200));

        return ApiResponse::success(
            [
                'connections' => collect($rows->items())->map(fn (WhatsAppConnection $c) => [
                    'id' => $c->getKey(),
                    'from_status' => $c->from_status,
                    'to_status' => $c->to_status,
                    'reason' => $c->reason,
                    'status_code' => $c->status_code,
                    'occurred_at' => $c->occurred_at?->toIso8601String(),
                ])->all(),
            ],
            meta: ['pagination' => [
                'page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'last_page' => $rows->lastPage(),
            ]],
        );
    }

    /**
     * The device event feed.
     *
     * Payloads are returned as stored. A QR payload is never stored, so there is
     * nothing here to withhold — the schema simply has no place for one.
     */
    public function events(string $device): JsonResponse
    {
        $device = $this->resolve($device);

        $rows = WhatsAppDeviceEvent::query()
            ->where('device_id', $device->getKey())
            ->orderByDesc('occurred_at')
            ->paginate(min((int) request()->integer('per_page', 50), 200));

        return ApiResponse::success(
            [
                'events' => collect($rows->items())->map(fn (WhatsAppDeviceEvent $e) => [
                    'id' => $e->getKey(),
                    'event_type' => $e->event_type,
                    'payload' => $e->payload,
                    'occurred_at' => $e->occurred_at?->toIso8601String(),
                ])->all(),
            ],
            meta: ['pagination' => [
                'page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'last_page' => $rows->lastPage(),
            ]],
        );
    }

    /**
     * The observation ledger, passed through from the engine.
     *
     * This is the endpoint that closes O3–O6: it reports which documented but
     * unshaped events have been seen for this device. It is exposed deliberately
     * rather than kept internal, because closing an observation requires a real
     * session and the operator running it is the person who needs the answer.
     */
    public function observations(string $device): JsonResponse
    {
        $device = $this->resolve($device);

        return ApiResponse::success($this->engine->observations($device->engineKey()));
    }

    /**
     * Resolves a device by public id inside the active tenant.
     *
     * Deliberately not route-model binding. Laravel substitutes bindings before
     * route middleware runs, so the tenant scope would not yet have a tenant and
     * the binding would throw `no tenant is active` — a 500 on every device route.
     * Resolving here means the lookup happens after `EstablishTenantContext`, and
     * `firstOrFail` on a scoped query returns 404 for another tenant's device
     * rather than confirming the id exists.
     */
    private function resolve(string $publicId): WhatsAppDevice
    {
        return WhatsAppDevice::query()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function summarise(WhatsAppDevice $device): array
    {
        return [
            'id' => $device->public_id,
            'name' => $device->name,
            'phone_e164' => $device->phone_e164,
            'status' => $device->status,
            'auth_state' => $device->auth_state,
            'has_stored_credentials' => $device->hasStoredCredentials(),
            'can_connect' => $device->canConnect(),
            'default_delay_ms' => $device->default_delay_ms,
            'daily_quota' => $device->daily_quota,
            'last_connected_at' => $device->last_connected_at?->toIso8601String(),
            'last_disconnected_at' => $device->last_disconnected_at?->toIso8601String(),
            'last_status_change_at' => $device->last_status_change_at?->toIso8601String(),
            'created_at' => $device->created_at?->toIso8601String(),
        ];
    }

    /**
     * The detail payload: the summary plus what the detail page needs.
     *
     * `queue_size` and `current_campaign` are null until Phases 5–6 exist to
     * populate them. Returning null with a comment is honest; inventing a zero
     * would make the UI show "0 queued" for a feature that is not built.
     *
     * @return array<string, mixed>
     */
    private function detail(WhatsAppDevice $device): array
    {
        return $this->summarise($device) + [
            'recent_connections' => WhatsAppConnection::query()
                ->where('device_id', $device->getKey())
                ->orderByDesc('occurred_at')
                ->limit(10)
                ->get()
                ->map(fn (WhatsAppConnection $c) => [
                    'from_status' => $c->from_status,
                    'to_status' => $c->to_status,
                    'reason' => $c->reason,
                    'status_code' => $c->status_code,
                    'occurred_at' => $c->occurred_at?->toIso8601String(),
                ])
                ->all(),
            // Not built yet — Phases 5 and 6. Null, not zero.
            'queue_size' => null,
            'current_campaign' => null,
            'daily_usage' => null,
        ];
    }
}
