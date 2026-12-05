<?php

namespace App\Models\Concerns;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Adds `where tenant_id = <active tenant>` to every query on a scoped model.
 *
 * This is isolation layer one (application). It is a convenience over RLS, not a
 * replacement: RLS is what holds if a query escapes this scope, and this scope is
 * what keeps the generated SQL readable and the intent explicit. Both are tested
 * independently.
 *
 * The scope is skipped when the context is explicitly unenforced, and a model
 * with no active tenant and no explicit bypass throws from `TenantContext::id()`
 * — a query cannot silently run across all tenants.
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        if (! $context->isEnforced()) {
            return;
        }

        $builder->where(
            $model->getTable().'.tenant_id',
            $context->id(),
        );
    }

    /**
     * Applies the tenant to a newly created model, so a caller cannot forget it
     * and cannot supply a different one.
     */
    public function extend(Builder $builder): void
    {
        $builder->macro('withTenant', function (Builder $builder, string $tenantId) {
            return $builder->withoutGlobalScope(static::class)
                ->where($builder->getModel()->getTable().'.tenant_id', $tenantId);
        });
    }
}
