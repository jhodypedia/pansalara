<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\Tenant;
use App\Support\ApiResponse;
use App\Support\Audit\AuditLogger;
use App\Support\Billing\PlanLimits;
use App\Support\Tenancy\Principal;
use App\Support\Tenancy\TenantSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Platform administration reads.
 *
 * This is the one place that deliberately reads across tenants, so the rules it
 * follows are explicit:
 *
 *  - Every read runs inside `TenantContext::withoutEnforcement()`, which is the
 *    *only* sanctioned bypass. The model layer would otherwise filter by the
 *    caller's own tenant and return an empty list rather than an error — a silent
 *    wrong answer, which is worse than a loud one.
 *  - RLS is bypassed at the database level too, by clearing the tenant GUC for the
 *    duration of the read. Both layers are moved together; moving one and not the
 *    other would produce a query the application thinks is unrestricted but
 *    Postgres still filters.
 *  - Every read writes an audit row. Platform staff seeing another tenant's data
 *    is exactly the action an audit trail exists for.
 *
 * Deliberately absent: any endpoint that returns customer secrets. `api_keys`
 * never returns a secret after creation, and this controller does not select it.
 */
final class PlatformController extends Controller
{
    public function __construct(
        private readonly TenantSession $session,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * All tenants with their plan and usage summary.
     */
    public function tenants(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:ACTIVE,SUSPENDED,DELETED'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $rows = $this->withoutTenantIsolation(function () use ($request) {
            return Tenant::query()
                ->when($request->filled('search'), function ($query) use ($request) {
                    $search = $request->string('search')->toString();
                    $query->where(fn ($q) => $q
                        ->where('name', 'ilike', "%{$search}%")
                        ->orWhere('public_id', 'ilike', "%{$search}%")
                        ->orWhere('slug', 'ilike', "%{$search}%"));
                })
                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
                ->orderByDesc('created_at')
                ->paginate((int) $request->integer('per_page', 25));
        });

        $this->audit->record(
            action: 'platform.tenants.viewed',
            resourceType: 'tenant_list',
            after: ['count' => $rows->total(), 'filters' => $request->only(['search', 'status'])],
            actor: ['type' => 'platform_admin', 'id' => $this->principal()->user->getKey()],
            // No tenant: this read is not about one tenant.
            tenantId: null,
        );

        // The payload is built *inside* the bypass as well. `activeSubscription()`
        // and `PlanLimits` read tenant-scoped tables, so building it afterwards
        // would either throw (`no tenant is active`) or, worse, silently resolve
        // against whichever tenant happened to be active — the exact class of
        // cross-tenant confusion this controller exists to avoid.
        $payload = $this->withoutTenantIsolation(function () use ($rows) {
            $plans = Plan::query()->get()->keyBy('id');

            return collect($rows->items())->map(function (Tenant $tenant) {
                $subscription = $tenant->activeSubscription();
                $limits = new PlanLimits($tenant);

                return [
                    'id' => $tenant->public_id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                    'status' => $tenant->status,
                    'timezone' => $tenant->timezone,
                    'created_at' => $tenant->created_at?->toIso8601String(),
                    'suspended_at' => $tenant->suspended_at?->toIso8601String(),
                    'plan' => $limits->planKey(),
                    'subscription_status' => $subscription?->status,
                    'limits' => $limits->all(),
                ];
            })->all();
        });

        return ApiResponse::success(
            ['tenants' => $payload],
            meta: [
                'pagination' => [
                    'page' => $rows->currentPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                    'last_page' => $rows->lastPage(),
                ],
            ],
        );
    }

    /**
     * The platform audit feed.
     */
    public function auditLogs(Request $request): JsonResponse
    {
        $request->validate([
            'action' => ['nullable', 'string', 'max:120'],
            'actor_id' => ['nullable', 'uuid'],
            'tenant' => ['nullable', 'string', 'max:64'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $rows = $this->withoutTenantIsolation(function () use ($request) {
            return AuditLog::query()
                ->when($request->filled('action'), fn ($q) => $q->where('action', 'like', $request->string('action')->toString().'%'))
                ->when($request->filled('actor_id'), fn ($q) => $q->where('actor_id', $request->string('actor_id')->toString()))
                ->when($request->filled('tenant'), fn ($q) => $q->where('tenant_id', $request->string('tenant')->toString()))
                ->orderByDesc('occurred_at')
                ->paginate((int) $request->integer('per_page', 50));
        });

        $this->audit->record(
            action: 'platform.audit.viewed',
            resourceType: 'audit_log',
            after: ['filters' => $request->only(['action', 'actor_id', 'tenant'])],
            actor: ['type' => 'platform_admin', 'id' => $this->principal()->user->getKey()],
            tenantId: null,
        );

        return ApiResponse::success(
            [
                'logs' => collect($rows->items())->map(fn (AuditLog $log) => [
                    'id' => $log->getKey(),
                    'tenant_id' => $log->tenant_id,
                    'actor_type' => $log->actor_type,
                    'actor_id' => $log->actor_id,
                    'action' => $log->action,
                    'resource_type' => $log->resource_type,
                    'resource_id' => $log->resource_id,
                    'before' => $log->before,
                    'after' => $log->after,
                    'request_id' => $log->request_id,
                    'occurred_at' => $log->occurred_at?->toIso8601String(),
                ])->all(),
            ],
            meta: [
                'pagination' => [
                    'page' => $rows->currentPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                    'last_page' => $rows->lastPage(),
                ],
            ],
        );
    }

    /**
     * Aggregate system status.
     *
     * Reports what the database actually contains rather than a fabricated
     * "healthy": counts of tenants by status and the size of the recent audit
     * backlog. No customer content.
     */
    public function systemStatus(): JsonResponse
    {
        $status = $this->withoutTenantIsolation(function () {
            return [
                'tenants' => [
                    'total' => Tenant::query()->count(),
                    'active' => Tenant::query()->where('status', 'ACTIVE')->count(),
                    'suspended' => Tenant::query()->where('status', 'SUSPENDED')->count(),
                ],
                'audit_logs_24h' => AuditLog::query()
                    ->where('occurred_at', '>=', now()->subDay())
                    ->count(),
                'database' => $this->databaseFacts(),
            ];
        });

        $this->audit->record(
            action: 'platform.system.viewed',
            resourceType: 'system_status',
            actor: ['type' => 'platform_admin', 'id' => $this->principal()->user->getKey()],
            tenantId: null,
        );

        return ApiResponse::success($status);
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseFacts(): array
    {
        $size = DB::selectOne('SELECT pg_database_size(current_database()) AS bytes');
        $connections = DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database()');

        return [
            'size_bytes' => (int) ($size->bytes ?? 0),
            'connections' => (int) ($connections->n ?? 0),
        ];
    }

    /**
     * Runs a callback with both isolation layers disabled, restoring both after.
     *
     * Delegated to `TenantSession`, which owns the GUC contract: clearing the
     * tenant id alone returns nothing (not everything), so cross-tenant reads
     * require the explicit, auditable `elena.platform_bypass` marker.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withoutTenantIsolation(callable $callback): mixed
    {
        return $this->session->withoutIsolation($callback);
    }

    private function principal(): Principal
    {
        return app(Principal::class);
    }
}
