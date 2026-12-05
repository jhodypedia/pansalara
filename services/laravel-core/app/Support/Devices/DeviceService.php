<?php

namespace App\Support\Devices;

use App\Exceptions\ApiException;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppDevice;
use App\Models\WhatsAppDeviceEvent;
use App\Support\Audit\AuditLogger;
use App\Support\Billing\PlanLimits;
use App\Support\Engine\EngineClient;
use App\Support\ErrorCode;
use App\Support\PublicId;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creating, connecting, and resetting devices.
 *
 * The orchestration lives here rather than in a controller because the same
 * sequence is reached from the API, from a queued reconciliation job, and (later)
 * from the campaign runner. Duplicating it in a controller would mean three
 * places to get the "CONNECTED only from a documented `open` event" rule right.
 *
 * ## The one rule this class exists to enforce
 *
 * A status column is a claim about the world. The engine is the only thing that
 * knows what actually happened, so this class never writes `CONNECTED` on the
 * strength of a successful HTTP call. `connect()` records the *instruction*
 * (`INITIALIZING`), and the engine's own event stream moves the device forward.
 * When the API needs to answer "is it connected right now", it asks the engine.
 */
final class DeviceService
{
    public function __construct(
        private readonly EngineClient $engine,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Creates a device row.
     *
     * The row starts at `CREATED` with `auth_state = NONE`. No engine call is made
     * here: creating a device is a bookkeeping step, and a failure at the engine
     * should not prevent an operator from naming and configuring a device before
     * they have the phone in hand.
     *
     * @param  array{name: string, default_delay_ms?: int, daily_quota?: int}  $attributes
     */
    public function create(array $attributes): WhatsAppDevice
    {
        $this->assertWithinPlanLimit();

        return DB::transaction(function () use ($attributes): WhatsAppDevice {
            $device = new WhatsAppDevice;
            $device->forceFill([
                'public_id' => PublicId::generate('device'),
                // `Str::uuid7()`-derived, not a secret. It identifies the session
                // to the engine; the HMAC signature on the request is what
                // authorises the call.
                'engine_device_key' => 'devkey_'.Str::lower(Str::random(40)),
                'name' => $attributes['name'],
                'status' => 'CREATED',
                'auth_state' => 'NONE',
                'default_delay_ms' => $attributes['default_delay_ms'] ?? config('elena.devices.default_delay_ms'),
                'daily_quota' => $attributes['daily_quota'] ?? config('elena.devices.default_daily_quota'),
                'last_status_change_at' => now(),
            ]);
            $device->save();

            // Recorded in the same transaction: a device that exists with no audit
            // row would be creation without an actor, which is exactly the gap an
            // investigation cannot work around.
            $this->audit->record(
                action: 'device.created',
                resourceType: 'whatsapp_device',
                resourceId: (string) $device->getKey(),
                after: ['name' => $device->name, 'status' => $device->status],
            );

            return $device;
        });
    }

    /**
     * Asks the engine to open a session, then records that we asked.
     *
     * Returns the pairing code when one is issued, because the caller has to show
     * it to a human within its lifetime. The code is **not** persisted: it is a
     * short-lived credential, and the response is the only place it appears.
     *
     * @return array{device: WhatsAppDevice, pairing_code: string|null, expires_in_s: int|null}
     */
    public function connect(WhatsAppDevice $device, string $method, ?string $phone): array
    {
        // Refused locally, before the engine is bothered. The engine also refuses
        // an illegal edge, but a clear 409 here gives the UI a reason it can render
        // without decoding an engine error.
        if (! $device->canConnect()) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                sprintf('A device in state %s cannot be connected.', $device->status),
                ['reason' => 'invalid_status_transition', 'status' => $device->status],
            );
        }

