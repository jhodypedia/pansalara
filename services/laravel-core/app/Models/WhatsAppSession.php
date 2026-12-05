<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-key sealed credential material.
 *
 * **This table is empty by design in the current engine.** The documented Baileys
 * auth store is a single SQLite file, and `services/whatsapp-engine` seals that
 * whole file as one AES-256-GCM container (`session/vault.ts`). Splitting it into
 * individual keys would mean re-implementing the package's storage contract from
 * its internals, which the project forbids: the package's published documentation
 * describes a file-backed store, not a per-key backend.
 *
 * The table exists because DATABASE.md specifies it and a future per-key backend
 * is a legitimate direction — but no code writes to it today, and the device
 * session's real state is reported from the engine's sealed archive instead. A row
 * here that implied otherwise would be a lie in the schema.
 *
 * `value_cipher` is `bytea`, never `text`: ciphertext stored as text invites an
 * encoding pass that can corrupt it, and a base64 round-trip is a place to
 * accidentally log the value.
 */
class WhatsAppSession extends Model
{
    use BelongsToTenant, HasUuidV7;

    protected $table = 'whatsapp_sessions';

    protected $hidden = ['value_cipher'];

    protected $fillable = [
        'key_type',
        'key_id',
        'value_cipher',
        'key_version',
    ];

    protected function casts(): array
    {
        return [
            'key_version' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }
}
