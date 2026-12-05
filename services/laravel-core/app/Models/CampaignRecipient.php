<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person to deliver to, in one run, through one device.
 *
 * `device_id` is fixed at materialization and is not nullable. That is the
 * decision that makes the rest of the scheduling story possible: a recipient
 * belongs to exactly one lane, so it cannot be sent twice through two devices, the
 * estimate can be computed per lane, and a restart re-derives the same assignment
 * rather than reshuffling.
 *
 * `rendered_body` is the personalized snapshot taken at send time. Rewriting
 * history when a contact renames themselves would make the recipient log a lie,
 * and a customer asking "what exactly did you send me" deserves the real answer.
 */
class CampaignRecipient extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = [
        'QUEUED',
        'PROCESSING',
        'RETRY_READY',
        'SENT',
        'DELIVERED',
        'READ',
        'FAILED',
        'SKIPPED',
        'CANCELLED',
        'UNKNOWN',
    ];

    /**
     * The two statuses a lane may claim.
     *
     * `PROCESSING` is deliberately excluded: a recipient already claimed must be
     * released by the claim-token reconciler, not stolen by a second worker.
     */
    public const CLAIMABLE_STATUSES = ['QUEUED', 'RETRY_READY'];

    /**
     * Statuses after which a recipient is settled and never claimed again.
     */
    public const SETTLED_STATUSES = [
        'SENT',
        'DELIVERED',
        'READ',
        'FAILED',
        'SKIPPED',
        'CANCELLED',
        'UNKNOWN',
    ];

    protected $table = 'campaign_recipients';

    protected $fillable = [
        'campaign_run_id',
        'campaign_id',
        'contact_id',
        'device_id',
        'phone_e164',
        'position',
        'status',
        'attempt_count',
        'max_attempts',
        'claim_token',
        'claimed_at',
        'retry_ready_at',
        'last_attempt_at',
        'completed_at',
        'sent_at',
        'delivered_at',
        'read_at',
        'failure_class',
        'failure_reason',
        'provider_message_id',
        'message_id',
        'rendered_body',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'attempt_count' => 'integer',
            'max_attempts' => 'integer',
            'claimed_at' => 'immutable_datetime',
            'retry_ready_at' => 'immutable_datetime',
            'last_attempt_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
            'rendered_body' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CampaignRun::class, 'campaign_run_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(CampaignRecipientAttempt::class, 'campaign_recipient_id');
    }

    public function isSettled(): bool
    {
        return in_array($this->status, self::SETTLED_STATUSES, true);
    }

    /**
     * Whether this recipient has attempts left for a retryable failure.
     */
    public function canRetry(): bool
    {
        return $this->attempt_count < $this->max_attempts
            && in_array($this->status, ['FAILED', 'RETRY_READY'], true);
    }
}
