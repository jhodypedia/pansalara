<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Authentication support tables.
 *
 * `auth_events` is the login history: it records every authentication outcome,
 * successful or not, with the reason. It is append-only and is what an operator
 * reads when a customer asks "was someone else in my account?".
 *
 * Deliberately *not* here: any token, secret, or session payload. A login history
 * that leaks a credential is worse than no login history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auth_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Nullable: a failed login may name an email that matches no user.
            $table->uuid('user_id')->nullable();
            $table->text('email')->nullable();
            $table->text('event');
            $table->text('status');
            // Machine-readable reason (`invalid_password`, `2fa_failed`,
            // `account_suspended`, …) for filtering; never a secret.
            $table->text('reason')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->text('user_agent')->nullable();
            $table->text('request_id')->nullable();
            // Hash of the user agent + ip, used to flag a login from an
            // unfamiliar device without storing anything identifying in the clear.
            $table->text('device_fingerprint')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['user_id', 'created_at']);
            $table->index(['email', 'created_at']);
            $table->index(['event', 'status', 'created_at']);
        });

        DB::statement(
            "ALTER TABLE auth_events ADD CONSTRAINT auth_events_status_check
             CHECK (status IN ('SUCCESS','FAILURE','CHALLENGE'))"
        );

        Schema::create('two_factor_recovery_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            // Codes are hashed with the same hasher as passwords, so a table
            // dump yields nothing usable. A code is single-use: `used_at` is set
            // inside the same transaction that consumes it.
            $table->text('code_hash');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_recovery_codes');
        Schema::dropIfExists('auth_events');
    }
};