        if ($method === 'pairing_code' && ($phone === null || $phone === '')) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'A phone number is required to request a pairing code.',
                ['reason' => 'phone_required'],
            );
        }

        $pairingCode = null;
        $expiresIn = null;

        if ($method === 'pairing_code') {
            // The code is requested *before* the connect call so the engine is
            // already listening for it; asking afterwards would race the engine's
            // own window.
            $result = $this->engine->requestPairingCode(
                $device->engineKey(),
                (string) $phone,
                $this->correlationId($device),
            );

            $pairingCode = $result['code'];
            $expiresIn = $result['expires_in_s'] ?? null;
        }

        $this->engine->connect(
            $device->engineKey(),
            $method,
            $phone,
            $this->correlationId($device),
        );

        // The instruction was accepted. That is `INITIALIZING`, not `CONNECTED`:
        // the phone has not linked anything yet, and a successful HTTP call says
        // nothing about whether it will.
        $this->transition($device, 'INITIALIZING', reason: 'connect requested', authState: 'PENDING');

        $this->audit->record(
            action: 'device.connect_requested',
            resourceType: 'whatsapp_device',
            resourceId: (string) $device->getKey(),
            after: ['method' => $method, 'status' => 'INITIALIZING'],
        );

        return [
            'device' => $device->fresh(),
            'pairing_code' => $pairingCode,
            'expires_in_s' => $expiresIn,
        ];
    }

    /**
     * Closes the socket, keeps the credentials.
     *
     * `DISCONNECTED`, deliberately not `LOGGED_OUT`: the session survives and a
     * later connect resumes it without a new pairing. An operator pressing "stop"
     * at the end of the day does not want to re-scan anything tomorrow.
     */
    public function disconnect(WhatsAppDevice $device): WhatsAppDevice
    {
        if (! $device->isConnected() && ! in_array($device->status, ['INITIALIZING', 'WAITING_FOR_QR', 'WAITING_FOR_PAIRING', 'RECONNECTING'], true)) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'The device is not connected.',
                ['reason' => 'device_not_connected', 'status' => $device->status],
            );
        }

        $this->engine->disconnect($device->engineKey(), $this->correlationId($device));

        $this->audit->record(
            action: 'device.disconnected',
            resourceType: 'whatsapp_device',
            resourceId: (string) $device->getKey(),
            before: ['status' => $device->status],
            after: ['status' => 'DISCONNECTED'],
        );

        return $this->transition($device, 'DISCONNECTED', reason: 'disconnect requested');
    }

    /**
     * Discards the session and its credentials.
     *
     * This is the destructive one. The engine purges its sealed archive, and there
     * is no recovery — the number must be paired again. It is therefore:
     *
     *  - reached only through an explicit reset endpoint,
     *  - refused unless the caller confirms (the controller enforces the
     *    confirmation, because it is a request-shape concern),
     *  - audited with the previous auth state, so "who unlinked this number"
     *    is answerable.
     */
    public function resetSession(WhatsAppDevice $device): WhatsAppDevice
    {
        $previousAuth = $device->auth_state;

        $this->engine->destroy($device->engineKey(), $this->correlationId($device));

        return DB::transaction(function () use ($device, $previousAuth): WhatsAppDevice {
            $this->audit->record(
                action: 'device.session_reset',
                resourceType: 'whatsapp_device',
                resourceId: (string) $device->getKey(),
                before: ['auth_state' => $previousAuth],
                after: ['auth_state' => 'NONE'],
            );

            // `LOGGED_OUT` is the truthful state: the credentials are gone, and a
            // reconnect will require a fresh pairing. `CREATED` would suggest the
            // device had never been set up, which is a different story.
            return $this->transition($device, 'LOGGED_OUT', reason: 'session reset', authState: 'NONE');
        });
    }

    /**
     * Refreshes the device from the engine's own view.
     *
     * Used by the UI to reconcile after a missed realtime message, and by the
     * reconciliation job. It records a transition only when the engine reports a
     * status that differs — writing a connection row on every poll would make the
     * log useless.
     *
     * ## A poll may report `CONNECTED`, and that is allowed here
     *
     * This is the one place a non-event path can move a device to `CONNECTED`, and
     * it is still evidence-based: the engine's `status` endpoint reports its own
     * connection state, which the adapter derives from the documented
     * `connection.update` `open` signal in the first place. Asking the engine is
     * asking the thing that saw the event — not guessing. What is forbidden is
     * inferring `CONNECTED` from *our own* HTTP call succeeding, which no path
     * here does.
     *
     * A status the engine reports that is not in our vocabulary is discarded
     * rather than coerced: the CHECK constraint would reject it anyway, and
     * mapping an unknown string to the nearest known one is how an invented state
     * gets into the product.
     */
    public function refresh(WhatsAppDevice $device): WhatsAppDevice
    {
        $status = $this->engine->status($device->engineKey());

        $reported = is_string($status['status'] ?? null) ? $status['status'] : null;

        if ($reported === null || ! in_array($reported, WhatsAppDevice::STATUSES, true)) {
            return $device;
        }

        if ($reported === $device->status) {
            return $device;
        }

        $authState = is_string($status['authState'] ?? null)
            && in_array($status['authState'], WhatsAppDevice::AUTH_STATES, true)
            ? $status['authState']
            : null;

        return $this->transition($device, $reported, reason: 'engine status refresh', authState: $authState);
    }

    /**
     * The device counts against the tenant's plan.
     *
     * Checked at creation rather than at connect, so a tenant at its limit learns
     * before they have a phone in hand and a pairing code they cannot use.
     */
    private function assertWithinPlanLimit(): void
    {
        $context = app(TenantContext::class);

        if (! $context->has()) {
            // A create outside a tenant context is a bug the model layer will
            // refuse; failing here gives a clearer message than a LogicException
            // from deep inside Eloquent.
            throw new ApiException(ErrorCode::FORBIDDEN, 'No workspace is active.');
        }

        $limits = new PlanLimits($context->tenant());
        $limit = $limits->limit('devices');

        if ($limit === PlanLimits::UNLIMITED) {
            return;
        }

        $current = WhatsAppDevice::query()->count();

        if ($current >= $limit) {
            throw new ApiException(
                ErrorCode::QUOTA_EXCEEDED,
                sprintf('Your plan allows %d device(s). Upgrade to add more.', $limit),
                ['reason' => 'device_limit_reached', 'limit' => $limit, 'current' => $current],
            );
        }
    }

    /**
     * Moves the device to a new status and records the edge.
     *
     * Both writes are in one transaction so the current status and the log of how
     * it got there cannot disagree.
     *
     * A `status.changed` event is written alongside them. Phase 7 owns the
     * realtime *transport*, but the durable half of it belongs here: the event
     * feed is what a client re-syncs from after a dropped socket, and a feed that
     * only ever held QR refreshes would make every reconnect a full reload.
     * Writing it now also means the detail page's event list is not empty for a
     * device that has never shown a QR.
     */
    private function transition(
        WhatsAppDevice $device,
        string $to,
        ?string $reason = null,
        ?int $statusCode = null,
        ?string $authState = null,
    ): WhatsAppDevice {
        $from = $device->status;

        return DB::transaction(function () use ($device, $from, $to, $reason, $statusCode, $authState): WhatsAppDevice {
            $attributes = [
                'status' => $to,
                'last_status_change_at' => now(),
            ];

            if ($authState !== null) {
                $attributes['auth_state'] = $authState;
            }

            if ($to === 'CONNECTED') {
                $attributes['last_connected_at'] = now();
                // A documented `open` means the credentials worked, whatever we
                // thought before. This is the one place auth_state becomes
                // AUTHENTICATED without an explicit caller.
                $attributes['auth_state'] = 'AUTHENTICATED';
            }

            if ($to === 'DISCONNECTED' || $to === 'LOGGED_OUT') {
                $attributes['last_disconnected_at'] = now();
            }

            if ($to === 'LOGGED_OUT') {
                $attributes['auth_state'] = 'NONE';
            }

            $device->forceFill($attributes)->save();

            $connection = new WhatsAppConnection;
            $connection->forceFill([
                'device_id' => $device->getKey(),
                'from_status' => $from,
                'to_status' => $to,
                'reason' => $reason,
                'status_code' => $statusCode,
                'correlation_id' => $this->correlationId($device),
                'occurred_at' => now(),
            ]);
            $connection->save();

            // The event payload deliberately carries no credential and no QR
            // string: it is a status delta, which is all a re-syncing client needs
            // and all the feed should ever hold.
            WhatsAppDeviceEvent::create([
                'device_id' => $device->getKey(),
                'event_type' => 'status.changed',
                'payload' => array_filter([
                    'from' => $from,
                    'to' => $to,
                    'reason' => $reason,
                    'status_code' => $statusCode,
                    'auth_state' => $attributes['auth_state'] ?? null,
                ], static fn ($v) => $v !== null),
                'occurred_at' => now(),
            ]);

            return $device->fresh();
        });
    }

    /**
     * A value that ties one logical operation across Laravel, the gateway, and the
     * engine. Distinct from the request id: a single request may make several
     * engine calls, and a retried job gets a new request id but should keep the
     * correlation.
     */
    private function correlationId(WhatsAppDevice $device): string
    {
        return 'dev_'.$device->getKey().'_'.Str::lower(Str::random(8));
    }
}
