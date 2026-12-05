<?php

namespace App\Support\Rbac;

use App\Models\ModelHasPermission;
use App\Models\ModelHasRole;
use App\Models\Role;
use App\Models\TenantMember;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Resolves what a principal may do.
 *
 * The resolution is *always* tenant-scoped: a user's permissions are computed for
 * one membership in one tenant. Platform permissions are computed separately and
 * never mixed in, so a `super_admin` acting inside a tenant does not silently gain
 * tenant data access beyond what an explicit platform capability grants — and any
 * such read is audit-logged by the caller.
 *
 * Grants are additive: role permissions plus direct grants. There is no deny rule,
 * because an exception that can subtract from a role makes the effective set
 * impossible to reason about from the assignment list alone.
 */
final class PermissionResolver
{
    /**
     * Effective permission keys for a membership.
     *
     * Reads role_permissions for the membership's assigned roles (tenant-scoped
     * plus any platform-scope role rows, which carry no tenant content) and union
     * them with direct grants.
     *
     * @return list<string>
     */
    public function forMembership(TenantMember $member): array
    {
        $roleIds = ModelHasRole::query()
            ->where('model_type', TenantMember::class)
            ->where('model_id', $member->getKey())
            ->pluck('role_id')
            ->all();

        $fromRoles = $this->permissionKeysForRoles($roleIds);

        $direct = ModelHasPermission::query()
            ->where('model_type', TenantMember::class)
            ->where('model_id', $member->getKey())
            ->with('permission')
            ->get()
            ->pluck('permission.key')
            ->all();

        return array_values(array_unique(array_merge($fromRoles, $direct)));
    }

    /**
     * Effective *platform* permissions for a user.
     *
     * A platform role is attached to the user, not to a membership, because it is
     * not a property of any one tenant.
     *
     * @return list<string>
     */
    public function forPlatformUser(User $user): array
    {
        $roleIds = ModelHasRole::query()
            ->where('model_type', User::class)
            ->where('model_id', $user->getKey())
            ->whereNull('tenant_id')
            ->pluck('role_id')
            ->all();

        return $this->permissionKeysForRoles($roleIds);
    }

    /**
     * Role keys held by a membership, for display and for the "role" field in
     * responses. Distinct from permissions: the UI shows the role, the backend
     * enforces the permissions.
     *
     * @return list<string>
     */
    public function roleKeysForMembership(TenantMember $member): array
    {
        return ModelHasRole::query()
            ->where('model_type', TenantMember::class)
            ->where('model_id', $member->getKey())
            ->with('role')
            ->get()
            ->pluck('role.key')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public function roleKeysForPlatformUser(User $user): array
    {
        return ModelHasRole::query()
            ->where('model_type', User::class)
            ->where('model_id', $user->getKey())
            ->whereNull('tenant_id')
            ->with('role')
            ->get()
            ->pluck('role.key')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $roleIds
     * @return list<string>
     */
    private function permissionKeysForRoles(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        /** @var Collection<int, Role> $roles */
        $roles = Role::query()->whereIn('id', $roleIds)->with('permissions')->get();

        return $roles
            ->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
            ->unique()
            ->values()
            ->all();
    }
}
