<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenants and the membership that binds users to them.
 *
 * `tenant_members` is the *only* link between a user and a tenant's data, which
 * is what makes "which tenant is this request for?" answerable from the
 * authenticated principal alone. A request never supplies a tenant id; the
 * resolver looks up an ACTIVE membership for the authenticated user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Customer-facing identifier (`ten_01J…`). The internal uuid never
            // leaves the platform, so it cannot be used to probe other rows.
            $table->text('public_id')->unique();
            $table->text('name');
            $table->text('slug')->unique();
            $table->text('status')->default('ACTIVE');
            // IANA name. Scheduling resolves quiet hours in this zone, so it is
            // validated against a real list rather than stored free-form.
            $table->text('timezone')->default('UTC');
            $table->text('locale')->default('en');
            $table->jsonb('settings')->default('{}');
            $table->timestampTz('suspended_at')->nullable();
            $table->text('suspended_reason')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
        });

        DB::statement(
            "ALTER TABLE tenants ADD CONSTRAINT tenants_status_check
             CHECK (status IN ('ACTIVE','SUSPENDED','DELETED'))"
        );

        Schema::create('tenant_members', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('user_id');
            $table->text('status')->default('ACTIVE');
            $table->uuid('invited_by')->nullable();
            $table->timestampTz('invited_at')->nullable();
            $table->timestampTz('joined_at')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('invited_by')->references('id')->on('users')->nullOnDelete();

            // One membership per user per tenant: a person cannot be both admin
            // and viewer of the same tenant through two rows.
            $table->unique(['tenant_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        DB::statement(
            "ALTER TABLE tenant_members ADD CONSTRAINT tenant_members_status_check
             CHECK (status IN ('INVITED','ACTIVE','SUSPENDED','REMOVED'))"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_members');
        Schema::dropIfExists('tenants');
    }
};
