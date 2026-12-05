<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;
use LogicException;

/**
 * The active tenant for the current request/unit of work.
 *
 * A process may serve many tenants over its lifetime (a queue worker, Octane,
 * or a test that switches between tenants). This object therefore holds the
 * current tenant explicitly and refuses to answer when none is set, rather than
 * falling back to "first tenant" or "any tenant".
 *
 * Why a singleton rather than a request attribute: the database layer needs the
 * tenant id to set `elena.tenant_id` before a query runs, and the model layer
 * needs it to scope queries. Both are far from the controller, and threading the
 * request through every call site invites a missed scope. The container binding
 * is reset per request by the middleware that establishes it.
 */
final class TenantContext
{
    private ?Tenant $tenant = null;

    private bool $enforced = true;

    public function set(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function clear(): void
    {
        $this->tenant = null;
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    /**
     * The active tenant.
     *
     * Throws rather than returning null: a query that runs without a tenant is
     * either a bug or an attempted cross-tenant read, and both must fail loudly.
     * Code that legitimately needs "is a tenant set?" must use `has()`.
     */
    public function tenant(): Tenant
    {
        if ($this->tenant === null) {
            throw new LogicException(
                'No tenant is active. A tenant-scoped query cannot run without a resolved tenant context.'
            );
        }

        return $this->tenant;
    }

    public function id(): string
    {
        return $this->tenant()->getKey();
    }

    /**
     * Whether the model layer should add its tenant scope.
     *
     * Kept as a switch so a migration, a platform-wide admin read, or a test can
     * run deliberately unscoped. It is only ever flipped in code that is aware it
     * is bypassing isolation — never by a request parameter.
     */
    public function isEnforced(): bool
    {
        return $this->enforced;
    }

    /**
     * Runs a callback with tenant scoping disabled.
     *
     * The restore is in a `finally` so an exception inside the callback cannot
     * leave the process permanently unscoped — the failure mode that would turn
     * one bug into a cross-tenant data leak for every later request on a warm
     * worker.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutEnforcement(callable $callback): mixed
    {
        $previous = $this->enforced;
        $this->enforced = false;

        try {
            return $callback();
        } finally {
            $this->enforced = $previous;
        }
    }
}
