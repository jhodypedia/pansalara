<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A subscription binds a tenant to a plan for a period.
 *
 * Tenant-scoped: a session in tenant A cannot read tenant B's subscription, by
 * global scope and by RLS. `plan` is a platform catalogue row and is readable
 * from any tenant.
 */
class Subscription extends Model
{
    use BelongsToTenant, HasFactory, HasUuidV7;

    protected $fillable = [
        'plan_id',
        'status',
        'interval',
        'current_period_start',
        'current_period_end',
        'cancel_at_period_end',
        'provider',
        'provider_ref',
    ];

    protected function casts(): array
    {
        return [
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'cancel_at_period_end' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function isLive(): bool
    {
        return in_array($this->status, ['TRIALING', 'ACTIVE', 'PAST_DUE'], true);
    }
}
