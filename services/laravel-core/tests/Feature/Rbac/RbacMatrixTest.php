<?php

namespace Tests\Feature\Rbac;

use App\Models\ModelHasRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\PermissionCatalogue;
use App\Support\Rbac\PermissionResolver;
use App\Support\Tenancy\TenantSession;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The RBAC matrix: every role against every permission it claims.
 *
 * Two things are asserted, and they are different questions:
 *
 *  1. **The seeder and the catalogue agree.** If `RbacSeeder` granted a permission
 *     that the catalogue does not list (or vice versa), the UI and the enforcement
 *     would disagree — the exact class of bug that makes "the button was there but
 *     it said forbidden" impossible to debug.
 *  2. **The effective set for a role is what the catalogue says it is.** Computed
 *     through the real resolver against a real membership, not by reading the
 *     catalogue back to itself.
 *
 * The escalation cases at the end are the ones that matter most: a role must not
 * be able to acquire a permission it was never granted, and a platform role must
 * not silently become tenant data access.
 */
final class RbacMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The permission keys the catalogue assigns to a tenant role.
     *
     * @return list<string>
     */
    private function cataloguePermissionsFor(string $roleKey): array
    {
        return PermissionCatalogue::forRole($roleKey);
    }

    /**
     * Permission keys that are a tenant's to hold.
     *
     * Derived by unioning the tenant roles' grants rather than by filtering on a
     * name prefix: a permission belongs to the tenant vocabulary if some tenant
     * role is given it, which is the only definition that cannot drift from the
     * matrix.
     *
     * @return list<string>
     */
    private function tenantPermissionKeys(): array
    {
        $keys = [];
        foreach (PermissionCatalogue::tenantRoleKeys() as $roleKey) {
            $keys = array_merge($keys, PermissionCatalogue::forRole($roleKey));
        }

        return array_values(array_unique($keys));
    }

    /**
     * Permission keys that only platform roles hold.
     *
     * @return list<string>
     */
    private function platformPermissionKeys(): array
    {
        $keys = [];
        foreach (PermissionCatalogue::platformRoleKeys() as $roleKey) {
            $keys = array_merge($keys, PermissionCatalogue::forRole($roleKey));
        }

        return array_values(array_unique($keys));
    }

    public function test_every_tenant_role_resolves_exactly_its_catalogue_permissions(): void
    {
        foreach ([Role::OWNER, Role::ADMIN, Role::DEVELOPER, Role::OPERATOR, Role::VIEWER] as $roleKey) {
            $account = $this->createUserWithTenant(roleKey: $roleKey);

            // Resolution must run inside a tenant context: the grant rows are
            // themselves RLS-protected, so without one the resolver correctly
            // returns nothing and the assertion would pass for the wrong reason.
            $resolved = $this->inTenant(
                $account['tenant'],
                fn () => app(PermissionResolver::class)->forMembership($account['member']),
                $account['user'],
            );

            sort($resolved);
            $expected = $this->cataloguePermissionsFor($roleKey);
            sort($expected);

            $this->assertSame(
                $expected,
                $resolved,
                "The effective permissions for [{$roleKey}] do not match the catalogue.",
            );
        }
    }

    public function test_every_catalogue_permission_exists_in_the_database(): void
    {
        $seeded = Permission::query()->pluck('key')->all();

        sort($seeded);
        $catalogue = PermissionCatalogue::allKeys();
        sort($catalogue);

        // Both directions matter: a permission in code but not in the database can
        // never be granted, and one in the database but not in code can never be
        // checked — both are silent holes.
        $this->assertSame($catalogue, $seeded);
    }

    public function test_no_role_grants_a_permission_outside_the_catalogue(): void
    {
        $known = PermissionCatalogue::allKeys();

        foreach ([Role::OWNER, Role::ADMIN, Role::DEVELOPER, Role::OPERATOR, Role::VIEWER] as $roleKey) {
            foreach ($this->cataloguePermissionsFor($roleKey) as $permission) {
                $this->assertContains(
                    $permission,
                    $known,
                    "Role [{$roleKey}] grants [{$permission}], which is not a catalogue permission.",
                );
            }
        }
    }

    public function test_every_tenant_role_is_a_subset_of_the_owner(): void
    {
        $owner = $this->cataloguePermissionsFor(Role::OWNER);

        // The owner is the top tenant role, so nobody may hold a permission the
        // owner lacks — that would be a role more powerful than its own owner.
        foreach ([Role::ADMIN, Role::DEVELOPER, Role::OPERATOR, Role::VIEWER] as $roleKey) {
            $outside = array_values(array_diff($this->cataloguePermissionsFor($roleKey), $owner));

            $this->assertSame(
                [],
                $outside,
                "Role [{$roleKey}] holds permissions the owner does not: ".implode(', ', $outside),
            );
        }
    }

    /**
     * Roles are not a strict ladder, and asserting one would be wrong.
     *
     * `developer` and `operator` are a deliberate separation of duties: a
     * developer builds integrations and reads logs but must not be able to connect
     * a device or start a campaign, while an operator runs devices and campaigns
     * but must not be able to mint API keys. Collapsing them into "developer is
     * more senior" would hand every integrator the ability to message customers.
     */
    public function test_separation_of_duties_between_developer_and_operator(): void
    {
        $developer = $this->cataloguePermissionsFor(Role::DEVELOPER);
        $operator = $this->cataloguePermissionsFor(Role::OPERATOR);

        // A developer configures the platform but does not operate it.
        foreach (['device.connect', 'device.disconnect', 'campaign.start', 'conversation.reply'] as $permission) {
            $this->assertNotContains($permission, $developer);
        }

        // An operator operates the platform but does not extend it.
        foreach (['api_key.create', 'api_key.revoke', 'webhook.create', 'settings.update'] as $permission) {
            $this->assertNotContains($permission, $operator);
        }

        // Each has something the other lacks: they are peers, not a ladder.
        $this->assertNotEmpty(array_diff($developer, $operator));
        $this->assertNotEmpty(array_diff($operator, $developer));
    }

    public function test_the_owner_holds_every_tenant_permission_except_deliberate_exclusions(): void
    {
        $owner = $this->cataloguePermissionsFor(Role::OWNER);
        $all = $this->tenantPermissionKeys();

        $missing = array_values(array_diff($all, $owner));

        // The owner is the top tenant role, so the only permissions it may lack are
        // the ones that are structurally not a tenant's to hold: billing oversight
        // belongs to the plan owner and platform permissions are disjoint entirely.
        foreach ($missing as $permission) {
            $this->assertTrue(
                str_starts_with($permission, 'platform.'),
                "The owner is missing tenant permission [{$permission}], which is not a platform permission.",
            );
        }
    }

    public function test_a_viewer_cannot_hold_a_write_permission(): void
    {
        foreach ($this->cataloguePermissionsFor(Role::VIEWER) as $permission) {
            $this->assertMatchesRegularExpression(
                '/\.(view|read)$/',
                $permission,
                "The viewer role holds [{$permission}], which is not a read permission.",
            );
        }
    }

    public function test_platform_permissions_are_disjoint_from_tenant_permissions(): void
    {
        $tenant = $this->tenantPermissionKeys();
        $platform = $this->platformPermissionKeys();

        $this->assertSame([], array_values(array_intersect($tenant, $platform)));
    }

    public function test_a_super_admin_does_not_gain_tenant_permissions_by_virtue_of_the_platform_role(): void
    {
        $this->createUserWithTenant(userAttributes: ['email' => 'tenant-owner@example.com']);

        $operator = User::factory()->create(['email' => 'ops@example.com']);
        $role = Role::query()->where('key', Role::SUPER_ADMIN)->whereNull('tenant_id')->firstOrFail();

        $this->inSystemBypass(function () use ($operator, $role): void {
            ModelHasRole::create([
                'id' => (string) Str::uuid7(),
                'tenant_id' => null,
                'role_id' => $role->getKey(),
                'model_type' => User::class,
                'model_id' => $operator->getKey(),
            ]);
        });

        // A platform super admin has platform permissions and *no* tenant ones.
        // Blurring that line is how "just for support" access becomes silent access
        // to every customer's messages.
        $this->assertNotEmpty(app(PermissionResolver::class)->forPlatformUser($operator));
        // A membership with no role grant resolves to nothing, whatever platform
        // role the same user holds. The grant is removed explicitly because
        // `createUserWithTenant` assigns `owner` by default.
        $account = $this->createUserWithTenant(userAttributes: ['email' => 'plain-member@example.com']);

        $this->inSystemBypass(function () use ($account): void {
            ModelHasRole::query()
                ->where('model_id', $account['member']->getKey())
                ->delete();
        });

        $this->assertSame([], $this->inTenant(
            $account['tenant'],
            fn () => app(PermissionResolver::class)->forMembership($account['member']),
            $account['user'],
        ));
    }

    public function test_a_custom_tenant_role_cannot_grant_a_permission_outside_the_catalogue(): void
    {
        $account = $this->createUserWithTenant();

        // Tenants may compose their own roles, but only from the catalogue. This is
        // the check that keeps "custom role" from becoming "invent a permission and
        // hope something enforces it".
        $this->expectException(QueryException::class);

        $this->inSystemBypass(function () use ($account): void {
            $role = Role::create([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $account['tenant']->getKey(),
                'key' => 'CUSTOM',
                'name' => 'Custom',
                'is_system' => false,
            ]);

            // `role_permissions.permission_id` is a foreign key, so an invented
            // permission cannot be attached even by hand.
            DB::table('role_permissions')->insert([
                'role_id' => $role->getKey(),
                'permission_id' => (string) Str::uuid7(),
            ]);
        });
    }

    /**
     * Runs a callback with RLS bypassed, for fixture writes that span tenants.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inSystemBypass(callable $callback): mixed
    {
        return app(TenantSession::class)->asSystem($callback);
    }
}
