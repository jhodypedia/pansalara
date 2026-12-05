<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only record of something that happened to a campaign.
 *
 * This is the audit trail and the realtime feed's durable half in one table. It is
 * never updated and never deleted; a campaign's history is what it is.
 *
 * `actor_type` distinguishes a person from the platform, because "who paused this"
 * has a different answer — and a different consequence — depending on whether it
 * was an operator or the engine circuit breaker.
 */
class CampaignEvent extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const EVENT_TYPES = [
        'created',
        'updated',
        'scheduled',
        'started',
        'paused',
        'resumed',
        'cancelled',
        'completed',
        'failed',
        'archived',
        'recipient.sent',
        'recipient.failed',
        'progress',
    ];

    public const ACTOR_TYPES = ['user', 'system', 'api'];

    protected $table = 'campaign_events';

    protected $fillable = [
        'campaign_id',
        'campaign_run_id',
        'event_type',
        'actor_type',
        'actor_id',
        'payload',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
            // `seq` is a Postgres `bigserial`. PDO hands bigints back as strings on
            // some builds, and the realtime contract says it is a number.
            'seq' => 'integer',
        ];
    }

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CampaignRun::class, 'campaign_run_id');
    }
}
