<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp devices, their sealed sessions, connection history, and event log.
 *
 * Four tables with deliberately different lifetimes:
 *
 *   whatsapp_devices      the device as a business object — rename it, quota it, delete it
 *   whatsapp_sessions     the *credentials*. Ciphertext only, cascade-deleted with the device
 *   whatsapp_connections  immutable connection-lifecycle log — the audit trail of a session
 *   whatsapp_device_events the per-device event feed the UI tails
 *
 * Every one is tenant-owned and gets row-level security in the follow-up migration.
 *
 * ## Session credentials are not stored as a key-value soup
 *
 * `whatsapp_sessions` has the shape DATABASE.md specifies (`key_type`/`key_id`/
 * `value_cipher`), but the engine does **not** populate it per key. The documented
 * Baileys auth store is a single SQLite file, and the engine seals that whole file
 * as one AES-256-GCM container. Writing individual keys into Postgres would mean
 * re-implementing the package's storage contract from its internals, which would
 * be an invented API. So the table exists for a future per-key backend and stays
 * **empty by design**; the sealed archive's metadata lives in
 * `whatsapp_devices.metadata.session` instead.
 *
 * That is recorded as a limitation rather than papered over with a row that
 * implies credentials live here when they do not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_devices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            // The id customers see (`dev_01J…`). Unique platform-wide, because it
            // is used in URLs and must not be ambiguous across tenants.
            $table->text('public_id')->unique();
            $table->text('name');

            // NULL until authentication succeeds, which is the only moment the
            // real number is known. Filling it in earlier would be a guess.
            $table->text('phone_e164')->nullable();

            // The engine-side handle. Opaque, not a credential: it grants nothing
            // without valid internal HMAC auth on the same request. Unique so two
            // devices can never be confused for one another at the engine.
            $table->text('engine_device_key')->unique();

            $table->text('status')->default('CREATED');
            $table->text('auth_state')->default('NONE');

            // Throttling defaults. `default_delay_ms` is the gap between messages
            // a campaign injects; 15s is deliberately slow — WhatsApp treats rapid
            // sends as a spam signal, and a ban costs the customer their number.
            $table->integer('default_delay_ms')->default(15000);
            $table->integer('daily_quota')->default(1000);

            $table->timestampTz('last_connected_at')->nullable();
            $table->timestampTz('last_disconnected_at')->nullable();
            $table->timestampTz('last_status_change_at')->default(DB::raw('now()'));

            $table->jsonb('metadata')->default('{}');

            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('updated_at')->default(DB::raw('now()'));
            $table->timestampTz('deleted_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        // Status vocabulary, constrained in the database and not only in PHP: a bad
        // value written by a migration, a console command, or a future service would
        // otherwise become an unrenderable device in the UI. Laravel's Blueprint has
        // no `check()`, so these are added as raw statements — the same thing the
        // query builder would emit, spelled out so the constraint names are ours and
        // can be dropped by name later.
        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_devices
              ADD CONSTRAINT devices_status_check
              CHECK (status IN ('CREATED','INITIALIZING','WAITING_FOR_QR','WAITING_FOR_PAIRING','CONNECTED','DISCONNECTED','RECONNECTING','AUTHENTICATION_FAILED','LOGGED_OUT','ERROR'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_devices
              ADD CONSTRAINT devices_auth_state_check
              CHECK (auth_state IN ('NONE','PENDING','AUTHENTICATED','EXPIRED','REVOKED'))
        SQL);

        DB::statement(
            'ALTER TABLE whatsapp_devices ADD CONSTRAINT devices_delay_check CHECK (default_delay_ms >= 0)'
        );

        DB::statement(
            'ALTER TABLE whatsapp_devices ADD CONSTRAINT devices_quota_check CHECK (daily_quota > 0)'
        );

        // Names are unique per tenant among live devices only. A plain unique
        // index would make "delete a device, create another with the same name"
        // fail forever, because the soft-deleted row still holds the name.
        DB::statement(
            'CREATE UNIQUE INDEX devices_tenant_name_uq ON whatsapp_devices (tenant_id, name) WHERE deleted_at IS NULL'
        );

        DB::statement(
            'CREATE INDEX devices_tenant_status_idx ON whatsapp_devices (tenant_id, status) WHERE deleted_at IS NULL'
        );

        // The engine looks a device up by its handle on every inbound event, so
        // this is a hot path and gets its own index rather than a table scan.
        DB::statement(
            'CREATE INDEX devices_engine_key_idx ON whatsapp_devices (engine_device_key) WHERE deleted_at IS NULL'
        );

        Schema::create('whatsapp_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('device_id');

            $table->text('key_type');
            $table->text('key_id');
            $table->binary('value_cipher');
            $table->smallInteger('key_version')->default(1);

            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('updated_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->cascadeOnDelete();

            $table->unique(['device_id', 'key_type', 'key_id']);
        });

        DB::statement('CREATE INDEX sessions_device_idx ON whatsapp_sessions (device_id)');

        Schema::create('whatsapp_connections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('device_id');

            // Both nullable on the first row: a device starts at CREATED, which is
            // not a transition *from* anything.
            $table->text('from_status')->nullable();
            $table->text('to_status');
            $table->text('reason')->nullable();
            // Documented engine status code (401 for loggedOut, etc.). Kept as the
            // raw number so an operator can correlate with the package's own docs
            // rather than a paraphrase we invented.
            $table->integer('status_code')->nullable();
            $table->text('correlation_id')->nullable();

            $table->timestampTz('occurred_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->cascadeOnDelete();
        });

        DB::statement(
            'CREATE INDEX connections_device_time_idx ON whatsapp_connections (device_id, occurred_at DESC)'
        );

        Schema::create('whatsapp_device_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('device_id');

            $table->text('event_type');
            // Never the QR payload. A QR code is a login credential for the
            // device's WhatsApp account for as long as it is valid; persisting it
            // would mean anyone with database read access could link the account.
            // Only `{ "expires_in_s": 60 }` is stored.
            $table->jsonb('payload')->default('{}');

            $table->timestampTz('occurred_at')->default(DB::raw('now()'));

            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->cascadeOnDelete();

            // Deliberately **no** foreign key on tenant_id here, unlike the other
            // three tables: this feed is pruned aggressively by age, and an event
            // must survive long enough to explain a failure even if the tenant row
            // is on its way out. The column stays for RLS.
        });

        DB::statement(
            'CREATE INDEX device_events_device_time_idx ON whatsapp_device_events (device_id, occurred_at DESC)'
        );

        // The UI tails one device's feed; the pruning job walks by age across all
        // devices. Two different access paths, two indexes.
        DB::statement(
            'CREATE INDEX device_events_occurred_idx ON whatsapp_device_events (occurred_at)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_device_events');
        Schema::dropIfExists('whatsapp_connections');
        Schema::dropIfExists('whatsapp_sessions');
        Schema::dropIfExists('whatsapp_devices');
    }
};
