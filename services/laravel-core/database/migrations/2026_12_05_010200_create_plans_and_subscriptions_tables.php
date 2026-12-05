<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plans and subscriptions — schema only at this phase.
 *
 * No billing provider is wired up yet, and no code path may fabricate an ACTIVE
 * subscription. The tables exist because device and message limits resolve
 * through them, and Phase 4 needs a real plan to check a quota against.
 *
 * `plans.limits` is jsonb because the limit set is product-shaped and will grow
 * (devices, api_rpm, messages_month, campaigns, team_members, webhooks,
 * storage_bytes). Reading a limit goes through `PlanLimits`, which validates the
 * keys it consumes instead of trusting the blob.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('key')->unique();
            $table->text('name');
            // numeric, never float: money arithmetic must be exact.
            $table->decimal('price_monthly', 12, 2)->default(0);
            $table->decimal('price_annual', 12, 2)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->jsonb('limits');
            $table->jsonb('features')->default('{}');
            $table->boolean('is_public')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
        });

        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('plan_id');
            $table->text('status');
            $table->text('interval');
            $table->timestampTz('current_period_start');
            $table->timestampTz('current_period_end');
            $table->boolean('cancel_at_period_end')->default(false);
            // `stripe`, `paddle`, or `manual`. `provider_ref` is unique per
            // provider so a replayed webhook cannot create a second row.
            $table->text('provider')->nullable();
            $table->text('provider_ref')->nullable();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('plan_id')->references('id')->on('plans')->restrictOnDelete();
        });

        DB::statement(
            "ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_status_check
             CHECK (status IN ('TRIALING','ACTIVE','PAST_DUE','CANCELED','EXPIRED'))"
        );
        DB::statement(
            "ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_interval_check
             CHECK (\"interval\" IN ('MONTHLY','ANNUAL'))"
        );

        // A tenant has at most one live subscription. Enforced as a partial
        // unique index so historical rows (CANCELED/EXPIRED) accumulate freely.
        DB::statement(
            "CREATE UNIQUE INDEX subscriptions_one_active_uq
             ON subscriptions (tenant_id)
             WHERE status IN ('TRIALING','ACTIVE','PAST_DUE')"
        );

        DB::statement(
            'CREATE UNIQUE INDEX subscriptions_provider_ref_uq
             ON subscriptions (provider, provider_ref)
             WHERE provider_ref IS NOT NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('plans');
    }
};
