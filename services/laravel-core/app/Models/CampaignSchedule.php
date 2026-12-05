<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * When a campaign is allowed to run.
 *
 * Separate from the campaign because it is consulted by the scheduler and edited
 * by a different screen, and because `IMMEDIATE` and `SCHEDULED` need different
 * columns to be meaningful. A `SCHEDULED` schedule with no `start_at` is refused by
 * a CHECK constraint rather than silently never firing.
 */
class CampaignSchedule extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const MODES = ['IMMEDIATE', 'SCHEDULED'];

    protected $table = 'campaign_schedules';

    protected $fillable = [
        'campaign_id',
        'mode',
        'start_at',
        'timezone',
        'quiet_hours',
        'allowed_windows',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'immutable_datetime',
            'quiet_hours' => 'array',
            'allowed_windows' => 'array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * The instant this campaign may first dispatch, or null for "as soon as it is
     * started".
     */
    public function readyAt(): ?\DateTimeInterface
    {
        return $this->mode === 'SCHEDULED' ? $this->start_at : null;
    }
}
