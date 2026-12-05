<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use App\Support\PublicId;
use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A campaign — the definition, not the execution.
 *
 * A campaign says *what* to send and *to whom*; a `CampaignRun` says when, and
 * `DeviceQueueState` says how fast. Keeping the definition separate is what lets a
 * campaign be edited after it finished without rewriting the history of the run
 * that already happened.
 *
 * ## The status ladder is one-way
 *
 * `DRAFT → SCHEDULED → PREPARING → QUEUED → RUNNING → PAUSING → PAUSED →
 * COMPLETED | CANCELLED | FAILED`. Transitions go through `CampaignLifecycle`,
 * which refuses an illegal move rather than letting a controller set the column.
 * A campaign that could go from `COMPLETED` back to `RUNNING` would be one whose
 * statistics nobody can trust.
 */
class Campaign extends Model
{
    /** @use HasFactory<CampaignFactory> */
    use BelongsToTenant, HasFactory, HasUuidV7, SoftDeletes;

    public const STATUSES = [
        'DRAFT',
        'SCHEDULED',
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
     * Statuses from which the campaign can still be edited.
     *
     * Once a run exists, the template it is sending was snapshotted — so editing
     * the campaign no longer changes what goes out, which makes "editable" a
     * property of whether a run is live rather than a nicety.
     */
    public const EDITABLE_STATUSES = ['DRAFT', 'SCHEDULED', 'PAUSED'];

    /**
     * Transitions the lifecycle service will accept.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        'DRAFT' => ['SCHEDULED', 'PREPARING', 'CANCELLED'],
        'SCHEDULED' => ['PREPARING', 'DRAFT', 'CANCELLED'],
        'PREPARING' => ['QUEUED', 'FAILED', 'CANCELLED'],
        'QUEUED' => ['RUNNING', 'CANCELLED', 'FAILED'],
        'RUNNING' => ['PAUSING', 'PAUSED', 'COMPLETED', 'CANCELLED', 'FAILED'],
        'PAUSING' => ['PAUSED', 'COMPLETED', 'FAILED'],
        'PAUSED' => ['RUNNING', 'CANCELLED', 'COMPLETED'],
        'COMPLETED' => [],
        'CANCELLED' => [],
        'FAILED' => ['CANCELLED'],
    ];

    protected $table = 'campaigns';

    protected $fillable = [
        'name',
        'description',
        'tags',
        'category',
        'message_type',
        'message_body',
        'audience_def',
        'exclusion_def',
        'max_attempts',
        'expires_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'message_body' => 'array',
            'audience_def' => 'array',
            'exclusion_def' => 'array',
            'max_attempts' => 'integer',
            'expires_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * `public_id` is generated here for the same reason it is on `Message`: there
     * is more than one writer, and the one that forgets would hit a NOT NULL
     * constraint at runtime instead of at review time.
     */
    protected static function booted(): void
    {
        static::creating(function (Campaign $campaign): void {
            if ($campaign->public_id === null) {
                $campaign->public_id = PublicId::generate('campaign');
            }
        });
    }

    public function devices(): HasMany
    {
        return $this->hasMany(CampaignDevice::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(CampaignRun::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(CampaignSchedule::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(CampaignEvent::class);
    }

    /**
     * The newest run — what the dashboard shows by default.
     *
     * Written as a correlated subquery rather than `latestOfMany('run_number')`
     * because that helper selects the winning row with `MAX(id)`, and this table's
     * primary key is a UUID: PostgreSQL has no `max(uuid)` aggregate, so the helper
     * fails at runtime. The subquery is also correct under eager loading, which a
     * plain `orderByDesc(...)->first()` relation would not be.
     */
    public function latestRun(): HasOne
    {
        return $this->hasOne(CampaignRun::class)->whereRaw(
            'campaign_runs.run_number = ('
            .'select max(inner_runs.run_number) from campaign_runs inner_runs'
            .' where inner_runs.campaign_id = campaign_runs.campaign_id)',
        );
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true) && ! $this->isArchived();
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /**
     * Whether the campaign has reached a state it can never leave.
     */
    public function isTerminal(): bool
    {
        return in_array($this->status, ['COMPLETED', 'CANCELLED'], true);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }
}
