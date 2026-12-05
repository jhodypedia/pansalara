<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security for the messaging tables.
 *
 * Same predicate as every other tenant-owned table: the active tenant, or an
 * audited platform bypass. The set here is the one that matters most — message
 * bodies are the single most sensitive thing the platform holds, and an
 * application-level `where` is exactly the kind of thing a future refactor drops.
 *
 * `idempotency_records.tenant_id` is nullable (a platform-level key), so that
 * table uses the widened predicate: its own tenant, a NULL tenant (platform
 * records nobody but the platform creates), or the bypass.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $tenantScoped = [
        'contacts',
        'contact_consents',
        'contact_suppressions',
        'messages',
        'message_status_history',
        'message_media',
        'reconciliation_tasks',
        'conversations',
        'conversation_notes',
        'dispatch_attempts',
    ];

    public function up(): void
    {
        foreach ($this->tenantScoped as $table) {
            $this->protect($table);
        }

        // Nullable tenant: a platform-level idempotency key is legitimate, so a
        // NULL row is readable here. It carries no tenant content — only a key and
        // a response body the platform itself produced.
        $this->protect('idempotency_records', allowNullTenant: true);
    }

    public function down(): void
    {
        foreach ([...$this->tenantScoped, 'idempotency_records'] as $table) {
            DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }

    private function protect(string $table, bool $allowNullTenant = false): void
    {
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

        $predicate = $allowNullTenant
            ? "current_setting('elena.platform_bypass', true) = 'on' OR tenant_id IS NULL OR tenant_id = nullif(current_setting('elena.tenant_id', true), '')::uuid"
            : "current_setting('elena.platform_bypass', true) = 'on' OR tenant_id = nullif(current_setting('elena.tenant_id', true), '')::uuid";

        DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
        DB::statement("CREATE POLICY {$table}_tenant_isolation ON {$table} USING ({$predicate})");
    }
};
