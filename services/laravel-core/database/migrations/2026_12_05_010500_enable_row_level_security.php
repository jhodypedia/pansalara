<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Row-level security — the second of the three isolation layers.
 *
 * Every tenant-owned table gets `ENABLE` + `FORCE ROW LEVEL SECURITY`. `FORCE`
 * matters: without it the table *owner* bypasses its own policies, and the
 * application connects as the owner, so RLS would silently do nothing. This was
 * verified against PostgreSQL 16 before the policy was written.
 *
 * The predicate reads three session GUCs, all set by the application per
 * request and never from client input:
 *
 *   elena.tenant_id        the tenant this request is acting in
 *   elena.user_id          the authenticated user (for membership discovery)
 *   elena.platform_bypass  'on' only for an audited platform-staff read
 *
 * A missing GUC yields NULL, the comparison yields NULL, and the row is filtered
 * out — the policy fails *closed*. A request that never established a tenant sees
 * nothing rather than everything.
 *
 * ## Why a bypass GUC rather than "just clear the tenant id"
 *
 * Clearing `elena.tenant_id` does **not** open the table; it makes every row
 * invisible, because `tenant_id = NULL` is never true. That is the correct
 * fail-closed behaviour, and it means platform staff would silently read an empty
 * list — a wrong answer that looks like "no data" instead of an error.
 *
 * So cross-tenant access needs an affirmative marker. `elena.platform_bypass` is
 * set only by `PlatformController`, only after `EnsurePlatformPermission` has
 * authorised the caller, and every such read writes an audit row. It is cleared
 * in a `finally`, so a warm worker cannot carry it into the next request.
 *
 * This does not defend against a compromised application process — nothing at the
 * SQL layer can. What it defends against is an application *bug*: a forgotten
 * `where`, a new query on a model without the scope, a raw query built by hand.
 * Those all still fail closed unless that code explicitly raised the bypass.
 */
