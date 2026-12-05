<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A plan and its limits.
 *
 * `Plan` is a platform catalogue row, not tenant-owned: it is the same offer for
 * everyone. What is tenant-owned is the *subscription*.
 */
class Plan extends Model
{
    use HasFactory, HasUuidV7;

    protected $fillable = [
        'key',
        'name',
        'price_monthly',
        'price_annual',
        'currency',
        'limits',
        'features',
        'is_public',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'limits' => 'array',
            'features' => 'array',
            'is_public' => 'boolean',
            // Money is `numeric(12,2)`; reading it back as a string keeps the
            // exact decimal rather than a float that cannot represent 0.10.
            'price_monthly' => 'decimal:2',
            'price_annual' => 'decimal:2',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
