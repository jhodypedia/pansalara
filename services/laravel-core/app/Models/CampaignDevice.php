<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-device scheduling configuration for a campaign.
 *
 * **This is where the interval lives.** Not on the campaign, not on the tenant, not
 * in a global default. A campaign that sends through two devices at 10s and 30s
 * stores both facts here, and the scheduler reads the row for the lane it is
 * servicing — never a neighbour's.
 *
 * All durations are milliseconds as integers. The UI's unit selector (ms/s/min) is
 * presentation only: storing "1.5 minutes" as a float would drift, and a scheduler
 * whose cadence drifts is a scheduler whose tests are lies.
 */
class CampaignDevice extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const DELAY_MODES = ['FIXED', 'RANGE'];

    protected $table = 'campaign_devices';

    protected $fillable = [
        'campaign_id',
        'device_id',
        'delay_mode',
        'delay_min_ms',
        'delay_max_ms',
        'delay_default_ms',
        'concurrency',
        'daily_quota',
        'quiet_hours',
    ];

    protected function casts(): array
    {
        return [
            'delay_min_ms' => 'integer',
            'delay_max_ms' => 'integer',
            'delay_default_ms' => 'integer',
            'concurrency' => 'integer',
            'daily_quota' => 'integer',
            'recipient_count' => 'integer',
            'quiet_hours' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }

    /**
     * The mean interval this lane will use, for the duration estimate.
     *
     * A `FIXED` lane has exactly one interval by constraint; a `RANGE` lane's
     * expected gap is the midpoint. This is an *estimate* input only — the
     * scheduler samples the real value per attempt and persists it.
     */
    public function meanIntervalMs(): int
    {
        return $this->delay_mode === 'FIXED'
            ? $this->delay_min_ms
            : intdiv($this->delay_min_ms + $this->delay_max_ms, 2);
    }
}
