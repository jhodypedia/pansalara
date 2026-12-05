<?php

namespace App\Models\Concerns;

use App\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Marks a model as tenant-owned.
 *
 * Applying this trait does three things, and all three are required for the
 * isolation guarantee to hold:
 *
 *  1. a global scope that filters by the active tenant,
 *  2. automatic population of `tenant_id` on create from that same context,
 *  3. a guard that refuses to save a model whose `tenant_id` disagrees with the
 *     active tenant — the check that catches a bug rather than persisting it.
 *
 * The trait never reads `tenant_id` from request input. There is no code path
 * here that accepts a tenant from a caller.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function ($model): void {
            $context = app(TenantContext::class);

            if (! $context->has()) {
                // A create outside a tenant context is always a bug. Refusing is
                // the only safe answer: defaulting to any tenant would be wrong.
                if ($context->isEnforced()) {
                    throw new \LogicException(sprintf(
                        'Cannot create [%s] without an active tenant context.',
                        $model::class,
                    ));
                }

                return;
            }

            $tenantId = $context->id();

            if ($model->tenant_id !== null && $model->tenant_id !== $tenantId) {
                throw new \LogicException(sprintf(
                    'Refusing to create [%s] for tenant [%s] while tenant [%s] is active.',
                    $model::class,
                    $model->tenant_id,
                    $tenantId,
                ));
            }

            $model->tenant_id = $tenantId;
        });

        static::saving(function ($model): void {
            $context = app(TenantContext::class);

            if (! $context->isEnforced() || ! $context->has()) {
                return;
            }

            if ($model->tenant_id !== null && $model->tenant_id !== $context->id()) {
                throw new \LogicException(sprintf(
                    'Refusing to save [%s]: tenant_id [%s] does not match the active tenant [%s].',
                    $model::class,
                    $model->tenant_id,
                    $context->id(),
                ));
            }
        });
    }

    /**
     * Explicitly unscoped query for the given tenant.
     *
     * The single sanctioned way to read another tenant's rows, and it exists only
     * for platform administration and background reconciliation. Every caller is
     * expected to write an audit row.
     */
    public static function forTenant(string $tenantId): Builder
    {
        return static::withoutGlobalScope(TenantScope::class)
            ->where((new static)->getTable().'.tenant_id', $tenantId);
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }
}
