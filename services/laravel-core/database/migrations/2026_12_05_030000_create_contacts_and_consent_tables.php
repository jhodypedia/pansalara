<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contacts, consent history, and the hard suppression list.
 *
 * Phase 5 needs only the part of this schema that the send path consults: a
 * message to a number that opted out, or that sits on a suppression list, must be
 * refused before it is queued. Tags, groups, segments and imports are Phase 6 and
 * are deliberately absent — adding empty tables now would suggest features that
 * do not exist.
 *
 * ## Consent is a history, not a flag
 *
 * `contacts.consent_status` is a cache of the latest `contact_consents` row. The
 * history is what an investigation needs ("when did they opt out, and what
 * evidence do we have?"), and it is also what makes the cache reconstructible.
 * The send gate reads the cache, which is why the cache must be derived in exactly
 * one place — `ConsentService`.
 *
 * ## Suppression outranks consent
 *
 * A suppression row is a hard block. An `OPTED_IN` contact with a suppression row
 * is not eligible. That ordering is deliberate: suppression exists precisely for
 * the case where recorded consent is wrong, a complaint, a hard bounce, a manual
 * block by an operator who knows something the database does not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->text('phone_e164');

            $table->text('name')->nullable();
            $table->text('first_name')->nullable();
            $table->text('company')->nullable();

            // Stored lowercased by the application. `citext` would be the
            // DATABASE.md shape, but it needs the extension, and an email is
            // never a lookup key here — only a display field — so the simpler
            // column with an application-side normaliser is honest.
            $table->text('email')->nullable();

            $table->jsonb('attributes')->default('{}');

            $table->text('consent_status')->default('UNKNOWN');
            $table->text('source')->nullable();

            // WhatsApp JID as the engine reported it, when known. A number can
            // resolve to a JID we did not predict, and inbound matching uses this
            // rather than re-deriving it.
            $table->text('wa_jid')->nullable();

            $table->timestampTz('last_interaction_at')->nullable();
            $table->timestampTz('created_at')->default(DB::raw('now()'));
            $table->timestampTz('updated_at')->default(DB::raw('now()'));
            $table->timestampTz('deleted_at')->nullable();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE contacts
              ADD CONSTRAINT contacts_consent_status_check
              CHECK (consent_status IN ('UNKNOWN','OPTED_IN','OPTED_OUT'))
        SQL);

        // A soft-deleted contact must not reserve its number forever; the same
        // partial-index pattern as device names.
        DB::statement(
            'CREATE UNIQUE INDEX contacts_tenant_phone_uq ON contacts (tenant_id, phone_e164) WHERE deleted_at IS NULL'
        );

        DB::statement(
            'CREATE INDEX contacts_tenant_created_idx ON contacts (tenant_id, created_at DESC) WHERE deleted_at IS NULL'
        );

        // Inbound message matching looks a contact up by JID before falling back
        // to the number.
        DB::statement(
            'CREATE INDEX contacts_tenant_jid_idx ON contacts (tenant_id, wa_jid) WHERE wa_jid IS NOT NULL'
        );

        Schema::create('contact_consents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('contact_id');

            $table->text('status');

            // Where the consent came from: a form, an import, an inbound keyword,
            // the API, or an admin action. Required, because "consent with no
            // provenance" is not auditably consent.
            $table->text('source');

            // Form URL, IP hash, import batch id, the message id that carried the
            // STOP keyword. Free-form because the evidence differs per source.
            $table->jsonb('evidence')->default('{}');

            $table->timestampTz('occurred_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE contact_consents
              ADD CONSTRAINT contact_consents_status_check
              CHECK (status IN ('OPTED_IN','OPTED_OUT'))
        SQL);

        DB::statement(
            'CREATE INDEX consents_contact_time_idx ON contact_consents (contact_id, occurred_at DESC)'
        );

        Schema::create('contact_suppressions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->text('phone_e164');

            // opted_out | bounced | manual | complaint
            $table->text('reason');
            $table->text('source')->nullable();

            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();

            $table->unique(['tenant_id', 'phone_e164']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE contact_suppressions
              ADD CONSTRAINT contact_suppressions_reason_check
              CHECK (reason IN ('opted_out','bounced','manual','complaint'))
        SQL);

        /*
        | The single eligibility predicate, as a view.
        |
        | Both the Phase 5 send gate and the Phase 6 preview/materializer read
        | this. Defining it once means a preview count and a materialized send
        | list cannot disagree — which is the failure mode that sends a message to
        | someone who opted out while the UI showed they were excluded.
        |
        | `security_invoker = true` is essential: without it the view runs as its
        | owner and would read every tenant's rows, bypassing RLS. PostgreSQL 15+
        | supports the option, and this project targets 16.
        */
        DB::statement(<<<'SQL'
            CREATE VIEW v_campaign_eligible_contacts
            WITH (security_invoker = true) AS
            SELECT c.*
              FROM contacts c
             WHERE c.deleted_at IS NULL
               AND c.consent_status <> 'OPTED_OUT'
               AND NOT EXISTS (
                 SELECT 1 FROM contact_suppressions s
                  WHERE s.tenant_id = c.tenant_id
                    AND s.phone_e164 = c.phone_e164
                    AND (s.expires_at IS NULL OR s.expires_at > now())
               )
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_campaign_eligible_contacts');
        Schema::dropIfExists('contact_suppressions');
        Schema::dropIfExists('contact_consents');
        Schema::dropIfExists('contacts');
    }
};
