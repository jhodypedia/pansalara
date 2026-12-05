<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The persisted scheduling truth for one lane.
 *
 * **Rust-owned.** This row *is* the lane: its cursor, its anchor for the next
 * delay, its quota counter, its lease. If this table is correct, a scheduler
 * restart loses nothing; if it is wrong, no amount of care in the dispatch loop
 * helps.
 *
 * ## `next_eligible_at` is an absolute instant, never a countdown
 *
 * Storing "wait 15 seconds" would lose the time the process was down. Storing the
 * instant the lane becomes eligible means a restart, a pause or a quiet-hours hold
 * all resolve to `max(next_eligible_at, now)` — one send, then the normal cadence.
 * It is what forbids burst catch-up.
 *
 * ## The lease is how a dead worker is detected
 *
 * `lease_owner` plus `lease_expires_at` is a claim with an expiry, not a lock. A
 * worker that dies holding a lease simply stops renewing it, and the reconciler
 * returns the lane to the pool when it expires. No heartbeat table, no zombie
 * detection heuristic.
 */
class DeviceQueueState extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = [
        'QUEUED',
        'RUNNING',
        'PAUSED',
        'PAUSED_DEVICE',
        'PAUSED_ENGINE',
        'COMPLETED',
        'CANCELLED',
    ];

    /**
     * Statuses that hold the device.
     *
     * These are exactly the values in the `lane_one_active_per_device_uq` partial
     * index, and they must stay in step with it: a status added here without the
     * index being widened would let two lanes share a device.
     */
    public const HOLDING_STATUSES = ['RUNNING', 'PAUSED', 'PAUSED_DEVICE', 'PAUSED_ENGINE'];

    protected $table = 'device_queue_state';

    protected $fillable = [
        'campaign_run_id',
        'device_id',
        'status',
        'cursor_recipient_id',
        'last_completed_at',
        'next_eligible_at',
        'inflight_count',
        'attempts_today',
        'quota_day',
        'last_dispatch_at',
        'current_recipient_id',
        'lease_owner',
        'lease_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'last_completed_at' => 'immutable_datetime',
            'next_eligible_at' => 'immutable_datetime',
            'inflight_count' => 'integer',
            'attempts_today' => 'integer',
            'quota_day' => 'date',
            'last_dispatch_at' => 'immutable_datetime',
            'lease_expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CampaignRun::class, 'campaign_run_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }

    public function holdsDevice(): bool
    {
        return in_array($this->status, self::HOLDING_STATUSES, true);
    }

    /**
     * Whether the lease is currently held by a worker that has not expired.
     *
     * A lease in the past belongs to nobody: that is the whole mechanism.
     */
    public function isLeased(): bool
    {
        return $this->lease_owner !== null
            && $this->lease_expires_at !== null
            && $this->lease_expires_at->isFuture();
    }
}
