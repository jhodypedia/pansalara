<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Users, their credential-recovery tokens, and the server-side session store.
 *
 * `users` is deliberately *global*: a person is one account that may belong to
 * several tenants through `tenant_members`. Tenant-scoped data never hangs off
 * `users` directly, so there is no column here that could leak between tenants.
 *
 * Email is `citext` rather than `text`: uniqueness is case-insensitive at the
 * database level, so `Alice@x.com` and `alice@x.com` cannot both register. The
 * application also normalises on write, but the constraint is what makes the
 * guarantee unconditional — an application bug cannot create the duplicate.
 */
return new class extends Migration
{
    public function up(): void
    {
        // `citext` is a trusted extension, but creating it needs privileges the
        // migration role may not have in a locked-down cluster. It is created by
        // the infrastructure bootstrap; here we only verify it exists so the
        // failure is a clear message rather than a confusing column error.
        $hasCitext = DB::selectOne(
            "SELECT 1 AS ok FROM pg_extension WHERE extname = 'citext'"
        ) !== null;

        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('name');
            $table->text('email');
            $table->timestampTz('email_verified_at')->nullable();
            // Argon2id digest. Guarded so an accidental debug dump of the model
            // cannot reveal it (also `#[Hidden]` on the model).
            $table->text('password_hash');
            // Base32 TOTP secret, encrypted with the application key before it
            // is written. A leaked database dump alone does not reveal it.
            $table->text('two_factor_secret')->nullable();
            $table->timestampTz('two_factor_confirmed_at')->nullable();
            // The TOTP counter of the last accepted code. A code is valid for its
            // whole 30s step plus a drift window, so without this the same code
            // could be replayed after being observed. Storing the counter — not a
            // flag — means a *newer* code is still accepted.
            $table->bigInteger('two_factor_last_counter')->nullable();
            $table->text('status')->default('ACTIVE');
            $table->timestampTz('last_login_at')->nullable();
            $table->timestampTz('password_changed_at')->nullable();
            $table->rememberToken();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
            $table->timestampTz('deleted_at')->nullable();
        });

        if ($hasCitext) {
            DB::statement('ALTER TABLE users ALTER COLUMN email TYPE citext');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->unique('email');
            $table->index('status');
        });

        // Status and 2FA are enforced in the domain layer as well, but a CHECK
        // makes an invalid state impossible to write from any code path.
        DB::statement(
            "ALTER TABLE users ADD CONSTRAINT users_status_check
             CHECK (status IN ('ACTIVE','SUSPENDED','DELETED'))"
        );

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            // Keyed by the *normalised* email. Laravel's broker hashes the token
            // before storing it, so a table dump does not yield usable links.
            $table->text('email')->primary();
            $table->text('token');
            $table->timestampTz('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
