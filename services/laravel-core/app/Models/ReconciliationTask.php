<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A message whose outcome could not be established.
 *
 * The alternative to retrying an ambiguous send. The platform knows it handed the
 * message to the engine and does not know whether it went out; only a human, or a
 * later observation that closes the ambiguity, can say. Until then the row is
 * `OPEN` and the message stays `UNKNOWN`.
 *
 * `NOT_VERIFIABLE` is a real resolution: sometimes the evidence never arrives, and
 * pretending otherwise would mean either a false "sent" or a duplicate send.
 */
class ReconciliationTask extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = [
        'OPEN',
        'RESOLVED_SENT',
        'RESOLVED_NOT_SENT',
        'NOT_VERIFIABLE',
        'OPERATOR_OVERRIDE',
    ];

    public const REASONS = ['no_outcome', 'worker_died', 'ambiguous_error'];

    protected $table = 'reconciliation_tasks';

    protected $fillable = [
        'message_id',
        'campaign_recipient_id',
        'device_id',
        'engine_message_id',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }

    public function isOpen(): bool
    {
        return $this->status === 'OPEN';
    }
}
