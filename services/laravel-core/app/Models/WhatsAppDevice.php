<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Database\Factories\WhatsAppDeviceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A WhatsApp number attached to a workspace.
 *
 * The device is the business object; the credentials it runs on live in the
 * engine's sealed session archive, not in a column here. That separation is
 * deliberate and is the reason a device can be listed, renamed and quota-adjusted
 * without ever touching key material.
 *
 * `status` is derived from documented engine signals only — `CONNECTED` may be
 * entered from the documented `connection.update` value `open` and from nothing
 * else. There is no optimistic "assume it connected because the request succeeded".
 */
class WhatsAppDevice extends Model
{
    /** @use HasFactory<WhatsAppDeviceFactory> */
    use BelongsToTenant, HasFactory, HasUuidV7, SoftDeletes;

    /**
     * Statuses, mirrored from `packages/shared-types` and the database CHECK.
     *
     * Duplicated here rather than imported because PHP and TypeScript have no
     * shared module; the database constraint is what keeps the three copies
     * honest, and `DeviceStatusTest` asserts this list matches the CHECK by
     * attempting an insert outside it.
     */
    public const STATUSES = [
        'CREATED',
        'INITIALIZING',
        'WAITING_FOR_QR',
        'WAITING_FOR_PAIRING',
        'CONNECTED',
        'DISCONNECTED',
        'RECONNECTING',
        'AUTHENTICATION_FAILED',
        'LOGGED_OUT',
        'ERROR',
    ];

    public const AUTH_STATES = ['NONE', 'PENDING', 'AUTHENTICATED', 'EXPIRED', 'REVOKED'];

    /**
     * Statuses from which a device may be asked to connect.
     *
     * `CONNECTED` is excluded: asking a connected device to connect again would
     * either be a no-op or, worse, drop a working session. The UI offers
     * "reconnect" only where this list allows it.
     *
     * Mirrors `DEVICE_STATUS_TRANSITIONS` in `packages/shared-types`; the engine
     * enforces the same edges, so a request that slips past the UI still fails.
     */
    public const CONNECTABLE = [
        'CREATED',
        'DISCONNECTED',
        'AUTHENTICATION_FAILED',
        'LOGGED_OUT',
        'ERROR',
    ];

    protected $table = 'whatsapp_devices';

    protected $fillable = [
        'name',
        'default_delay_ms',
        'daily_quota',
    ];

    protected function casts(): array
    {
        return [
            'default_delay_ms' => 'integer',
            'daily_quota' => 'integer',
            'metadata' => 'array',
            'last_connected_at' => 'immutable_datetime',
            'last_disconnected_at' => 'immutable_datetime',
            'last_status_change_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    public function connections(): HasMany
    {
        return $this->hasMany(WhatsAppConnection::class, 'device_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(WhatsAppDeviceEvent::class, 'device_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(WhatsAppSession::class, 'device_id');
    }

    public function isConnected(): bool
    {
        return $this->status === 'CONNECTED';
    }

    /**
     * Whether the device holds credentials, as far as the platform knows.
     *
     * A device can be `DISCONNECTED` with a perfectly valid session — it will
     * reconnect. This distinguishes "needs a new pairing" from "needs the network
     * back", which are different things for a user to be told and different
     * buttons in the UI.
     */
    public function hasStoredCredentials(): bool
    {
        return $this->auth_state === 'AUTHENTICATED';
    }

    public function canConnect(): bool
    {
        return in_array($this->status, self::CONNECTABLE, true);
    }

    /**
     * The engine-side handle. Not a credential: it identifies the session the
     * engine should operate on, and grants nothing without valid HMAC auth on the
     * same request.
     */
    public function engineKey(): string
    {
        return (string) $this->engine_device_key;
    }

    /**
     * Routes bind on `public_id`, never the internal uuid.
     *
     * The uuid is an implementation detail: it appears in audit rows and joins, and
     * exposing it in a URL would invite clients to use it as an identifier and
     * couple them to our storage. The public id is also what makes a cross-tenant
     * id harmless — it still resolves through the tenant scope, so it 404s.
     */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
