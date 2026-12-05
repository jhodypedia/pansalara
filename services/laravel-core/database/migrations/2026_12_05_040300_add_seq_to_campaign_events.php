<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A monotonic sequence on the campaign event log.
 *
 * ## Why a sequence and not a timestamp
 *
 * The realtime feed needs an ordering that a client can use to detect a gap: "I
 * have `seq` 41, the next event is 43, so I missed one and must re-read". A
 * timestamp cannot do that. Two events written in the same millisecond are
 * indistinguishable, and the clock is not monotonic under an NTP correction, so a
 * later event can carry an earlier instant.
 *
 * `bigserial` is assigned by the database at insert time, monotonically, and is
 * unique. It is dense enough to be useful and never reused.
 *
 * ## Why the log, not the campaign
 *
 * Progress is derived from `campaign_recipients`, which is the base table. The event
 * log is the durable record of *when* those progress points were observed, and the
 * sequence orders those observations. A client that reconnects replays events after
 * its last `seq` and then reads the current statistics — the two agree because both
 * are computed from the same rows.
 *
 * The column is added rather than declared in the create migration because the
 * campaign migration had already been applied to the development database.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE campaign_events ADD COLUMN seq bigserial');

        // The realtime catch-up query is "everything for this campaign after seq N",
        // so the index is on the pair in that order.
        DB::statement('CREATE UNIQUE INDEX campaign_events_seq_uq ON campaign_events (seq)');
        DB::statement('CREATE INDEX campaign_events_campaign_seq_idx ON campaign_events (campaign_id, seq)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS campaign_events_campaign_seq_idx');
        DB::statement('DROP INDEX IF EXISTS campaign_events_seq_uq');

        Schema::table('campaign_events', function (Blueprint $table): void {
            $table->dropColumn('seq');
        });
    }
};
