<?php

namespace App\Support\Tenancy;

use App\Models\TenantMember;
use App\Models\User;
use App\Support\Rbac\PermissionResolver;
use Illuminate\Support\Collection;

/**
 * Resolves a user's tenant context from their memberships.
 *
 * The rule this class enforces: a tenant is derived from the authenticated user's
 * ACTIVE membership, never from request input. There is no method here that takes
 * a tenant id from a caller — that omission is the point.
 *
 * Selection when a user has several memberships: an explicit `X-Tenant-Id` header
 * naming one of *their own* tenants is honoured (a user with two organisations
 * needs a way to choose). The header is validated against the user's membership
 * list, so naming someone else's tenant simply fails. Without the header, the
 * oldest ACTIVE membership is used so behaviour is stable across requests.
 */
final class TenantResolver
{
    public function __construct(
        private readonly PermissionResolver $permissions,
        private readonly TenantSession $session,
    ) {}

    /**
     * All ACTIVE memberships for a user, oldest first.
     *
     * @return Collection<int, TenantMember>
     */
    public function activeMemberships(User $user): Collection
    {
        return TenantMember::query()
            ->where('user_id', $user->getKey())
            ->where('status', 'ACTIVE')
            ->orderBy('created_at')
            ->with('tenant')
            ->get()
            ->filter(fn (TenantMember $m) => $m->tenant !== null && $m->tenant->isActive())
            ->values();
    }

    /**
     * Builds a principal for the chosen tenant.
     *
     * Returns null when the user has no usable membership: a caller without a
     * tenant gets no tenant context at all, rather than a default one.
     *
     * @param  string|null  $requestedTenantId  a *public* tenant id from a header, already untrusted
     */
    public function resolve(User $user, ?string $requestedTenantId = null): ?Principal
    {
        $memberships = $this->activeMemberships($user);

        if ($memberships->isEmpty()) {
            return $this->platformOnlyPrincipal($user);
        }

        $membership = $this->select($memberships, $requestedTenantId);

        if ($membership === null) {
            // The user asked for a tenant they do not belong to. That is not a
            // "fall back to another tenant" situation — it is a refusal.
            return null;
        }

        // The role and permission grants are themselves RLS-protected rows, so they
        // are only readable once the tenant is active. Resolution therefore has to
        // establish the tenant *before* computing permissions, or every principal
        // comes back with an empty permission set and the whole UI is empty while
        // every request returns 403 — a failure that looks like missing data
        // rather than a broken context.
        //
        // The caller's middleware re-activates and clears; doing it here makes the
        // principal correct at the moment it is built, which is what every caller
        // relies on.
        $this->session->activate($membership->tenant, $user);

        return new Principal(
            user: $user,
            tenant: $membership->tenant,
            membership: $membership,
            permissions: $this->permissions->forMembership($membership),
            platformPermissions: $this->permissions->forPlatformUser($user),
            roles: $this->permissions->roleKeysForMembership($membership),
            platformRoles: $this->permissions->roleKeysForPlatformUser($user),
        );
    }

    /**
     * A principal for a user with no tenant and no membership.
     *
     * Every account-level endpoint (`/auth/me`, sessions, login history, password
     * change) belongs to the *user*, not to a workspace: a freshly invited user
     * with no accepted invitation, or a platform operator with no workspace of
     * their own, must still be able to read their profile and sign out. Refusing
     * them would make the account unusable, not more secure.
     *
     * Tenant-scoped routes do not use this — they go through `resolve()`, which
     * returns null when there is no accessible workspace and the caller turns that
     * into a 403.
     */
    public function bare(User $user): Principal
    {
        return new Principal(
            user: $user,
            tenant: null,
            membership: null,
            permissions: [],
            platformPermissions: $this->permissions->forPlatformUser($user),
            roles: [],
            platformRoles: $this->permissions->roleKeysForPlatformUser($user),
        );
    }

    /**
     * A principal with no tenant, for a platform user who belongs to none.
     */
    public function platformOnlyPrincipal(User $user): ?Principal
    {
        $platformPermissions = $this->permissions->forPlatformUser($user);
        $platformRoles = $this->permissions->roleKeysForPlatformUser($user);

        if ($platformRoles === []) {
            return null;
        }

        return new Principal(
            user: $user,
            tenant: null,
            membership: null,
            permissions: [],
            platformPermissions: $platformPermissions,
            roles: [],
            platformRoles: $platformRoles,
        );
    }

    /**
     * @param  Collection<int, TenantMember>  $memberships
     */
    private function select(Collection $memberships, ?string $requestedTenantId): ?TenantMember
    {
        if ($requestedTenantId !== null && $requestedTenantId !== '') {
            return $memberships->first(
                fn (TenantMember $m) => $m->tenant->public_id === $requestedTenantId
                    || $m->tenant_id === $requestedTenantId
            );
        }

        return $memberships->first();
    }
}
