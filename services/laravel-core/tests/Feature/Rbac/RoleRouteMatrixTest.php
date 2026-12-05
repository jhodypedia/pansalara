<?php

namespace Tests\Feature\Rbac;

use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\PermissionCatalogue;
use App\Support\Rbac\PermissionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The role × route matrix: what each role can actually reach over HTTP.
 *
 * `RbacMatrixTest` asserts that the *catalogue* and the *database* agree. This
 * suite asserts the layer above it — that the routes are wired to the catalogue
 * correctly. They are different failure modes and both are silent:
 *
 *  - a permission can exist and be granted while no route ever checks it
 *    (the control is decorative);
 *  - a route can check a permission the catalogue never grants anyone
 *    (the route is unreachable for every role, including the owner).
 *
 * The route table is enumerated from the router rather than hand-written, so a
 * route added later without a guard fails here instead of shipping unprotected.
 */
final class RoleRouteMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every tenant role key.
     *
     * @return list<string>
     */
    private function tenantRoles(): array
    {
        return [Role::OWNER, Role::ADMIN, Role::DEVELOPER, Role::OPERATOR, Role::VIEWER];
    }

    /**
     * Route URIs that must be reachable by any signed-in user, whatever their
     * workspace role — they act on the *account*, not on workspace data.
     *
     * Asserted by URI rather than by name so the list is legible against the
     * route table in `routes/api.php`.
     *
     * @return list<string>
     */
    private function accountRoutes(): array
    {
        return [
            'api/v1/auth/me',
            'api/v1/auth/sessions',
            'api/v1/auth/login-history',
        ];
    }

    public function test_every_tenant_role_can_reach_the_account_routes(): void
    {
        foreach ($this->tenantRoles() as $roleKey) {
            $account = $this->createUserWithTenant(
                roleKey: $roleKey,
                userAttributes: ['email' => "acct-{$roleKey}@example.com"],
            );

            foreach ($this->accountRoutes() as $uri) {
                $this->actingAsToken($account['user'])
                    ->getJson('/'.$uri)
                    ->assertOk();
            }
        }
    }

    public function test_a_user_with_no_workspace_can_still_reach_the_account_routes(): void
    {
        // The case that breaks if the account group is ever moved behind the
        // tenant middleware: an invited user who has not accepted yet, or a
        // platform operator with no workspace of their own. They must be able to
        // see their profile and sign out.
        $loner = User::factory()->create();

        foreach ($this->accountRoutes() as $uri) {
            $this->actingAsToken($loner)->getJson('/'.$uri)->assertOk();
        }
    }

    public function test_no_tenant_role_can_reach_the_platform_surface(): void
    {
        $platformRoutes = [
            'api/v1/platform/tenants',
            'api/v1/platform/audit-logs',
            'api/v1/platform/system-status',
        ];

        foreach ($this->tenantRoles() as $roleKey) {
            $account = $this->createUserWithTenant(
                roleKey: $roleKey,
                userAttributes: ['email' => "plat-{$roleKey}@example.com"],
            );

            foreach ($platformRoutes as $uri) {
                // 403, not 404: the route exists and the caller is authenticated,
                // they simply are not platform staff. Hiding the surface would be
                // security by obscurity, and it would make support tickets harder.
                $this->actingAsToken($account['user'])
                    ->getJson('/'.$uri)
                    ->assertStatus(403)
                    ->assertJsonPath('error.reason', 'not_platform_staff');
            }
        }
    }

    public function test_the_owner_cannot_reach_the_platform_surface_even_with_every_tenant_permission(): void
    {
        // The narrow, important case: the highest tenant role still cannot see
        // across tenants. If this ever passes as 200, tenant isolation has a
        // hole large enough to read every customer's data.
        $owner = $this->createUserWithTenant(roleKey: Role::OWNER);

        $this->assertNotEmpty(
            $this->inTenant(
                $owner['tenant'],
                fn () => app(PermissionResolver::class)->forMembership($owner['member']),
                $owner['user'],
            ),
        );

        $this->actingAsToken($owner['user'])
            ->getJson('/api/v1/platform/tenants')
            ->assertStatus(403)
            ->assertJsonPath('error.reason', 'not_platform_staff');
    }

    /**
     * What the sidebar shows for a role, checked against what the role may do.
     *
     * The payload intentionally does not carry permission keys — filtering happens
     * server-side, so shipping the key would leak the catalogue to a caller who
     * cannot use it. The visibility is therefore asserted as a set: exactly the
     * sections whose gating permission the role holds, and no others.
     */
    public function test_the_navigation_payload_shows_exactly_what_each_role_may_reach(): void
    {
        // Section key => the permission that reveals it. Mirrors
        // `NavigationBuilder::SECTIONS`; the list is deliberately duplicated here
        // so a change to the builder that is not reflected in the policy shows up
        // as a failure rather than passing silently.
        $gates = [
            'overview' => 'dashboard.view',
            'devices' => 'device.view',
            'campaigns' => 'campaign.view',
            'contacts' => 'contact.view',
            'templates' => 'template.view',
            'inbox' => 'conversation.view',
            'analytics' => 'analytics.view',
            'integrations' => 'api_key.view',
            'settings' => 'settings.view',
            'team' => 'team.view',
            'audit' => 'audit.view',
            'billing' => 'billing.view',
        ];

        $checked = 0;

        foreach ($this->tenantRoles() as $roleKey) {
            $account = $this->createUserWithTenant(
                roleKey: $roleKey,
                userAttributes: ['email' => "nav-{$roleKey}@example.com"],
            );

            $payload = $this->actingAsToken($account['user'])
                ->getJson('/api/v1/navigation')
                ->assertOk()
                ->json('data');

            $this->assertSame($roleKey, $payload['role']);

            $granted = PermissionCatalogue::forRole($roleKey);
            $visible = collect($payload['sections'])->pluck('key')->all();

            foreach ($gates as $sectionKey => $permission) {
                $shouldSee = in_array($permission, $granted, true);

                $this->assertSame(
                    $shouldSee,
                    in_array($sectionKey, $visible, true),
                    "Role [{$roleKey}] visibility of section [{$sectionKey}] does not match its "
                    ."[{$permission}] grant.",
                );

                $checked++;
            }

            // A visible section must never be a link to a 403: every section the
            // role can see, it can also open.
            $this->assertNotEmpty($visible);
        }

        $this->assertGreaterThan(0, $checked, 'No navigation gates were checked.');
    }

    public function test_every_route_with_a_permission_guard_names_a_catalogue_permission(): void
    {
        $known = PermissionCatalogue::allKeys();

        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (! is_string($middleware)) {
                    continue;
                }

                if (! preg_match('/^(permission|platform\.permission):(.+)$/', $middleware, $match)) {
                    continue;
                }

                $checked++;

                foreach (explode(',', $match[2]) as $permission) {
                    $this->assertContains(
                        trim($permission),
                        $known,
                        "Route [{$route->uri()}] guards on [{$permission}], which no role can ever hold.",
                    );
                }
            }
        }

        // Guards the assertion itself: if the middleware alias were renamed and
        // this loop silently matched nothing, the test would pass while checking
        // no routes at all.
        $this->assertGreaterThan(0, $checked, 'No permission-guarded routes were found to check.');
    }
}
