<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\Rbac\PermissionCatalogue;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Seeds the permission catalogue and the built-in roles.
 *
 * Idempotent: running it twice changes nothing, and running it after adding a
 * permission grants it to the roles the catalogue names without disturbing a
 * tenant's custom roles. That is what makes it safe to include in a deploy.
 *
 * It never deletes. A permission removed from the catalogue is left in place and
 * simply stops being granted, because deleting a permission row would cascade
 * through `role_permissions` and silently alter every custom role that used it.
 */
final class RbacSeeder extends Seeder
{
    public function run(): void
    {
        $catalogue = PermissionCatalogue::allKeys();
        $groupOf = PermissionCatalogue::groupOf();

        $existing = Permission::query()->pluck('key')->all();
        $missing = array_values(array_diff($catalogue, $existing));

        foreach ($missing as $key) {
            Permission::create([
                'id' => (string) Str::uuid7(),
                'key' => $key,
                'group_name' => $groupOf[$key],
                'description' => null,
            ]);
        }

        $permissions = Permission::query()->whereIn('key', $catalogue)->get()->keyBy('key');

        // Tenant roles carry no tenant_id: they are the *templates* every tenant
        // copies. A tenant-scoped role with the same key is created per tenant by
        // TenantRoleProvisioner.
        $this->seedRoles(
            PermissionCatalogue::ROLE_MATRIX,
            tenantId: null,
            permissions: $permissions,
        );

        $this->seedRoles(
            PermissionCatalogue::PLATFORM_ROLE_MATRIX,
            tenantId: null,
            permissions: $permissions,
        );
    }

    /**
     * @param  array<string, list<string>>  $matrix
     * @param  Collection<string, Permission>  $permissions
     */
    private function seedRoles(array $matrix, ?string $tenantId, $permissions): void
    {
        foreach ($matrix as $key => $granted) {
            $role = Role::query()
                ->where('key', $key)
                ->where(fn ($q) => $tenantId === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $tenantId))
                ->first();

            if ($role === null) {
                $role = Role::create([
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $tenantId,
                    'key' => $key,
                    'name' => $this->displayName($key),
                    'description' => null,
                    'is_system' => true,
                ]);
            }

            $permissionIds = collect($granted)
                ->map(fn (string $permissionKey) => $permissions->get($permissionKey)?->getKey())
                ->filter()
                ->all();

            // `sync` (not `attach`) so a permission added to the matrix is granted
            // and one removed is revoked, while the rest are untouched.
            $role->permissions()->sync($permissionIds);
        }
    }

    private function displayName(string $key): string
    {
        return match ($key) {
            'super_admin' => 'Super administrator',
            'platform_support' => 'Platform support',
            default => Str::headline($key),
        };
    }
}
