<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A customer organisation — the isolation boundary.
 *
 * `Tenant` itself is *not* tenant-scoped (it is the tenant), so it does not use
 * `BelongsToTenant`. It is the one model every other scoped model points at.
 */
class Tenant extends Model
{
    use HasFactory, HasUuidV7, SoftDeletes;

    protected $fillable = [
        'public_id',
        'name',
        'slug',
        'timezone',
        'locale',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'suspended_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function members(): HasMany
    {
        return $this->hasMany(TenantMember::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * The subscription that currently governs limits, if any.
     *
     * Returns null rather than a fabricated default: a tenant with no
     * subscription has no plan, and callers must decide what that means instead
     * of silently receiving "unlimited".
     */
    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->whereIn('status', ['TRIALING', 'ACTIVE', 'PAST_DUE'])
            ->latest('current_period_end')
            ->first();
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE' && $this->suspended_at === null;
    }
}
