<?php

namespace Tests\Feature\Tenancy;

use App\Models\AuditLog;
use App\Models\ModelHasRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\Tenancy\TenantSession;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Proves tenant isolation at every layer it is claimed to exist.
 *
 * There are three layers, and a test for each because they fail differently:
 *
 *   1. **Routing/middleware** — a request naming a tenant the caller does not
 *      belong to is refused, never silently served from another workspace.
 *   2. **Model scope** — an Eloquent query without the tenant applied cannot
 *      return foreign rows even if the GUC is somehow correct.
 *   3. **Row-level security** — the database itself refuses, so a bug in layers
 *      1 and 2 (or a raw query that bypasses both) still cannot leak.
 *
 * A test that only exercised layer 1 would pass while a raw `DB::table()` call
 * leaked everything, which is why layer 3 is asserted with hand-written SQL.
 */
final class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Two unrelated tenants, each with an owner.
     *
     * @return array{
     *     a: array{user: User, tenant: Tenant},
     *     b: array{user: User, tenant: Tenant}
     * }
     */
    private function twoTenants(): array
    {
        $a = $this->createUserWithTenant(userAttributes: ['email' => 'owner-a@example.com']);
        $b = $this->createUserWithTenant(userAttributes: ['email' => 'owner-b@example.com']);

        return [
            'a' => ['user' => $a['user'], 'tenant' => $a['tenant']],
            'b' => ['user' => $b['user'], 'tenant' => $b['tenant']],
        ];
    }

    public function test_naming_another_tenants_public_id_is_refused(): void
    {
        $tenants = $this->twoTenants();

        $response = $this->actingAsToken($tenants['a']['user'])
            ->withHeaders(['X-Tenant-Id' => $tenants['b']['tenant']->public_id])
            ->getJson('/api/v1/navigation');

        // 403, not 404 and not a fallback: the tenant exists, the caller simply
        // may not act in it. A fallback to tenant A would silently show the wrong
        // workspace, which is worse than an error.
        $response->assertStatus(403);
        $response->assertJsonPath('error.reason', 'tenant_not_accessible');
    }

    public function test_naming_another_tenants_internal_id_is_also_refused(): void
    {
        $tenants = $this->twoTenants();

        // The internal UUID is not a secret in the sense of being unguessable
        // forever, so it must not be an access grant either.
        $this->actingAsToken($tenants['a']['user'])
            ->withHeaders(['X-Tenant-Id' => $tenants['b']['tenant']->getKey()])
            ->getJson('/api/v1/navigation')
            ->assertStatus(403);
    }

    public function test_an_unrecognised_tenant_header_is_refused_rather_than_ignored(): void
    {
        $tenants = $this->twoTenants();

        $this->actingAsToken($tenants['a']['user'])
            ->withHeaders(['X-Tenant-Id' => 'tnt_doesnotexist'])
            ->getJson('/api/v1/navigation')
            ->assertStatus(403)
            ->assertJsonPath('error.reason', 'tenant_not_accessible');
    }

    public function test_a_user_with_no_membership_is_refused_tenant_scoped_routes(): void
    {
        $loner = User::factory()->create();

        $response = $this->actingAsToken($loner)->getJson('/api/v1/navigation');

        $response->assertStatus(403);
        $response->assertJsonPath('error.reason', 'no_membership');
    }

    public function test_a_user_with_no_membership_can_still_use_account_routes(): void
    {
        $loner = User::factory()->create(['email' => 'loner@example.com']);

        // Being without a workspace must not make the account unusable: this user
        // can read their profile and sign out.
        $this->actingAsToken($loner)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', 'loner@example.com')
            ->assertJsonPath('data.tenant', null);
    }

    public function test_a_suspended_membership_does_not_grant_access(): void
    {
        $tenants = $this->twoTenants();

        $this->inTenant($tenants['a']['tenant'], function () use ($tenants): void {
            DB::table('tenant_members')
                ->where('user_id', $tenants['a']['user']->getKey())
                ->update(['status' => 'SUSPENDED']);
        }, $tenants['a']['user']);

        $this->actingAsToken($tenants['a']['user'])
            ->getJson('/api/v1/navigation')
            ->assertStatus(403)
            ->assertJsonPath('error.reason', 'no_membership');
    }

    public function test_a_suspended_tenant_does_not_grant_access(): void
    {
        $tenants = $this->twoTenants();

        $this->inTenant($tenants['a']['tenant'], function () use ($tenants): void {
            DB::table('tenants')
                ->where('id', $tenants['a']['tenant']->getKey())
                ->update(['status' => 'SUSPENDED']);
        }, $tenants['a']['user']);

        $this->actingAsToken($tenants['a']['user'])
            ->getJson('/api/v1/navigation')
            ->assertStatus(403);
    }

    public function test_an_expired_membership_does_not_grant_access(): void
    {
        $tenants = $this->twoTenants();

        // There is no membership `expires_at` column, so "expired" is expressed the
        // only way the schema allows: a status that is not ACTIVE. The assertion is
        // that the resolver's filter is on `status`, not merely on row existence.
        $this->inTenant($tenants['a']['tenant'], function () use ($tenants): void {
            DB::table('tenant_members')
                ->where('user_id', $tenants['a']['user']->getKey())
                ->update(['status' => 'REMOVED']);
        }, $tenants['a']['user']);

        $this->actingAsToken($tenants['a']['user'])
            ->getJson('/api/v1/navigation')
            ->assertStatus(403);
    }

    /*
    |--------------------------------------------------------------------------
    | Layer 2: the model scope
    |--------------------------------------------------------------------------
    */

    public function test_the_model_scope_hides_another_tenants_rows(): void
    {
        $tenants = $this->twoTenants();

        $this->inTenant($tenants['a']['tenant'], function () use ($tenants): void {
            // Tenant A sees only its own membership.
            $visible = TenantMember::query()->pluck('tenant_id')->unique()->all();

            $this->assertSame([$tenants['a']['tenant']->getKey()], $visible);

            // And asking for B's rows by id returns nothing rather than B's data.
            $this->assertSame(
                0,
                TenantMember::query()
                    ->where('tenant_id', $tenants['b']['tenant']->getKey())
                    ->count(),
            );
        }, $tenants['a']['user']);
    }

    public function test_without_a_tenant_context_the_scope_returns_nothing(): void
    {
        $this->twoTenants();

        // Fail closed. An empty result is the safe default; a populated one would
        // mean every background job and console command reads all tenants.
        $this->assertSame(0, TenantMember::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Layer 3: row-level security, asserted with raw SQL
    |--------------------------------------------------------------------------
    |
    | These deliberately bypass Eloquent. If isolation depended on a model scope,
    | one `DB::table()` in a report or a migration would leak every tenant.
    |
    */

    public function test_raw_sql_with_a_tenant_guc_cannot_read_another_tenants_members(): void
    {
        $tenants = $this->twoTenants();

        $session = app(TenantSession::class);
        $session->activate($tenants['a']['tenant'], $tenants['a']['user']);

        try {
            $rows = DB::select('SELECT tenant_id FROM tenant_members');

            $this->assertNotEmpty($rows);
            foreach ($rows as $row) {
                $this->assertSame($tenants['a']['tenant']->getKey(), $row->tenant_id);
            }

            $foreign = DB::select('SELECT id FROM tenant_members WHERE tenant_id = ?', [
                $tenants['b']['tenant']->getKey(),
            ]);

            $this->assertSame([], $foreign);
        } finally {
            $session->clear();
        }
    }

    public function test_forging_the_tenant_guc_does_not_help_without_the_bypass(): void
    {
        $tenants = $this->twoTenants();

        // Simulates a compromised or buggy code path that sets the GUC to a
        // tenant the caller does not belong to. RLS cannot tell "forged" from
        // "legitimate" — but it also does not need to: the policy only admits the
        // row if the GUC matches *and* the connection is entitled to that value,
        // which the application only ever does after resolving a real membership.
        //
        // What this asserts is the narrower, still-important property: setting a
        // GUC never widens visibility beyond the tenant named in it.
        $session = app(TenantSession::class);
        $session->activate($tenants['b']['tenant'], $tenants['b']['user']);

        try {
            $aRows = DB::select('SELECT id FROM tenant_members WHERE tenant_id = ?', [
                $tenants['a']['tenant']->getKey(),
            ]);

            $this->assertSame([], $aRows);
        } finally {
            $session->clear();
        }
    }

    public function test_clearing_the_tenant_guc_returns_no_rows_at_all(): void
    {
        $this->twoTenants();

        app(TenantSession::class)->clear();

        // The subtle one: `tenant_id = NULL` is never true, so clearing the GUC
        // yields zero rows rather than all rows. Getting this backwards would turn
        // a "safe default" into a full leak.
        $this->assertSame(0, count(DB::select('SELECT id FROM tenant_members')));
        $this->assertSame(0, count(DB::select('SELECT id FROM tenants')));
    }

    public function test_a_raw_cross_tenant_insert_is_rejected_by_the_database(): void
    {
        $tenants = $this->twoTenants();

        $session = app(TenantSession::class);
        $session->activate($tenants['a']['tenant'], $tenants['a']['user']);

        try {
            $this->expectException(QueryException::class);

            // Writing a row that claims to belong to B while the session is A.
            // Without WITH CHECK this would succeed and plant a row A can read.
            DB::table('tenant_members')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenants['b']['tenant']->getKey(),
                'user_id' => $tenants['a']['user']->getKey(),
                'status' => 'ACTIVE',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            $session->clear();
        }
    }

    public function test_a_cross_tenant_update_touches_no_rows(): void
    {
        $tenants = $this->twoTenants();

        $session = app(TenantSession::class);
        $session->activate($tenants['a']['tenant'], $tenants['a']['user']);

        try {
            // RLS makes the foreign row invisible, so the UPDATE matches nothing
            // and reports zero affected rows — it does not error, and it does not
            // modify B.
            $affected = DB::update(
                'UPDATE tenant_members SET status = ? WHERE tenant_id = ?',
                ['SUSPENDED', $tenants['b']['tenant']->getKey()],
            );

            $this->assertSame(0, $affected);
        } finally {
            $session->clear();
        }

        // B's membership is untouched.
        $this->inTenant($tenants['b']['tenant'], function () use ($tenants): void {
            $this->assertSame(
                'ACTIVE',
                DB::table('tenant_members')
                    ->where('user_id', $tenants['b']['user']->getKey())
                    ->value('status'),
            );
        }, $tenants['b']['user']);
    }

    public function test_a_cross_tenant_delete_removes_nothing(): void
    {
        $tenants = $this->twoTenants();

        $session = app(TenantSession::class);
        $session->activate($tenants['a']['tenant'], $tenants['a']['user']);

        try {
            $affected = DB::delete('DELETE FROM tenant_members WHERE tenant_id = ?', [
                $tenants['b']['tenant']->getKey(),
            ]);

            $this->assertSame(0, $affected);
        } finally {
            $session->clear();
        }

        $this->inTenant($tenants['b']['tenant'], function () use ($tenants): void {
            $this->assertSame(
                1,
                DB::table('tenant_members')->where('user_id', $tenants['b']['user']->getKey())->count(),
            );
        }, $tenants['b']['user']);
    }

    public function test_the_bypass_guc_is_what_widens_visibility(): void
    {
        $this->twoTenants();

        $session = app(TenantSession::class);

        $session->withoutIsolation(function (): void {
            // This is the only way to read across tenants, and it is reachable only
            // from platform code that also writes an audit row.
            $this->assertSame(2, count(DB::select('SELECT id FROM tenant_members')));
        });
    }

    public function test_the_bypass_does_not_survive_the_callback(): void
    {
        $this->twoTenants();

        app(TenantSession::class)->withoutIsolation(fn () => null);

        // If the bypass leaked past its scope, every later query in the process
        // would read all tenants — the worst possible failure mode on a warm
        // worker.
        $this->assertSame(0, count(DB::select('SELECT id FROM tenant_members')));
    }

    /*
    |--------------------------------------------------------------------------
    | Layer 1 for the platform surface
    |--------------------------------------------------------------------------
    */

    public function test_a_regular_user_cannot_reach_platform_endpoints(): void
    {
        $tenants = $this->twoTenants();

        foreach (['/api/v1/platform/tenants', '/api/v1/platform/audit-logs', '/api/v1/platform/system-status'] as $uri) {
            $this->actingAsToken($tenants['a']['user'])
                ->getJson($uri)
                ->assertStatus(403);
        }
    }

    public function test_a_platform_operator_sees_tenants_across_the_platform(): void
    {
        $tenants = $this->twoTenants();

        $operator = User::factory()->create(['email' => 'ops@example.com']);
        $this->grantPlatformRole($operator, 'platform_support');

        $response = $this->actingAsToken($operator)->getJson('/api/v1/platform/tenants');

        $response->assertOk();

        $ids = collect($response->json('data.tenants'))->pluck('id')->all();

        // Cross-tenant visibility is the whole purpose of the platform surface, so
        // both workspaces must appear — and that read must have been audited.
        $this->assertContains($tenants['a']['tenant']->public_id, $ids);
        $this->assertContains($tenants['b']['tenant']->public_id, $ids);

        // Read the audit trail back through the same bypass the platform surface
        // uses. Asserting it without one would fail for the right reason — the row
        // is tenant-less, so no tenant session may see it.
        $auditRows = $this->inBypass(fn () => AuditLog::query()
            ->where('action', 'platform.tenants.viewed')
            ->count());

        $this->assertGreaterThanOrEqual(1, $auditRows);
    }

    public function test_the_tenant_header_cannot_be_used_to_escape_the_platform_surface(): void
    {
        $tenants = $this->twoTenants();

        // A platform operator who is also a member of tenant A must still get the
        // platform view, not tenant A's view, when they call a platform route.
        $operator = $tenants['a']['user'];
        $this->grantPlatformRole($operator, 'platform_support');

        $this->actingAsToken($operator)
            ->withHeaders(['X-Tenant-Id' => $tenants['b']['tenant']->public_id])
            ->getJson('/api/v1/platform/tenants')
            ->assertOk();
    }

    /**
     * Runs a callback with both isolation layers disabled.
     *
     * For test assertions only: a tenant-less row (or another tenant's row) is
     * invisible to a tenant session by design, so verifying it requires the same
     * audited bypass the platform surface uses.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function inBypass(callable $callback): mixed
    {
        return app(TenantSession::class)->withoutIsolation($callback);
    }

    /**
     * Grants a platform-scoped role.
     *
     * Platform roles have a null `tenant_id`, so the grant is not a tenant write.
     */
    private function grantPlatformRole(User $user, string $roleKey): void
    {
        $role = Role::query()->where('key', $roleKey)->whereNull('tenant_id')->firstOrFail();

        ModelHasRole::create([
            'id' => (string) Str::uuid7(),
            'tenant_id' => null,
            'role_id' => $role->getKey(),
            'model_type' => User::class,
            'model_id' => $user->getKey(),
        ]);
    }
}
