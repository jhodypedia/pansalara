<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conversations and notes — the inbox.
 *
 * A conversation is the thread between one device and one counterparty. The
 * unique key `(tenant_id, device_id, remote_jid)` is what makes inbound handling
 * idempotent: an incoming message either finds its thread or creates it, and two
 * messages arriving at once cannot create two threads for the same person.
 *
 * `unread_count`, `last_message_at` and `last_message_preview` are derived from
 * `messages`. They are a cache, recomputed from the authoritative rows rather than
 * blindly incremented, for the same reason `campaign_statistics` is: a counter
 * incremented on every event drifts the first time an event is delivered twice,
 * and events are at-least-once by design.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('device_id');
            $table->uuid('contact_id')->nullable();

            // The counterparty's JID, e.g. `15551234567@s.whatsapp.net`. Part of
            // the uniqueness key, because that is what the engine actually gives
            // us — a number may resolve to a JID we did not predict.
            $table->text('remote_jid');

            $table->text('status')->default('OPEN');

            $table->uuid('assigned_to')->nullable();
            $table->uuid('assigned_team')->nullable();

            $table->integer('unread_count')->default(0);

            $table->timestampTz('last_message_at')->nullable();
            $table->text('last_message_preview')->nullable();

            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('updated_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->cascadeOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->nullOnDelete();
            $table->foreign('assigned_to')->references('id')->on('users')->nullOnDelete();

            $table->unique(['tenant_id', 'device_id', 'remote_jid']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE conversations
              ADD CONSTRAINT conversations_status_check
              CHECK (status IN ('OPEN','PENDING','RESOLVED'))
        SQL);

        DB::statement(
            'CREATE INDEX conversations_tenant_status_idx ON conversations (tenant_id, status, last_message_at DESC)'
        );

        DB::statement(
            "CREATE INDEX conversations_assignee_idx ON conversations (tenant_id, assigned_to) WHERE status <> 'RESOLVED'"
        );

        Schema::create('conversation_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('author_id');

            $table->text('body');

            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('conversation_id')->references('id')->on('conversations')->cascadeOnDelete();
            $table->foreign('author_id')->references('id')->on('users')->cascadeOnDelete();
        });

        DB::statement(
            'CREATE INDEX conversation_notes_conversation_idx ON conversation_notes (conversation_id, created_at DESC)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_notes');
        Schema::dropIfExists('conversations');
    }
};
