<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A single permission, identified by a stable dotted key (`device.create`).
 *
 * Permissions are global: the catalogue is the same for every tenant, and what
 * differs is which role grants which permission. That keeps a tenant's custom
 * role from inventing a permission the code does not check.
 */
class Permission extends Model
{
    use HasFactory, HasUuidV7;

    public $timestamps = false;

    protected $fillable = [
        'key',
        'group_name',
        'description',
    ];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_permissions');
    }
}