return new class extends Migration
{
    /**
     * Tables filtered purely by the active tenant.
     *
     * @var list<string>
     */
    private array $tenantScoped = [
        'subscriptions',
        'notifications',
    ];

    /**
     * Tables where a NULL `tenant_id` means "platform-level row", not "no
     * tenant". A platform grant must remain readable from inside a tenant context;
     * a row belonging to *another* tenant must not.
     *
     * This is a deliberate widening: these rows carry no tenant content, only
     * catalogue metadata (role names, grant links).
     *
     * @var list<string>
     */
    private array $tenantOrPlatform = [
        'roles',
        'model_has_roles',
        'model_has_permissions',
    ];

    public function up(): void
    {
        /*
        | `tenants` first, because every other table's policy is written in terms
        | of a tenant a caller is entitled to.
        |
        | Two rules, deliberately separate:
        |
        |  - **Read**: a tenant row is visible if it is the active tenant, or if
        |    the caller has a membership in it. The membership clause is what makes
        |    tenant resolution possible at all: the resolver runs *before* a tenant
        |    is active, so it can only rely on the user GUC.
        |  - **Write**: a tenant row may be created by an authenticated user (that
        |    is self-serve signup — no membership exists yet at insert time), but
        |    may only be updated or deleted from inside that tenant, or under an
        |    audited platform bypass.
        |
        | Collapsing these into one `FOR ALL` policy would either make signup
        | impossible or let any authenticated user rewrite any workspace. Postgres
        | combines permissive policies with OR, so both exist.
        */
        $this->enable('tenants');
        $this->policySelect('tenants', $this->memberOfTenant());
        $this->policyWrite('tenants', $this->ownsActiveTenant(), sprintf(
            '%s OR %s IS NOT NULL',
            $this->platformBypass(),
            $this->sessionUuid('elena.user_id'),
        ));

        foreach ($this->tenantScoped as $table) {
            $this->enable($table);
            $this->policy($table, $this->allowed());
        }

        foreach ($this->tenantOrPlatform as $table) {
            $this->enable($table);
            $this->policy($table, 'tenant_id IS NULL OR '.$this->allowed());
        }

        // Membership is the bootstrap table: to know which tenant a request is
        // for, the application must first read the caller's memberships. Pure
        // tenant scoping would deadlock that lookup, so a user may always see
        // their *own* membership rows — and only their own. Once a tenant is
        // active the whole tenant's member list is visible, which is what team
        // management needs.
        $this->enable('tenant_members');
        $this->policy('tenant_members', sprintf(
            '%s OR user_id = %s',
            $this->allowed(),
            $this->sessionUuid('elena.user_id'),
        ));

        // Audit rows: readable inside the tenant they describe, or by an audited
        // platform read. A tenant session can never see another tenant's trail.
        $this->enable('audit_logs');
        $this->policy('audit_logs', $this->allowed());
    }

    public function down(): void
    {
        $tables = array_merge(
            $this->tenantScoped,
            $this->tenantOrPlatform,
            ['tenants', 'tenant_members', 'audit_logs'],
        );

        foreach ($tables as $table) {
            foreach (['tenant_isolation', 'tenant_read', 'tenant_write'] as $suffix) {
                DB::statement("DROP POLICY IF EXISTS {$table}_{$suffix} ON {$table}");
            }
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }

    private function enable(string $table): void
    {
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
    }

    private function policy(string $table, string $using): void
    {
        // `USING` governs what is visible and updatable; the implicit WITH CHECK
        // for INSERT uses the same expression, so a row for another tenant cannot
        // be written even if the application forgot to set the column.
        DB::statement("DROP POLICY IF EXISTS {$table}_tenant_isolation ON {$table}");
        DB::statement("CREATE POLICY {$table}_tenant_isolation ON {$table} USING ({$using})");
    }

    /**
     * A read-only policy.
     *
     * Needed where reading and writing legitimately differ: `tenants` must be
     * readable through a membership, but writable only from inside the tenant (or
     * under bypass), and a single `FOR ALL` policy cannot express that.
     */
    private function policySelect(string $table, string $using): void
    {
        DB::statement("DROP POLICY IF EXISTS {$table}_tenant_read ON {$table}");
        DB::statement("CREATE POLICY {$table}_tenant_read ON {$table} FOR SELECT USING ({$using})");
    }

    /**
     * A write policy, covering `INSERT`, `UPDATE` and `DELETE`.
     *
     * Split into `WITH CHECK` (what a row may become) and `USING` (what may be
     * touched) because they are genuinely different questions for a tenant: an
     * insert may name a tenant the caller is only now joining, while an update
     * must already be visible to them.
     */
    private function policyWrite(string $table, string $using, string $withCheck): void
    {
        DB::statement("DROP POLICY IF EXISTS {$table}_tenant_write ON {$table}");
        DB::statement(sprintf(
            'CREATE POLICY %s_tenant_write ON %s FOR ALL USING (%s) WITH CHECK (%s)',
            $table,
            $table,
            $using,
            $withCheck,
        ));
    }

    /**
     * "The tenant whose `id` is active, or one the caller is a member of."
     *
     * `tenants` has no `tenant_id` column — its primary key *is* the tenant — so
     * this cannot reuse `allowed()`, which compares `tenant_id`.
     *
     * The membership subquery runs against the RLS-protected `tenant_members`
     * table. That is safe and intentional: its policy admits the caller's own rows
     * via `elena.user_id`, so the subquery sees exactly the memberships it is
     * entitled to and no more. It terminates because the inner policy reads only
     * the GUC, never `tenants`.
     */
    private function memberOfTenant(): string
    {
        return sprintf(
            '(%s OR tenants.id = %s OR EXISTS (SELECT 1 FROM tenant_members m WHERE m.tenant_id = tenants.id AND m.user_id = %s))',
            $this->platformBypass(),
            $this->sessionUuid('elena.tenant_id'),
            $this->sessionUuid('elena.user_id'),
        );
    }

    /**
     * "The tenant this request is acting in, or a bypassed platform write."
     *
     * Used for the update/delete half of the `tenants` policy. A user may create a
     * workspace (there is no membership yet, so no tenant to compare against), but
     * may only change or remove one from inside it.
     */
    private function ownsActiveTenant(): string
    {
        return sprintf(
            '(%s OR tenants.id = %s)',
            $this->platformBypass(),
            $this->sessionUuid('elena.tenant_id'),
        );
    }

    /**
     * "Rows this session is allowed to see": the active tenant's, or everything
     * when an audited platform read has raised the bypass.
     */
    private function allowed(): string
    {
        return sprintf(
            '(%s OR tenant_id = %s)',
            $this->platformBypass(),
            $this->sessionUuid('elena.tenant_id'),
        );
    }

    /**
     * True only when `elena.platform_bypass` is exactly `'on'`.
     *
     * `current_setting(..., true)` returns NULL when unset and `''` after a
     * cleared pooled connection, so an equality test against `'on'` is false in
     * both cases — no cast is involved that could raise.
     */
    private function platformBypass(): string
    {
        return "current_setting('elena.platform_bypass', true) = 'on'";
    }

    /**
     * A session GUC read as a uuid, or NULL when unset/empty.
     *
     * `nullif(…, '')` matters: an explicit empty string (a pooled connection that
     * was reset) would otherwise raise on the cast, turning "no tenant" into a 500
     * instead of an empty result set.
     */
    private function sessionUuid(string $setting): string
    {
        return "nullif(current_setting('{$setting}', true), '')::uuid";
    }
};
