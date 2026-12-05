<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security for the device tables.
 *
 * Same shape as the Phase 3 policy: the active tenant, or an audited platform
 * bypass. All four tables are tenant-owned with a non-nullable `tenant_id`, so
 * they all use the plain `allowed()` predicate — there is no "platform row" case
 * here, and a NULL tenant is not a meaningful device.
 *
 * `whatsapp_device_events` has no foreign key on `tenant_id` (see the schema
 * migration), but it is still fully protected: RLS does not depend on a foreign
 * key, only on the column the policy compares.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $tables = [
        'whatsapp_devices',
        'whatsapp_sessions',
        'whatsapp_connections',
        'whatsapp_device_events',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            // Without FORCE the table owner bypasses its own policies, and the
            // application connects as the owner — RLS would silently do nothing.
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

            DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
            DB::statement(sprintf(
                'CREATE POLICY %s_tenant_isolation ON %s USING (%s OR tenant_id = %s)',
                $table,
                $table,
                "current_setting('elena.platform_bypass', true) = 'on'",
                "nullif(current_setting('elena.tenant_id', true), '')::uuid",
            ));
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }
};
