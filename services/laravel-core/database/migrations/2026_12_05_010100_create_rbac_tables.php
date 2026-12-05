<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The RBAC schema: roles, permissions, and the two grant tables.
 *
 * Shapes are deliberately compatible with `spatie/laravel-permission` so the
 * package can be adopted without a migration rewrite. The package is *not*
 * installed yet: this phase needs the tables and the authorization logic, and
 * hand-rolling the checks first keeps the semantics visible and testable. If the
 * package is added later it maps onto these tables rather than replacing them.
 *
 * `roles.tenant_id IS NULL` means a platform role (`super_admin`,
 * `platform_support`). A platform role is not a wildcard over tenant data: the
 * policies still require a real tenant context, and platform reads are audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // NULL = platform role. Scoped roles belong to exactly one tenant.
            $table->uuid('tenant_id')->nullable();
            $table->text('key');
            $table->text('name');
            $table->text('description')->nullable();
            // System roles cannot be renamed or deleted through the API: the
            // permission catalogue is seeded against these keys.
            $table->boolean('is_system')->default(false);
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // A unique index over a nullable column would treat every NULL as
        // distinct, letting `super_admin` be inserted twice. COALESCE folds the
        // platform scope into a sentinel uuid so the constraint actually holds.
        DB::statement(
            "CREATE UNIQUE INDEX roles_scope_key_uq
             ON roles (COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid), key)"
        );
        DB::statement(
            'ALTER TABLE roles ADD CONSTRAINT roles_platform_scope_check
             CHECK (tenant_id IS NOT NULL OR is_system = true)'
        );

        Schema::create('permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('key')->unique();
            // Groups drive the permission-aware navigation payload; a permission
            // always belongs to exactly one group.
            $table->text('group_name');
            $table->text('description')->nullable();
            $table->timestampTz('created_at')->nullable();
        });

        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->uuid('role_id');
            $table->uuid('permission_id');

            $table->primary(['role_id', 'permission_id']);
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
            $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
        });

        Schema::create('model_has_roles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();
            $table->uuid('role_id');
            $table->text('model_type');
            $table->uuid('model_id');
            $table->timestampTz('created_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();

            $table->unique(['tenant_id', 'role_id', 'model_type', 'model_id']);
            $table->index(['model_type', 'model_id']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();
            $table->uuid('permission_id');
            $table->text('model_type');
            $table->uuid('model_id');
            $table->uuid('granted_by')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
            $table->foreign('granted_by')->references('id')->on('users')->nullOnDelete();

            $table->unique(['tenant_id', 'permission_id', 'model_type', 'model_id']);
            $table->index(['model_type', 'model_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
