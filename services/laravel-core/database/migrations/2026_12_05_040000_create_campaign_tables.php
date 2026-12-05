<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns, their per-device lanes, runs and recipient units.
 *
 * ## Delay lives on the lane, never on the campaign
 *
 * `campaign_devices` is the authoritative home of the interval, the quota and the
 * quiet-hour windows — per device, because a device is the unit that actually
 * sends. A campaign that used two devices at different cadences stores that fact
 * here and nowhere else. Reading a delay from the campaign, a tenant default or
 * "whatever device answered first" is the bug this schema exists to prevent.
 *
 * ## A recipient is assigned to exactly one device, once
 *
 * `campaign_recipients.device_id` is fixed at materialization and is NOT NULL.
 * That single decision buys three things: no person can appear in two lanes (so
 * no double-send), the duration estimate is computable per lane, and a restart
 * re-derives the same assignment instead of re-shuffling who goes where.
 *
 * ## Duplicate dispatch is structurally impossible
 *
 * Three constraints in combination, not an application check:
 *
 *   `UNIQUE (campaign_run_id, phone_e164)`        one recipient row per number
 *   `UNIQUE (campaign_recipient_id, attempt_number)` one attempt per slot
 *   `lane_one_active_per_device_uq`               one lane per device at a time
 *
 * The last is partial and covers the four "live" lane statuses, which is what
 * makes "a device is never driven by two campaigns" a database fact rather than a
 * convention that a future code path can forget.
 *
 * ## `campaign_statistics` is a cache
 *
 * It is a `GROUP BY` over `campaign_recipients` that happens to be stored. Nothing
 * increments it blindly; the reconciler recomputes it. If it ever disagrees with
 * the base table, the base table is right — which is what makes a progress bar
 * trustworthy after a duplicated event.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->campaigns();
        $this->campaignDevices();
        $this->campaignRuns();
        $this->campaignRecipients();
        $this->campaignRecipientAttempts();
        $this->deviceQueueState();
        $this->campaignSchedules();
        $this->campaignEvents();
        $this->campaignStatistics();
    }

    public function down(): void
    {
        foreach ([
            'campaign_statistics',
            'campaign_events',
            'campaign_schedules',
            'device_queue_state',
            'campaign_recipient_attempts',
            'campaign_recipients',
            'campaign_runs',
            'campaign_devices',
            'campaigns',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function campaigns(): void
    {
        Schema::create('campaigns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->text('public_id')->unique();

            $table->text('name');
            $table->text('description')->nullable();

            // Free-form labels the customer chooses. Not used for scheduling.
            $table->jsonb('tags')->default('[]');
            $table->text('category')->nullable();

            // DRAFT -> SCHEDULED -> PREPARING -> QUEUED -> RUNNING -> (PAUSING) ->
            // PAUSED -> COMPLETED | CANCELLED | FAILED. Enumerated in a CHECK below
            // so an unknown state cannot be written by a typo.
            $table->text('status')->default('DRAFT');

            $table->text('message_type');

            // The template as it was when the campaign was written. A run snapshots
            // this, so editing a campaign does not rewrite what an in-flight run is
            // sending.
            $table->jsonb('message_body');

            // What the audience was — a segment definition, a group id, an import
            // reference. Resolved into recipient rows at materialization; kept
            // afterwards so a completed campaign can explain where its audience came
            // from.
            $table->jsonb('audience_def');
            $table->jsonb('exclusion_def')->default('{}');

            $table->smallInteger('max_attempts')->default(3);
            $table->timestampTz('expires_at')->nullable();

            // Archived campaigns are still listed by an explicit filter and still
            // readable; they just do not clutter the default view.
            $table->timestampTz('archived_at')->nullable();

            $table->uuid('created_by')->nullable();
            $table->timestampsTz();
            $table->timestampTz('deleted_at')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaigns
              ADD CONSTRAINT campaigns_status_check
              CHECK (status IN ('DRAFT','SCHEDULED','PREPARING','QUEUED','RUNNING',
                                'PAUSING','PAUSED','COMPLETED','CANCELLED','FAILED'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaigns
              ADD CONSTRAINT campaigns_max_attempts_check
              CHECK (max_attempts BETWEEN 1 AND 10)
        SQL);

        DB::statement(
            'CREATE INDEX campaigns_tenant_status_idx ON campaigns (tenant_id, status, created_at DESC)'
        );

        // The public list is ordered by recency and almost always filtered by
        // deletion state, so the index carries that predicate.
        DB::statement(
            'CREATE INDEX campaigns_tenant_live_idx ON campaigns (tenant_id, created_at DESC) WHERE deleted_at IS NULL'
        );
    }

    private function campaignDevices(): void
    {
        Schema::create('campaign_devices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_id');
            $table->uuid('device_id');

            // FIXED | RANGE. Stored always in milliseconds; the UI unit is
            // presentation only, which is what keeps unit-mix bugs out of the
            // scheduler.
            $table->text('delay_mode')->default('FIXED');
            $table->integer('delay_min_ms');
            $table->integer('delay_max_ms');
            $table->integer('delay_default_ms');

            // 1 is the only value the current scheduler acts on; the column exists
            // because >1 is a documented opt-in and the estimate must know about
            // it.
            $table->smallInteger('concurrency')->default(1);

            $table->integer('daily_quota');

            // [{days:[1..7], from:"21:00", to:"08:00", tz:"Asia/Jakarta"}]
            $table->jsonb('quiet_hours')->default('[]');

            // Filled at materialization so the UI can show the split without
            // counting recipient rows on every render.
            $table->integer('recipient_count')->default(0);

            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('campaign_id')->references('id')->on('campaigns')->cascadeOnDelete();
            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->cascadeOnDelete();

            $table->unique(['campaign_id', 'device_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_devices
              ADD CONSTRAINT campaign_devices_delay_mode_check
              CHECK (delay_mode IN ('FIXED','RANGE'))
        SQL);

        // FIXED means exactly one interval. Storing min != max with mode FIXED
        // would leave the sampler with an impossible instruction.
        DB::statement(<<<'SQL'
            ALTER TABLE campaign_devices
              ADD CONSTRAINT campaign_devices_fixed_matches_range_check
              CHECK (delay_mode <> 'FIXED' OR delay_min_ms = delay_max_ms)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_devices
              ADD CONSTRAINT campaign_devices_delay_bounds_check
              CHECK (delay_min_ms >= 0 AND delay_max_ms >= delay_min_ms AND delay_default_ms >= 0)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_devices
              ADD CONSTRAINT campaign_devices_concurrency_check
              CHECK (concurrency BETWEEN 1 AND 10)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_devices
              ADD CONSTRAINT campaign_devices_daily_quota_check
              CHECK (daily_quota > 0)
        SQL);
    }

    private function campaignRuns(): void
    {
        Schema::create('campaign_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_id');
            $table->integer('run_number');

            // PREPARING -> QUEUED -> RUNNING -> (PAUSING) -> PAUSED -> COMPLETED |
            // CANCELLED | FAILED. A run is one execution; a campaign may have many.
            $table->text('status')->default('PREPARING');

            $table->timestampTz('scheduled_start_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('paused_at')->nullable();
            $table->timestampTz('resumed_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();

            // Advisory only. The estimator produces it; nothing reads it to decide
            // when to send, because an estimate is not a schedule.
            $table->timestampTz('estimated_end_at')->nullable();

            $table->integer('total_recipients')->default(0);
            $table->integer('eligible_recipients')->default(0);

            // Correlates every log line, attempt and event belonging to this run.
            $table->text('correlation_id');

            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('campaign_id')->references('id')->on('campaigns')->cascadeOnDelete();
            $table->unique(['campaign_id', 'run_number']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_runs
              ADD CONSTRAINT campaign_runs_status_check
              CHECK (status IN ('PREPARING','QUEUED','RUNNING','PAUSING','PAUSED',
                                'COMPLETED','CANCELLED','FAILED'))
        SQL);

        // The scheduler's candidate query and the dashboard both want "live runs
        // for this tenant"; a partial index keeps that cheap as history grows.
        DB::statement(<<<'SQL'
            CREATE INDEX runs_status_idx ON campaign_runs (status)
             WHERE status IN ('QUEUED','RUNNING','PAUSED')
        SQL);

        DB::statement(
            'CREATE INDEX runs_tenant_idx ON campaign_runs (tenant_id, created_at DESC)'
        );
    }

    private function campaignRecipients(): void
    {
        Schema::create('campaign_recipients', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_run_id');
            $table->uuid('campaign_id');
            $table->uuid('contact_id')->nullable();

            // Fixed at materialization. This is what makes a recipient belong to
            // exactly one lane.
            $table->uuid('device_id');

            $table->text('phone_e164');

            // Deterministic order within the lane, assigned at materialization. The
            // UI's "who is next" and the claim query both read it.
            $table->integer('position');

            $table->text('status')->default('QUEUED');

            $table->smallInteger('attempt_count')->default(0);
            $table->smallInteger('max_attempts')->default(3);

            // The claim handshake. A worker sets these when it takes the recipient;
            // the reconciler uses the token to find rows a dead worker never
            // released.
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('claimed_at')->nullable();

            // When a retry becomes eligible. NULL for a fresh recipient.
            $table->timestampTz('retry_ready_at')->nullable();

            $table->timestampTz('last_attempt_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('read_at')->nullable();

            $table->text('failure_class')->nullable();
            $table->text('failure_reason')->nullable();

            $table->text('provider_message_id')->nullable();

            // The outbound message row, once one exists. SET NULL on delete so a
            // recipient survives message retention pruning.
            $table->uuid('message_id')->nullable();

            // The body with personalization resolved, frozen at send time. Without
            // this, editing a contact's name would rewrite history.
            $table->jsonb('rendered_body')->nullable();

            $table->timestampsTz();

            $table->foreign('campaign_run_id')->references('id')->on('campaign_runs')->cascadeOnDelete();
            $table->foreign('device_id')->references('id')->on('whatsapp_devices');
            $table->foreign('contact_id')->references('id')->on('contacts')->nullOnDelete();
            $table->foreign('message_id')->references('id')->on('messages')->nullOnDelete();

            // No duplicate recipients in a run, and a stable lane order.
            $table->unique(['campaign_run_id', 'phone_e164']);
            $table->unique(['campaign_run_id', 'device_id', 'position']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipients
              ADD CONSTRAINT campaign_recipients_status_check
              CHECK (status IN ('QUEUED','PROCESSING','RETRY_READY','SENT','DELIVERED',
                                'READ','FAILED','SKIPPED','CANCELLED','UNKNOWN'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipients
              ADD CONSTRAINT campaign_recipients_failure_class_check
              CHECK (failure_class IS NULL OR failure_class IN ('PRE_TRANSMISSION',
                    'TRANSMISSION_REJECTED','TRANSMISSION_FAILED','AMBIGUOUS','PERMANENT'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipients
              ADD CONSTRAINT campaign_recipients_position_check CHECK (position >= 0)
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipients
              ADD CONSTRAINT campaign_recipients_attempts_check
              CHECK (attempt_count >= 0 AND max_attempts BETWEEN 1 AND 10)
        SQL);

        // The claim query's exact shape: one lane, the two claimable statuses, in
        // position order.
        DB::statement(<<<'SQL'
            CREATE INDEX recipients_claim_idx
              ON campaign_recipients (campaign_run_id, device_id, status, position)
             WHERE status IN ('QUEUED','RETRY_READY')
        SQL);

        DB::statement(
            'CREATE INDEX recipients_status_idx ON campaign_recipients (campaign_run_id, status)'
        );

        // Statistics recompute groups by status per run; this covers it.
        DB::statement(
            'CREATE INDEX recipients_run_status_idx ON campaign_recipients (campaign_run_id, status, completed_at)'
        );
    }

    private function campaignRecipientAttempts(): void
    {
        Schema::create('campaign_recipient_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_run_id');
            $table->uuid('campaign_recipient_id');
            $table->uuid('device_id');

            $table->smallInteger('attempt_number');

            $table->text('status')->default('DISPATCHING');

            // The delay that preceded this attempt. Persisted rather than
            // recomputed, because the PRNG sample must not be re-drawn on recovery.
            $table->integer('interval_applied_ms');

            // Planned and actual instants. `dispatch_at` is what the scheduler
            // decided; `dispatched_at` is when it happened.
            $table->timestampTz('dispatch_at');
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampTz('completed_at')->nullable();

            // Measured with a monotonic clock and converted to a duration before
            // persistence — never a subtraction of two wall clocks.
            $table->integer('duration_ms')->nullable();

            $table->text('engine_message_id')->nullable();
            $table->text('failure_class')->nullable();
            $table->text('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->text('correlation_id');

            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('campaign_recipient_id')
                ->references('id')->on('campaign_recipients')->cascadeOnDelete();

            // The structural duplicate-dispatch guard.
            $table->unique(['campaign_recipient_id', 'attempt_number']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipient_attempts
              ADD CONSTRAINT campaign_attempts_status_check
              CHECK (status IN ('DISPATCHING','DISPATCHED','COMPLETED','FAILED',
                                'UNKNOWN','CANCELLED'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipient_attempts
              ADD CONSTRAINT campaign_attempts_failure_class_check
              CHECK (failure_class IS NULL OR failure_class IN ('PRE_TRANSMISSION',
                    'TRANSMISSION_REJECTED','TRANSMISSION_FAILED','AMBIGUOUS','PERMANENT'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_recipient_attempts
              ADD CONSTRAINT campaign_attempts_number_check CHECK (attempt_number >= 1)
        SQL);

        DB::statement(
            'CREATE INDEX attempts_run_device_idx ON campaign_recipient_attempts (campaign_run_id, device_id, created_at DESC)'
        );

        // The reconciler's scan for attempts that never resolved.
        DB::statement(<<<'SQL'
            CREATE INDEX campaign_attempts_open_idx
              ON campaign_recipient_attempts (status, dispatch_at)
             WHERE status IN ('DISPATCHING','DISPATCHED')
        SQL);
    }

    private function deviceQueueState(): void
    {
        Schema::create('device_queue_state', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_run_id');
            $table->uuid('device_id');

            // QUEUED | RUNNING | PAUSED | PAUSED_DEVICE | PAUSED_ENGINE |
            // COMPLETED | CANCELLED.
            $table->text('status')->default('QUEUED');

            // Scheduling truth for this lane, all of it persisted so a restart
            // resumes exactly where it stopped.
            $table->uuid('cursor_recipient_id')->nullable();
            $table->timestampTz('last_completed_at')->nullable();
            $table->timestampTz('next_eligible_at')->default(DB::raw('now()'));

            $table->smallInteger('inflight_count')->default(0);

            $table->integer('attempts_today')->default(0);
            $table->date('quota_day')->nullable();

            $table->timestampTz('last_dispatch_at')->nullable();

            // For the UI's "currently sending to" line. Derived, never scheduling
            // input.
            $table->uuid('current_recipient_id')->nullable();

            // The lease. `lease_owner` is the worker identity; a lease that expires
            // is evidence the owner died, which is how the reconciler returns a
            // stalled lane to the pool.
            $table->text('lease_owner')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();

            $table->timestampsTz();

            $table->foreign('campaign_run_id')->references('id')->on('campaign_runs')->cascadeOnDelete();
            $table->foreign('device_id')->references('id')->on('whatsapp_devices')->cascadeOnDelete();

            $table->unique(['campaign_run_id', 'device_id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE device_queue_state
              ADD CONSTRAINT device_queue_state_status_check
              CHECK (status IN ('QUEUED','RUNNING','PAUSED','PAUSED_DEVICE',
                                'PAUSED_ENGINE','COMPLETED','CANCELLED'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE device_queue_state
              ADD CONSTRAINT device_queue_state_inflight_check CHECK (inflight_count >= 0)
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX lane_due_idx ON device_queue_state (next_eligible_at)
             WHERE status = 'RUNNING'
        SQL);

        // ARCHITECTURE §6.4 as a constraint: a device is never driven by two live
        // lanes. PAUSED counts as live on purpose — a paused lane still owns its
        // device's place in the queue, or a second campaign would jump ahead of it.
        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX lane_one_active_per_device_uq
              ON device_queue_state (device_id)
             WHERE status IN ('RUNNING','PAUSED','PAUSED_DEVICE','PAUSED_ENGINE')
        SQL);
    }

    private function campaignSchedules(): void
    {
        Schema::create('campaign_schedules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_id');

            $table->text('mode');
            $table->timestampTz('start_at')->nullable();
            $table->text('timezone');

            $table->jsonb('quiet_hours')->default('[]');

            // Windows the campaign is allowed to run inside. Empty means no
            // restriction beyond quiet hours.
            $table->jsonb('allowed_windows')->default('[]');

            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('campaign_id')->references('id')->on('campaigns')->cascadeOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_schedules
              ADD CONSTRAINT campaign_schedules_mode_check
              CHECK (mode IN ('IMMEDIATE','SCHEDULED'))
        SQL);

        // A scheduled campaign without a start time is not scheduled; it is
        // broken. Refusing the row is better than a campaign that never starts.
        DB::statement(<<<'SQL'
            ALTER TABLE campaign_schedules
              ADD CONSTRAINT campaign_schedules_start_check
              CHECK (mode <> 'SCHEDULED' OR start_at IS NOT NULL)
        SQL);

        DB::statement(
            'CREATE INDEX campaign_schedules_campaign_idx ON campaign_schedules (campaign_id)'
        );
    }

    private function campaignEvents(): void
    {
        Schema::create('campaign_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('campaign_id');
            $table->uuid('campaign_run_id')->nullable();

            $table->text('event_type');

            $table->text('actor_type')->default('system');
            $table->uuid('actor_id')->nullable();

            $table->jsonb('payload')->default('{}');
            $table->timestampTz('occurred_at')->default(DB::raw('now()'));

            $table->foreign('campaign_id')->references('id')->on('campaigns')->cascadeOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE campaign_events
              ADD CONSTRAINT campaign_events_actor_type_check
              CHECK (actor_type IN ('user','system','api'))
        SQL);

        DB::statement(
            'CREATE INDEX campaign_events_campaign_time_idx ON campaign_events (campaign_id, occurred_at DESC)'
        );

        DB::statement(
            'CREATE INDEX campaign_events_tenant_time_idx ON campaign_events (tenant_id, occurred_at DESC)'
        );
    }

    private function campaignStatistics(): void
    {
        Schema::create('campaign_statistics', function (Blueprint $table): void {
            $table->uuid('campaign_run_id')->primary();
            $table->uuid('tenant_id');

            foreach ([
                'total', 'eligible', 'queued', 'processing', 'attempted', 'sent',
                'delivered', 'read', 'failed', 'skipped', 'cancelled', 'unknown',
                'remaining',
            ] as $column) {
                $table->integer($column)->default(0);
            }

            $table->integer('avg_processing_ms')->nullable();
            $table->timestampTz('computed_at')->default(DB::raw('now()'));

            $table->foreign('campaign_run_id')->references('id')->on('campaign_runs')->cascadeOnDelete();
        });
    }
};
