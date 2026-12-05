<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A role: either platform-wide (`tenant_id` null) or tenant-scoped.
 *
 * `key` is the stable machine name the code checks against (`owner`, `admin`,
 * …). `name` is the display label and may be localised; nothing branches on it.
 */
class Role extends Model
{
    use HasFactory, HasUuidV7;

    public const SUPER_ADMIN = 'super_admin';

    public const PLATFORM_SUPPORT = 'platform_support';

    public const OWNER = 'owner';

    public const ADMIN = 'admin';

    public const DEVELOPER = 'developer';

    public const OPERATOR = 'operator';

    public const VIEWER = 'viewer';

    protected $fillable = [
        'tenant_id',
        'key',
        'name',
        'description',
        'is_system',
    ];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    public function permissions(): BelongsToMany
    {
        // The pivot table has no timestamps, and `sync` would try to write them.
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(ModelHasRole::class);
    }

    public function isPlatformRole(): bool
    {
        return $this->tenant_id === null;
    }

    public function isTenantRole(): bool
    {
        return $this->tenant_id !== null;
    }
}
