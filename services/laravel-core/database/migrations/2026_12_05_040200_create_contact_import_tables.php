<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Audience imports.
 *
 * ## Why an import is a stored row rather than a request
 *
 * A 50,000-row spreadsheet takes longer than an HTTP request should live, and the
 * customer needs to review what was rejected *after* the upload rather than losing
 * it when the tab closes. So the upload creates a row, the parse writes its outcome
 * to that row, and the rejected rows are readable until the customer deletes the
 * import.
 *
 * ## Rejected rows are stored, not just counted
 *
 * "412 rows failed" is useless. The customer needs to know *which* rows and *why* —
 * a missing country code on line 88, a duplicate of line 12 — because the only way
 * they can act on it is to fix the sheet and re-upload. `rejected_rows` holds that,
 * bounded so one pathological file cannot fill the disk.
 *
 * ## Rows are matched by phone, not by email
 *
 * The platform sends to phone numbers. A sheet with two rows for one number is one
 * recipient, and the second row is reported as a duplicate rather than silently
 * merged — the customer typed it twice and should know.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->text('public_id')->unique();

            $table->text('filename');
            $table->text('mime_type');
            $table->bigInteger('size_bytes');

            // pending | parsing | completed | failed
            $table->text('status')->default('pending');

            // Column mapping the customer confirmed, or the auto-detected one.
            // Stored so a re-parse produces the same result and so the review screen
            // can explain what each column became.
            $table->jsonb('column_map')->default('{}');

            $table->integer('total_rows')->default(0);
            $table->integer('imported_rows')->default(0);
            $table->integer('duplicate_rows')->default(0);
            $table->integer('rejected_rows_count')->default(0);
            $table->integer('suppressed_rows')->default(0);

            // The first N rejections with row numbers and reasons. Bounded by the
            // service, not the schema, so the cap can change without a migration.
            $table->jsonb('rejected_rows')->default('[]');

            $table->text('failure_reason')->nullable();

            // Where the uploaded file lives, so a failed import can be retried
            // without asking the customer to find it again.
            $table->text('storage_path')->nullable();

            $table->uuid('created_by')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();

            $table->index(['tenant_id', 'created_at']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE contact_imports
              ADD CONSTRAINT contact_imports_status_check
              CHECK (status IN ('pending','parsing','completed','failed'))
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE contact_imports
              ADD CONSTRAINT contact_imports_counts_check
              CHECK (total_rows >= 0 AND imported_rows >= 0 AND duplicate_rows >= 0
                     AND rejected_rows_count >= 0 AND suppressed_rows >= 0)
        SQL);

        // Tags and groups: the two ways a customer segments an audience by hand.
        Schema::create('contact_tags', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('contact_id');
            $table->text('tag');

            $table->timestampTz('created_at')->default(DB::raw('now()'));

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();

            // One row per (contact, tag): tagging twice is not two tags.
            $table->unique(['contact_id', 'tag']);
            $table->index(['tenant_id', 'tag']);
        });

        // RLS on both tables. The import holds a customer's uploaded phone numbers,
        // which is the most sensitive row set in the product after message bodies.
        foreach (['contact_imports', 'contact_tags'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

            $predicate = "tenant_id = NULLIF(current_setting('elena.tenant_id', true), '')::uuid"
                ." OR current_setting('elena.platform_bypass', true) = 'on'";

            DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
            DB::statement("CREATE POLICY {$table}_tenant_isolation ON {$table} USING ({$predicate})");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_tags');
        Schema::dropIfExists('contact_imports');
    }
};
