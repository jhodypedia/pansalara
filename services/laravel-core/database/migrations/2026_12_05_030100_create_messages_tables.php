<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Outbound and inbound messages, their status history, and their media.
 *
 * ## `messages.status` is a cache, `message_status_history` is the truth
 *
 * Every status change appends a row. The column on `messages` is the latest of
 * those, kept for list rendering and filtering. That split matters because a
 * status is evidence: "when did this become SENT, and on whose word" has to be
 * answerable after the fact, and a single overwritten column cannot answer it.
 *
 * ## The unique index on the engine message id is a correctness guard
 *
 * `(device_id, engine_message_id)` unique means an engine event delivered twice —
 * which is expected, events are at-least-once — cannot create a second message
 * row. Inbound messages are inserted with an `ON CONFLICT DO NOTHING` on that
 * index, which is what makes the inbound pipeline idempotent without a lookup
 * race.
 *
 * ## `UNKNOWN` is a real status
 *
 * A send whose outcome cannot be established is `UNKNOWN`, never `FAILED` and
 * never retried. It gets a `reconciliation_tasks` row so an operator can resolve
 * it with knowledge the platform does not have. Retrying an ambiguous send is how
 * a customer receives the same message twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->text('public_id')->unique();

            $table->uuid('device_id')->nullable();
            $table->uuid('contact_id')->nullable();
            $table->uuid('conversation_id')->nullable();
            $table->uuid('campaign_id')->nullable();
            $table->uuid('campaign_recipient_id')->nullable();

            $table->text('direction');
            $table->text('channel')->default('whatsapp');
            $table->text('type');
            $table->text('status')->default('QUEUED');

            $table->text('to_jid')->nullable();
            $table->text('from_jid')->nullable();

            // The recipient as the customer gave it, normalized to E.164. Kept
            // separately from `to_jid`, which only exists once the engine has
            // resolved a JID.
            $table->text('to_phone_e164')->nullable();

            $table->text('body_text')->nullable();

            // Normalized content: type plus the non-blob fields (caption, filename,
            // coordinates). Media bytes live in object storage; this holds the
            // reference. Never a base64 blob — that is what `message_media` is for.
            $table->jsonb('payload')->default('{}');

            $table->text('error_code')->nullable();
            $table->text('error_message')->nullable();

            // Distinguishes "we know it failed" from "we sent it and do not know".
            // A retry is only safe for the first.
            $table->text('failure_class')->nullable();

            $table->timestampTz('queued_at')->default(DB::raw('now()'));
            $table->timestampTz('processing_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('failed_at')->nullable();

            $table->text('correlation_id')->nullable();

            // The engine command id this message was dispatched under. Unique so a
            // replay of the same intent cannot enqueue twice.
            $table->text('command_id')->nullable()->unique();

            // The latest provider-side id, cached from the attempt for list and
            // detail rendering. The authoritative copy is on `dispatch_attempts`.
            $table->text('engine_message_id')->nullable();

            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('updated_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            // SET NULL, not CASCADE: deleting a device must not delete the record
            // of what was sent through it. The history outlives the device.
            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->nullOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->nullOnDelete();

            // NULL for an attempt that never got an outcome.
            $table->unique(['device_id', 'engine_message_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE messages
              ADD CONSTRAINT messages_direction_check
              CHECK (direction IN ('OUT','IN'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE messages
              ADD CONSTRAINT messages_status_check
              CHECK (status IN ('QUEUED','PROCESSING','SENT','DELIVERED','READ','FAILED','SKIPPED','CANCELLED','UNKNOWN'))
        SQL);

        // A SENT message must have a send time, and a FAILED one a failure time.
        // Enforcing this in the database means a code path that forgets to stamp
        // it fails loudly instead of producing a row whose UI cannot render a
        // timeline.
        DB::statement(<<<'SQL'
            ALTER TABLE messages
              ADD CONSTRAINT messages_status_timestamps_check
              CHECK (
                (status <> 'SENT' OR sent_at IS NOT NULL)
                AND (status <> 'DELIVERED' OR delivered_at IS NOT NULL)
                AND (status <> 'READ' OR read_at IS NOT NULL)
                AND (status <> 'FAILED' OR failed_at IS NOT NULL)
              )
        SQL);

        DB::statement(
            'CREATE INDEX messages_tenant_created_idx ON messages (tenant_id, created_at DESC)'
        );
        DB::statement(
            'CREATE INDEX messages_tenant_status_idx ON messages (tenant_id, status)'
        );
        DB::statement(
            'CREATE INDEX messages_device_created_idx ON messages (device_id, created_at DESC)'
        );
        // The inbox threads by counterparty; this is its access path.
        DB::statement(
            'CREATE INDEX messages_conversation_idx ON messages (conversation_id, created_at DESC) WHERE conversation_id IS NOT NULL'
        );
        // Inbound lookup: "do I already have this engine message?" is the hot path
        // for duplicate suppression.
        DB::statement(
            'CREATE INDEX messages_engine_id_idx ON messages (engine_message_id) WHERE engine_message_id IS NOT NULL'
        );

        Schema::create('message_status_history', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('message_id');

            $table->text('status');

            // engine_event | reconciler | operator | system
            $table->text('source');

            // The engine event that caused this row, when there was one. Unique
            // when present, so a redelivered event cannot append a duplicate
            // history row — the whole pipeline is at-least-once.
            //
            // `text`, not `uuid`: the engine generates its event ids and is not
            // required to use this platform's uuid format. Declaring it `uuid`
            // would reject a perfectly good event id with `invalid input syntax for
            // type uuid`, turning an ordinary delivery into a 500.
            $table->text('event_id')->nullable();

            $table->jsonb('detail')->default('{}');
            $table->timestampTz('occurred_at')->default(DB::raw('now()'));

            $table->foreign('message_id')->references('id')->on('messages')->cascadeOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE message_status_history
              ADD CONSTRAINT message_status_history_status_check
              CHECK (status IN ('QUEUED','PROCESSING','SENT','DELIVERED','READ','FAILED','SKIPPED','CANCELLED','UNKNOWN'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE message_status_history
              ADD CONSTRAINT message_status_history_source_check
              CHECK (source IN ('engine_event','reconciler','operator','system'))
        SQL);

        DB::statement(
            'CREATE UNIQUE INDEX status_history_event_uq ON message_status_history (event_id) WHERE event_id IS NOT NULL'
        );
        DB::statement(
            'CREATE INDEX status_history_message_idx ON message_status_history (message_id, occurred_at)'
        );

        Schema::create('message_media', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('message_id');

            $table->text('bucket');
            $table->text('object_key');
            $table->text('mime');
            $table->bigInteger('bytes');

            // The digest of the stored bytes, used both for integrity and for
            // deduplication: the same file sent by 500 recipients is stored once
            // and referenced 500 times.
            //
            // Stored as lowercase hex in `text`, not `bytea`. A `bytea` column is
            // the more natural type, but PDO's pgsql driver cannot bind arbitrary
            // binary safely — a digest containing `0x00` truncates and one that is
            // not valid UTF-8 raises `invalid byte sequence`. Hex is the encoding
            // every language's SHA-256 API produces anyway, and it is comparable
            // with `=` just as well.
            $table->char('sha256', 64);

            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->text('caption')->nullable();

            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('message_id')->references('id')->on('messages')->cascadeOnDelete();
        });

        DB::statement('CREATE INDEX message_media_message_idx ON message_media (message_id)');

        Schema::create('reconciliation_tasks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');

            $table->uuid('message_id')->nullable();
            $table->uuid('campaign_recipient_id')->nullable();
            $table->uuid('device_id');

            $table->text('engine_message_id')->nullable();

            // no_outcome | worker_died | ambiguous_error
            $table->text('reason');

            $table->text('status')->default('OPEN');

            $table->uuid('resolved_by')->nullable();
            $table->text('resolution_note')->nullable();

            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('resolved_at')->nullable();

            $table->foreign('message_id')->references('id')->on('messages')->nullOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE reconciliation_tasks
              ADD CONSTRAINT reconciliation_tasks_status_check
              CHECK (status IN ('OPEN','RESOLVED_SENT','RESOLVED_NOT_SENT','NOT_VERIFIABLE','OPERATOR_OVERRIDE'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE reconciliation_tasks
              ADD CONSTRAINT reconciliation_tasks_reason_check
              CHECK (reason IN ('no_outcome','worker_died','ambiguous_error'))
        SQL);

        DB::statement(
            "CREATE INDEX reconcile_open_idx ON reconciliation_tasks (tenant_id, status) WHERE status = 'OPEN'"
        );

        // One open task per message: an ambiguous send recorded twice is still one
        // thing for an operator to resolve.
        DB::statement(
            "CREATE UNIQUE INDEX reconcile_open_message_uq ON reconciliation_tasks (message_id) WHERE status = 'OPEN' AND message_id IS NOT NULL"
        );

        Schema::create('idempotency_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable();

            $table->text('idempotency_key');
            $table->text('endpoint');

            // sha256 of the request body, as lowercase hex — see the note on
            // `message_media.sha256` for why this is not `bytea`.
            //
            // A replay with the same key but a different body is a conflict, not a
            // replay: the client reused a key by mistake, and returning the first
            // response would silently drop the second request.
            $table->char('request_hash', 64);

            $table->smallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();

            $table->text('resource_type')->nullable();
            $table->uuid('resource_id')->nullable();

            $table->timestampTz('expires_at');
            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();

            $table->unique(['tenant_id', 'endpoint', 'idempotency_key']);
        });

        DB::statement('CREATE INDEX idem_expiry_idx ON idempotency_records (expires_at)');
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_records');
        Schema::dropIfExists('reconciliation_tasks');
        Schema::dropIfExists('message_media');
        Schema::dropIfExists('message_status_history');
        Schema::dropIfExists('messages');
    }
};
