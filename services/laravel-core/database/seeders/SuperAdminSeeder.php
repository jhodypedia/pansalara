<?php

namespace Database\Seeders;

use App\Models\ModelHasRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\PublicId;
use App\Support\Tenancy\TenantSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Bootstraps the first super administrator from the environment.
 *
 * The credential comes from `ELENA_SUPER_ADMIN_EMAIL` / `ELENA_SUPER_ADMIN_PASSWORD`
 * and is never hardcoded: a seeded default password in source is a backdoor that
 * survives every deploy. If the variables are absent the seeder does nothing and
 * says so — an operator must opt in.
 *
 * Idempotent: re-running promotes the named user if they already exist rather
 * than failing on the unique email.
 */
final class SuperAdminSeeder extends Seeder
{
    public function run(): void
    {
        // A seeder runs with no request and no authenticated user, so no tenant
        // GUC is set and the `tenants` insert — the very first one — would be
        // refused by RLS. `asSystem` is the explicit console context for exactly
        // this: it is never reachable from a request path.
        app(TenantSession::class)->asSystem(fn () => $this->bootstrap());
    }

    private function bootstrap(): void
    {
        $email = trim((string) env('ELENA_SUPER_ADMIN_EMAIL', ''));
        $password = (string) env('ELENA_SUPER_ADMIN_PASSWORD', '');
        $name = trim((string) env('ELENA_SUPER_ADMIN_NAME', 'Platform Administrator'));

        if ($email === '' || $password === '') {
            $this->command?->warn(
                'Skipping super admin bootstrap: set ELENA_SUPER_ADMIN_EMAIL and ELENA_SUPER_ADMIN_PASSWORD to create one.'
            );

            return;
        }

        if (strlen($password) < 12) {
            $this->command?->error(
                'Refusing to create the super admin: ELENA_SUPER_ADMIN_PASSWORD must be at least 12 characters.'
            );

            return;
        }

        $role = Role::query()
            ->where('key', Role::SUPER_ADMIN)
            ->whereNull('tenant_id')
            ->first();

        if ($role === null) {
            $this->command?->error('Refusing to create the super admin: run RbacSeeder first.');

            return;
        }

        $user = User::query()->where('email', mb_strtolower($email))->first();

        if ($user === null) {
            $user = new User;
            $user->forceFill([
                'id' => (string) Str::uuid7(),
                'name' => $name,
                'email' => mb_strtolower($email),
                'password_hash' => $password,
                'status' => 'ACTIVE',
                'email_verified_at' => now(),
                'password_changed_at' => now(),
            ]);
            $user->save();
        }

        // The platform role grant carries no tenant: it is not a property of any
        // one workspace.
        ModelHasRole::firstOrCreate(
            [
                'tenant_id' => null,
                'role_id' => $role->getKey(),
                'model_type' => User::class,
                'model_id' => $user->getKey(),
            ],
            ['id' => (string) Str::uuid7()],
        );

        // A super admin with no workspace cannot exercise tenant-scoped features
        // while acting as a customer would. Give them a private workspace they own
        // so the platform and the product can both be exercised with one account.
        if (! TenantMember::query()->where('user_id', $user->getKey())->exists()) {
            $tenant = Tenant::create([
                'id' => (string) Str::uuid7(),
                'public_id' => PublicId::generate('tenant'),
                'name' => 'Platform',
                'slug' => 'platform-'.Str::lower(Str::random(6)),
                'timezone' => 'UTC',
                'locale' => 'en',
                'settings' => [],
            ]);

            $member = TenantMember::create([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenant->getKey(),
                'user_id' => $user->getKey(),
                'status' => 'ACTIVE',
                'joined_at' => now(),
            ]);

            $ownerRole = Role::query()->where('key', Role::OWNER)->whereNull('tenant_id')->first();

            if ($ownerRole !== null) {
                ModelHasRole::firstOrCreate([
                    'tenant_id' => $tenant->getKey(),
                    'role_id' => $ownerRole->getKey(),
                    'model_type' => TenantMember::class,
                    'model_id' => $member->getKey(),
                ], ['id' => (string) Str::uuid7()]);
            }
        }

        $this->command?->info("Super admin ready: {$email}");
    }
}
