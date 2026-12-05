<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security for the campaign tables.
 *
 * Same predicate as every other tenant-owned table: the active tenant, or an
 * audited platform bypass. The scheduler in Rust works under the bypass because
 * one pass spans many tenants; every Laravel path works under a tenant GUC.
 *
 * `campaign_statistics` is included even though it is a cache. A cache that leaks
 * another workspace's recipient counts is still a leak — it tells an attacker how
 * many people a competitor is messaging.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private array $tenantScoped = [
        'campaigns',
        'campaign_devices',
        'campaign_runs',
        'campaign_recipients',
        'campaign_recipient_attempts',
        'device_queue_state',
        'campaign_schedules',
        'campaign_events',
        'campaign_statistics',
    ];

    public function up(): void
    {
        foreach ($this->tenantScoped as $table) {
            $this->protect($table);
        }
    }

    public function down(): void
    {
        foreach ($this->tenantScoped as $table) {
            DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }

    private function protect(string $table): void
    {
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

        $predicate = "current_setting('elena.platform_bypass', true) = 'on'"
            ." OR tenant_id = nullif(current_setting('elena.tenant_id', true), '')::uuid";

        DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
        DB::statement("CREATE POLICY {$table}_tenant_isolation ON {$table} USING ({$predicate})");
    }
};
