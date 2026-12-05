<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One execution of a campaign.
 *
 * A campaign can be run more than once — stopped and restarted, or scheduled for
 * another day — and each execution is its own run with its own recipients, its own
 * statistics and its own correlation id. Scheduling state is scoped to a run, never
 * to the campaign, so a second run cannot inherit the first one's cursor.
 *
 * `status` here is the run's, and is distinct from the campaign's. A campaign can
 * be `PAUSED` because one of its runs is, but the two columns are not mirrors: a
 * campaign with a completed run and a scheduled second run is `SCHEDULED`.
 */
class CampaignRun extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = [
        'PREPARING',
        'QUEUED',
        'RUNNING',
        'PAUSING',
        'PAUSED',
        'COMPLETED',
        'CANCELLED',
        'FAILED',
    ];

    /**
     * Statuses in which the run is still doing work or may resume.
     */
    public const LIVE_STATUSES = ['QUEUED', 'RUNNING', 'PAUSING', 'PAUSED'];

    /**
     * Transitions the lifecycle service accepts.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        'PREPARING' => ['QUEUED', 'FAILED', 'CANCELLED'],
        'QUEUED' => ['RUNNING', 'CANCELLED', 'FAILED'],
        'RUNNING' => ['PAUSING', 'PAUSED', 'COMPLETED', 'CANCELLED', 'FAILED'],
        'PAUSING' => ['PAUSED', 'COMPLETED', 'FAILED'],
        'PAUSED' => ['RUNNING', 'CANCELLED', 'COMPLETED'],
        'COMPLETED' => [],
        'CANCELLED' => [],
        'FAILED' => ['CANCELLED'],
    ];

    protected $table = 'campaign_runs';

    protected $fillable = [
        'campaign_id',
        'run_number',
        'status',
        'scheduled_start_at',
        'correlation_id',
        'estimated_end_at',
        'total_recipients',
        'eligible_recipients',
    ];

    protected function casts(): array
    {
        return [
            'run_number' => 'integer',
            'scheduled_start_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'paused_at' => 'immutable_datetime',
            'resumed_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'estimated_end_at' => 'immutable_datetime',
            'total_recipients' => 'integer',
            'eligible_recipients' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    public function lanes(): HasMany
    {
        return $this->hasMany(DeviceQueueState::class);
    }

    public function statistics(): HasOne
    {
        return $this->hasOne(CampaignStatistic::class, 'campaign_run_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CampaignEvent::class);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE_STATUSES, true);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }
}
