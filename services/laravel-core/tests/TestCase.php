<?php

namespace Tests;

use App\Models\ModelHasRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\PublicId;
use App\Support\Tenancy\TenantSession;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    /**
     * Whether the RBAC/plan catalogue has been seeded for this test.
     *
     * Seeding is per-test (not once) because the database is refreshed between
     * tests; a static flag would skip seeding after the refresh and every
     * authorization assertion would then fail for the wrong reason.
     */
    protected bool $seedRbac = true;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->seedRbac) {
            $this->seed([RbacSeeder::class, PlanSeeder::class]);
        }
    }

    /**
     * Creates a user with a fresh workspace and the given tenant role.
     *
     * @return array{user: User, tenant: Tenant, member: TenantMember}
     */
    protected function createUserWithTenant(string $roleKey = Role::OWNER, array $userAttributes = []): array
    {
        $user = User::factory()->create($userAttributes);

        // The membership and the workspace are both RLS-protected, and both need
        // the user GUC to be writable. So the user exists first, is identified,
        // and only then is the workspace created — the same order registration
        // uses for the same reason.
        $session = app(TenantSession::class);
        $session->focusUser($user);

        $tenant = Tenant::create([
            'id' => (string) Str::uuid7(),
            'public_id' => PublicId::generate('tenant'),
            'name' => 'Test workspace',
            'slug' => 'test-'.Str::lower(Str::random(8)),
            'timezone' => 'UTC',
            'locale' => 'en',
            'settings' => [],
        ]);

        // The membership is the bootstrap row: it must be writable before any
        // tenant is resolved, which is why only the user GUC is set here. Once the
        // row exists, the tenant becomes resolvable and is activated fully.
        $member = TenantMember::create([
            'tenant_id' => $tenant->getKey(),
            'user_id' => $user->getKey(),
            'status' => 'ACTIVE',
            'joined_at' => now(),
        ]);

        $session->activate($tenant, $user);

        $role = Role::query()->where('key', $roleKey)->whereNull('tenant_id')->firstOrFail();

        ModelHasRole::create([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->getKey(),
            'role_id' => $role->getKey(),
            'model_type' => TenantMember::class,
            'model_id' => $member->getKey(),
        ]);

        $session->clear();

        return ['user' => $user, 'tenant' => $tenant, 'member' => $member];
    }

    /**
     * Acts as a user with a bearer token, without going through the login endpoint.
     *
     * Uses a real Sanctum token rather than `actingAs` so the request exercises the
     * same guard the client will use.
     */
    protected function actingAsToken(User $user, ?string $tenantPublicId = null): static
    {
        // Mirrors `AuthService::issueToken`: a session token carries the `session`
        // ability, which every account-scoped route requires.
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $headers = ['Authorization' => "Bearer {$token}"];

        if ($tenantPublicId !== null) {
            $headers['X-Tenant-Id'] = $tenantPublicId;
        }

        return $this->withHeaders($headers);
    }

    /**
     * Runs a callback with the tenant active, as a request would.
     *
     * Needed for assertions that read tenant-owned tables directly: RLS fails
     * closed, so without this a raw count would be zero and a test would pass for
     * the wrong reason.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function inTenant(Tenant $tenant, callable $callback, ?User $user = null): mixed
    {
        $session = app(TenantSession::class);

        $session->activate($tenant, $user ?? User::factory()->create());

        try {
            return $callback();
        } finally {
            $session->clear();
        }
    }

    /**
     * Asserts a JSON response is the standard error envelope with the given code.
     */
    protected function assertErrorCode(string $expectedCode, $response): void
    {
        $response->assertJsonPath('success', false);
        $response->assertJsonPath('error.code', $expectedCode);
        $response->assertJsonStructure(['success', 'message', 'error', 'meta' => ['request_id']]);
    }

    /**
     * Issues a test request exactly as a new HTTP request would arrive.
     *
     * In production every request gets a fresh container and fresh auth guards.
     * A feature test that issues several requests shares one application
     * instance, and `auth:sanctum` caches the user it resolved — along with the
     * access token — so the *second* request would silently reuse the first
     * request's identity. That makes "does this token still work after logout?"
     * answer yes, and makes a challenge token look like a session, both of which
     * are artifacts that hide real defects.
     *
     * Forgetting the guards here reproduces production semantics for every test
     * without each test having to remember to ask for it.
     *
     * @param  string  $method
     * @param  Uri|string  $uri
     * @param  array  $parameters
     * @param  array  $cookies
     * @param  array  $files
     * @param  array  $server
     * @param  string|null  $content
     * @return TestResponse
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        Auth::forgetGuards();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
