<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Owns the database half of tenant isolation.
 *
 * Three layers must agree for isolation to hold, and this class is the only place
 * that moves the lowest one:
 *
 *   1. the resolver picks the tenant from the caller's memberships,
 *   2. the model layer adds `where tenant_id = …` (TenantContext),
 *   3. Postgres filters rows by `elena.tenant_id` (RLS).
 *
 * Concentrating (3) here matters because every GUC write is a `set_config` on a
 * pooled connection. A missed clear leaks one tenant into the next request on the
 * same worker; a missed set makes a query silently return nothing. Both failure
 * modes are invisible in a test that only checks happy paths, so there is exactly
 * one class that does it and a test that asserts each transition.
 *
 * ## Why `is_local = false`
 *
 * `SET LOCAL` is transaction-scoped, and most request queries do not run inside an
 * explicit transaction. Session scope is therefore the only thing that covers the
 * whole request. The cost is that clearing becomes the application's duty — which
 * is why every activation has a matching `clear()`, the middleware clears in a
 * `finally`, and `AppServiceProvider` re-clears on connection establishment.
 */
final class TenantSession
{
    public const SETTING_TENANT = 'elena.tenant_id';

    public const SETTING_USER = 'elena.user_id';

    public const SETTING_BYPASS = 'elena.platform_bypass';

    public function __construct(private readonly TenantContext $context) {}

    /**
     * Establishes the tenant and user for the rest of the unit of work.
     *
     * Also binds `TenantContext`, so the model layer and the database agree. Doing
     * both here is what prevents the "scope says A, RLS says B" class of bug where
     * an application-level filter and the database policy disagree about the
     * current tenant.
     */
    public function activate(Tenant $tenant, User $user): void
    {
        $this->context->set($tenant);

        if (! $this->enabled()) {
            return;
        }

        $this->set(self::SETTING_TENANT, $tenant->getKey());
        $this->set(self::SETTING_USER, (string) $user->getKey());
    }

