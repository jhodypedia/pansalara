<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;

/**
 * The authenticated actor for one request, resolved to a tenant.
 *
 * A request has exactly one principal: a user acting inside one tenant through
 * one membership, or a platform user acting without a tenant. Storing all three
 * together (user, tenant, membership) is what lets the authorization layer answer
 * "may *this person* do *this* in *this* tenant" with a single object instead of
 * three lookups that could disagree.
 */
final class Principal
{
    /**
     * @param  list<string>  $permissions  effective tenant permissions
     * @param  list<string>  $platformPermissions  effective platform permissions
     * @param  list<string>  $roles  tenant role keys, for display
     * @param  list<string>  $platformRoles  platform role keys
     */
    public function __construct(
        public readonly User $user,
        public readonly ?Tenant $tenant,
        public readonly ?TenantMember $membership,
        public readonly array $permissions,
        public readonly array $platformPermissions = [],
        public readonly array $roles = [],
        public readonly array $platformRoles = [],
    ) {}

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function canPlatform(string $permission): bool
    {
        return in_array($permission, $this->platformPermissions, true);
    }

    public function hasRole(string $roleKey): bool
    {
        return in_array($roleKey, $this->roles, true);
    }

    public function hasPlatformRole(string $roleKey): bool
    {
        return in_array($roleKey, $this->platformRoles, true);
    }

    public function isPlatformStaff(): bool
    {
        return $this->platformRoles !== [];
    }

    public function tenantId(): ?string
    {
        return $this->tenant?->getKey();
    }
}
