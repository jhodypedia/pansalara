<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One connection-lifecycle transition, as it happened.
 *
 * Append-only. The device's own `status` is the current truth; this table is what
 * makes "why did it disconnect at 03:14" answerable after the fact. A status
 * column that only holds the latest value cannot do that, and reconstructing it
 * from application logs is guesswork once they rotate.
 *
 * `status_code` keeps the raw engine number because that is what the package's
 * own documentation talks about (`401` for loggedOut). Paraphrasing it into a
 * friendlier word would break the correlation an operator needs when reading the
 * package docs alongside this table.
 */
class WhatsAppConnection extends Model
{
    use BelongsToTenant, HasUuidV7;

    protected $table = 'whatsapp_connections';

    public $timestamps = false;

    protected $fillable = [
        'device_id',
        'from_status',
        'to_status',
        'reason',
        'status_code',
        'correlation_id',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }

    /**
     * Whether this transition ended a session that had credentials.
     *
     * Used by the UI to decide whether to show "reconnect" or "re-pair": a
     * logout is not a network blip.
     */
    public function endedCredentials(): bool
    {
        return $this->to_status === 'LOGGED_OUT';
    }
}
