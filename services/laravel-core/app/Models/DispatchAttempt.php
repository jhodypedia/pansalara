<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One transmission attempt for one message.
 *
 * Written by the Rust gateway, read here for support and reconciliation. The
 * `command_id` unique index is what makes a replayed dispatch safe: the second
 * insert fails, and the gateway returns the first attempt's outcome rather than
 * sending again.
 *
 * `status` values are the gateway's vocabulary, not `messages.status`. An attempt
 * is `DISPATCHED` when the engine accepted it and `COMPLETED` when the outcome is
 * known; the message's own status is derived separately.
 */
class DispatchAttempt extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = ['DISPATCHING', 'DISPATCHED', 'COMPLETED', 'FAILED', 'UNKNOWN', 'CANCELLED'];

    public const FAILURE_CLASSES = [
        'PRE_TRANSMISSION',
        'TRANSMISSION_REJECTED',
        'TRANSMISSION_FAILED',
        'AMBIGUOUS',
        'PERMANENT',
    ];

    protected $table = 'dispatch_attempts';

    protected $fillable = [
        'message_id',
        'device_id',
        'command_id',
        'attempt_number',
        'status',
        'dispatch_at',
        'dispatched_at',
        'completed_at',
        'duration_ms',
        'engine_message_id',
        'failure_class',
        'error_code',
        'error_message',
        'correlation_id',
    ];

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'duration_ms' => 'integer',
            'dispatch_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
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

    /**
     * Whether the outcome of this attempt is still unresolved.
     *
     * The reconciler's whole input. A `DISPATCHED` attempt past its outcome
     * deadline, or a `DISPATCHING` one past its accept deadline, is a candidate for
     * `UNKNOWN`.
     */
    public function isOpen(): bool
    {
        return in_array($this->status, ['DISPATCHING', 'DISPATCHED'], true);
    }
}
