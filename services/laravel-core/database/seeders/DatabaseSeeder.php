<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * The seed order that produces a usable platform.
 *
 * Rbac before plans before the super admin: the super-admin seeder assigns a role
 * and creates a workspace, so both must exist first.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RbacSeeder::class,
            PlanSeeder::class,
            SuperAdminSeeder::class,
        ]);
    }
}
