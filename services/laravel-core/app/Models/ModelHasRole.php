<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A role granted to a subject (a membership, or a platform user).
 *
 * `tenant_id` is NULL for a platform grant and set for a tenant grant. The RLS
 * policy allows a row to be read when it is platform-level or belongs to the
 * active tenant, so a tenant session sees its own grants plus the platform
 * catalogue — never another tenant's grants.
 */
class ModelHasRole extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'model_has_roles';

    protected $fillable = [
        'tenant_id',
        'role_id',
        'model_type',
        'model_id',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
