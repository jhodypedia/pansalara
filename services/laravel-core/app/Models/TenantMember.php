<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The link between a user and a tenant, and the holder of the user's role there.
 *
 * This is deliberately *not* `BelongsToTenant`: the resolver reads memberships to
 * discover which tenant a request belongs to, so the model must be readable
 * before a tenant context exists. The RLS policy on the table allows a user to
 * see their own rows, which makes the bootstrap safe.
 *
 * A user's role in a tenant is a property of the membership, not of the user.
 * The same person can be `owner` of one tenant and `viewer` of another.
 */
class TenantMember extends Model
{
    use HasFactory, HasUuidV7;

    /**
     * Memberships are append-mostly: a row records when someone joined, and a
     * status change is the only mutation. The table carries `created_at` but no
     * `updated_at` (DATABASE.md §3), so Eloquent must not try to write one.
     */
    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'user_id',
        'status',
        'invited_by',
        'invited_at',
        'joined_at',
    ];

    protected function casts(): array
    {
        return [
            'invited_at' => 'datetime',
            'joined_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE';
    }

    /**
     * Roles held by this membership.
     *
     * `model_has_roles` keys on `model_type` + `model_id`. A membership is the
     * grant subject (not the user), so removing someone from a tenant removes
     * their tenant roles with it, while their platform roles are untouched.
     */
    public function roleAssignments()
    {
        return ModelHasRole::query()
            ->where('model_type', self::class)
            ->where('model_id', $this->getKey())
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $this->tenant_id));
    }
}
