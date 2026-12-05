<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A device event, as it arrives from the engine.
 *
 * The feed the device-detail page tails, and the record of record when a
 * realtime message was missed. `payload` never contains a QR string: a QR code is
 * a live login credential for the customer's WhatsApp account for as long as it
 * is valid, and persisting it would hand database read access to anyone who can
 * poll this table.
 */
class WhatsAppDeviceEvent extends Model
{
    use BelongsToTenant, HasUuidV7;

    /**
     * Event types the platform stores.
     *
     * Constrained here and not in the database because the engine's vocabulary is
     * still being observed against a real session (ledger O1–O9): a new documented
     * event should not require a migration to record. The list is the set the UI
     * knows how to render; anything else is stored and shown raw rather than
     * dropped, so an undocumented-but-real event is not silently lost.
     */
    public const KNOWN_TYPES = [
        'qr.updated',
        'status.changed',
        'error',
        'logged_out',
        'pairing.code',
        'credentials.updated',
    ];

    protected $table = 'whatsapp_device_events';

    public $timestamps = false;

    protected $fillable = [
        'device_id',
        'event_type',
        'payload',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }
}
