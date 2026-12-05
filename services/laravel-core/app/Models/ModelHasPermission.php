<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A direct permission grant that overrides the role default.
 *
 * Used sparingly — a per-member exception, not the normal path. A grant is
 * additive: there is no "deny" record, because a negative that outranks a role
 * is the thing that makes an RBAC system impossible to reason about. Revoking an
 * exception means deleting the row.
 */
class ModelHasPermission extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $table = 'model_has_permissions';

    protected $fillable = [
        'tenant_id',
        'permission_id',
        'model_type',
        'model_id',
        'granted_by',
    ];

    public function permission(): BelongsTo
    {
        return $this->belongsTo(Permission::class);
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }
}
