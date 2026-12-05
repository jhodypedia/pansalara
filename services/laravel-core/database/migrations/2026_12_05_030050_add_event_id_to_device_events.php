<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `whatsapp_device_events.event_id` — the engine's own event id.
 *
 * The feed is written from engine events, which are delivered at least once. The
 * table had no natural key for them, so a redelivery inserted a second row: the
 * device page showed the same disconnect twice, and a status event counted twice
 * in any future analytics.
 *
 * `event_id` is generated once per event by the engine and reused on redelivery,
 * so a unique index turns the duplicate into a no-op at the database. That is the
 * same reasoning as `message_status_history.event_id`, and it is why the column
 * is nullable: rows written by the platform itself (a status the API observed
 * directly) have no engine event behind them.
 *
 * The index is partial because the null rows — platform-originated events — are
 * the common case for a device that has not been connected yet, and a full unique
 * index would treat every one of them as a duplicate of every other.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE whatsapp_device_events ADD COLUMN event_id text');

        DB::statement(
            'CREATE UNIQUE INDEX device_events_event_id_key ON whatsapp_device_events (event_id) WHERE event_id IS NOT NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS device_events_event_id_key');
        DB::statement('ALTER TABLE whatsapp_device_events DROP COLUMN event_id');
    }
};