    /**
     * Sets only the user GUC, leaving the tenant one unset.
     *
     * This is the bootstrap case: a user who has just registered has a membership
     * row to insert, but at that instant they have no *resolved* tenant. The
     * `tenant_members` policy allows a row whose `user_id` matches
     * `elena.user_id`, so writing the membership needs nothing more — and granting
     * more than that here would be a real widening of the policy for no reason.
     *
     * Does not touch `TenantContext`: no tenant is active yet.
     */
    public function focusUser(User $user): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->set(self::SETTING_USER, (string) $user->getKey());
    }

    /**
     * Clears every GUC this class owns, and the in-memory context with them.
     *
     * Clearing only the GUCs would leave `TenantContext` still holding the tenant,
     * so the model layer would keep adding `where tenant_id = …` after the request
     * that owned it had ended. On a warm worker that is a leak in the other
     * direction: the next unit of work would silently query the previous tenant's
     * rows. Both layers are cleared together for the same reason they are set
     * together.
     */
    public function clear(): void
    {
        $this->context->clear();

        if (! $this->enabled()) {
            return;
        }

        $this->set(self::SETTING_TENANT, '');
        $this->set(self::SETTING_USER, '');
        $this->set(self::SETTING_BYPASS, '');
    }

    /**
     * Runs a callback with cross-tenant reads permitted.
     *
     * The bypass is an affirmative marker, not the absence of a tenant id:
     * clearing `elena.tenant_id` makes `tenant_id = NULL` false for every row, so
     * the table reads as empty rather than open. A platform read that needs other
     * tenants' rows must raise this flag, which is why it can be audited and
     * grepped for.
     *
     * Both layers are moved together — the model scope as well as the GUC — and
     * both are restored in `finally`. Moving one without the other produces a
     * query the application believes is unrestricted but Postgres still filters,
     * or the reverse.
     *
     * Only `PlatformController` calls this, only after a platform permission check.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutIsolation(callable $callback): mixed
    {
        if (! $this->enabled()) {
            return $this->context->withoutEnforcement($callback);
        }

        // Save the previous values and restore *them*, not empty strings.
        // Restoring to empty would destroy the caller's active tenant: a platform
        // read followed by a tenant-scoped write in the same request would then hit
        // `new row violates row-level security policy`, and the failure would point
        // at the innocent later write rather than at this one.
        //
        // `TenantContext` is untouched — only enforcement is suspended, and that is
        // restored by `withoutEnforcement` itself — so the model layer still knows
        // which tenant was active when this returns.
        $previousTenant = $this->context->has() ? $this->context->id() : '';
        $previousBypass = $this->read(self::SETTING_BYPASS);

        $this->set(self::SETTING_TENANT, '');
        $this->set(self::SETTING_BYPASS, 'on');

        try {
            return $this->context->withoutEnforcement($callback);
        } finally {
            $this->set(self::SETTING_BYPASS, $previousBypass ?? '');
            $this->set(self::SETTING_TENANT, $previousTenant);
        }
    }

    /**
     * Runs a callback as the platform, outside any tenant.
     *
     * Needed by seeders, console commands and maintenance jobs: they create the
     * very first tenant, or reconcile rows across all of them, so there is no
     * membership to resolve and no user GUC to set. Without this, `db:seed` and
     * `migrate` with data would fail with
     * `new row violates row-level security policy` — correct at the SQL layer, but
     * it would leave the application uninstallable.
     *
     * This is deliberately *not* the same as `withoutIsolation()`: that one is for
     * an audited read on behalf of a platform operator and writes an audit row. A
     * seeder has no actor to blame and no request to attach to. Both are explicit,
     * so neither can happen by accident — neither is ever reached from a request
     * path.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function asSystem(callable $callback): mixed
    {
        if (! $this->enabled()) {
            return $this->context->withoutEnforcement($callback);
        }

        $this->set(self::SETTING_TENANT, '');
        $this->set(self::SETTING_USER, '');
        $this->set(self::SETTING_BYPASS, 'on');

        try {
            return $this->context->withoutEnforcement($callback);
        } finally {
            $this->clear();
        }
    }

    /**
     * Runs a callback inside one tenant, with no user.
     *
     * This is the background-work shape: an engine event, a queue job or a
     * reconciler belongs to a tenant but to no signed-in person. It sets the
     * tenant GUC — so RLS admits that tenant's rows and nothing else — and leaves
     * the user GUC and the bypass unset, which is strictly narrower than
     * `asSystem()`.
     *
     * Unlike `activate()` it does not require a `User`, and unlike `asSystem()` it
     * does not open the platform up. A job that needs to write tenant data should
     * use this, not the platform bypass.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inTenant(Tenant $tenant, callable $callback): mixed
    {
        $this->context->set($tenant);

        if (! $this->enabled()) {
            try {
                return $callback();
            } finally {
                $this->context->clear();
            }
        }

        $this->set(self::SETTING_TENANT, $tenant->getKey());
        $this->set(self::SETTING_USER, '');
        $this->set(self::SETTING_BYPASS, '');

        try {
            return $callback();
        } finally {
            $this->clear();
        }
    }

    /**
     * Whether RLS is in play for this connection.
     *
     * Configurable because a test suite on sqlite, or a deployment that runs
     * against a database where the policy was not installed, must not issue
     * `set_config` statements the server does not understand.
     */
    private function enabled(): bool
    {
        return (bool) config('elena.tenancy.enforce_rls', true)
            && DB::connection()->getDriverName() === 'pgsql';
    }

    /**
     * Reads one GUC, or null when unset.
     */
    private function read(string $name): ?string
    {
        $row = DB::selectOne('SELECT current_setting(?, true) AS value', [$name]);

        $value = $row?->value;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Writes one GUC.
     *
     * Bound parameters are used (not string interpolation) so a tenant id can
     * never be SQL. `set_config` takes the *name* as a bindable text argument too,
     * which is why both are parameters here.
     */
    private function set(string $name, string $value): void
    {
        DB::select('SELECT set_config(?, ?, false)', [$name, $value]);
    }
}
