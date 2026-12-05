<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A cache of a `GROUP BY` over `campaign_recipients`.
 *
 * **Rust-owned, recomputed, never incremented.** Every count here can be derived
 * from the recipient table at any moment; this row exists so a progress bar costs
 * one indexed read instead of an aggregate over a million rows.
 *
 * The invariant that makes it trustworthy: if this table disagrees with the base
 * table, the base table wins and the cache is recomputed. That is why nothing in
 * the platform ever does `sent = sent + 1` — an event delivered twice would inflate
 * the number, and events are at-least-once by design.
 */
class CampaignStatistic extends Model
{
    use BelongsToTenant;

    protected $table = 'campaign_statistics';

    protected $primaryKey = 'campaign_run_id';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'campaign_run_id',
        'total',
        'eligible',
        'queued',
        'processing',
        'attempted',
        'sent',
        'delivered',
        'read',
        'failed',
        'skipped',
        'cancelled',
        'unknown',
        'remaining',
        'avg_processing_ms',
        'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'integer',
            'eligible' => 'integer',
            'queued' => 'integer',
            'processing' => 'integer',
            'attempted' => 'integer',
            'sent' => 'integer',
            'delivered' => 'integer',
            'read' => 'integer',
            'failed' => 'integer',
            'skipped' => 'integer',
            'cancelled' => 'integer',
            'unknown' => 'integer',
            'remaining' => 'integer',
            'avg_processing_ms' => 'integer',
            'computed_at' => 'immutable_datetime',
        ];
    }

    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public function run(): BelongsTo
    {
        return $this->belongsTo(CampaignRun::class, 'campaign_run_id');
    }
}
