<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audit log, notifications, and system settings.
 *
 * `audit_logs` is append-only by design and the domain never updates or deletes
 * a row. `before`/`after` are jsonb snapshots of the *changed* attributes only —
 * a full row copy would put secrets in the log, and a diff is what an
 * investigator actually needs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Nullable and nullOnDelete: audit history outlives the tenant row it
            // describes, otherwise deleting a tenant would erase the evidence of
            // who deleted it.
            $table->uuid('tenant_id')->nullable();
            $table->text('actor_type');
            $table->uuid('actor_id')->nullable();
            // Dotted action name (`device.reset_session`, `campaign.start`). This
            // is the field an operator filters on, so it is indexed.
            $table->text('action');
            $table->text('resource_type')->nullable();
            $table->uuid('resource_id')->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->text('user_agent')->nullable();
            $table->text('request_id')->nullable();
            $table->timestampTz('occurred_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->nullOnDelete();
        });

        DB::statement(
            "ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_actor_type_check
             CHECK (actor_type IN ('user','api_key','system','platform_admin'))"
        );

        DB::statement(
            'CREATE INDEX audit_tenant_time_idx ON audit_logs (tenant_id, occurred_at DESC)'
        );
        DB::statement(
            'CREATE INDEX audit_action_time_idx ON audit_logs (action, occurred_at DESC)'
        );
        DB::statement(
            'CREATE INDEX audit_resource_idx ON audit_logs (resource_type, resource_id)'
        );
        DB::statement(
            'CREATE INDEX audit_actor_idx ON audit_logs (actor_type, actor_id, occurred_at DESC)'
        );

        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();
            $table->uuid('user_id')->nullable();
            $table->text('type');
            $table->text('title');
            $table->text('body');
            $table->jsonb('data')->default('{}');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->index(['user_id', 'read_at', 'created_at']);
        });

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->text('key')->primary();
            $table->jsonb('value');
            // A secret setting is never returned through the API in any form; the
            // API returns `is_set: true` instead. Marking it here is what lets the
            // serialiser decide that centrally.
            $table->boolean('is_secret')->default(false);
            $table->uuid('updated_by')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_settings');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
    }
};
