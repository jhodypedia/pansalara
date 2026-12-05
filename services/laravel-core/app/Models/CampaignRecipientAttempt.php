<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One transmission attempt for one campaign recipient.
 *
 * **Rust-owned operational table.** The scheduler writes it, Laravel reads it for
 * the recipient log and for reconciliation. The migration lives here because the
 * schema has one migration path.
 *
 * `interval_applied_ms` is the delay that preceded this attempt, persisted rather
 * than recomputed. For a `RANGE` lane the delay is drawn from a PRNG seeded by the
 * run and the attempt number, so a recovery would draw the same value — but the
 * persisted one is the authority. A scheduler that re-sampled on restart would
 * change the cadence it already promised.
 */
class CampaignRecipientAttempt extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = [
        'DISPATCHING',
        'DISPATCHED',
        'COMPLETED',
        'FAILED',
        'UNKNOWN',
        'CANCELLED',
    ];

    protected $table = 'campaign_recipient_attempts';

    protected $fillable = [
        'campaign_run_id',
        'campaign_recipient_id',
        'device_id',
        'attempt_number',
        'status',
        'interval_applied_ms',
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
            'interval_applied_ms' => 'integer',
            'duration_ms' => 'integer',
            'dispatch_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(CampaignRecipient::class, 'campaign_recipient_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CampaignRun::class, 'campaign_run_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }
}
