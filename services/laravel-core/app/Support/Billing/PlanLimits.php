<?php

namespace App\Support\Billing;

use App\Models\Plan;
use App\Models\Tenant;

/**
 * Resolves the limits that apply to a tenant.
 *
 * A tenant with no subscription gets the `free` plan's limits, not "unlimited".
 * That is the safe default: an unconfigured or lapsed tenant is throttled rather
 * than given everything.
 *
 * `-1` means unlimited and is the only sentinel; `check()` treats it specially so
 * callers cannot accidentally compare `count <= -1`.
 */
final class PlanLimits
{
    public const UNLIMITED = -1;

    private ?array $limits = null;

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @return array<string, int>
     */
    public function all(): array
    {
        if ($this->limits !== null) {
            return $this->limits;
        }

        $plan = $this->resolvePlan();

        return $this->limits = $this->normalise($plan?->limits ?? []);
    }

    public function limit(string $key): int
    {
        return $this->all()[$key] ?? self::UNLIMITED;
    }

    public function isUnlimited(string $key): bool
    {
        return $this->limit($key) === self::UNLIMITED;
    }

    /**
     * Whether `$current` is still within the limit for `$key`.
     *
     * Unlimited short-circuits to true; every other limit is inclusive (`current`
     * equal to the limit means the next one is over).
     */
    public function allows(string $key, int $current): bool
    {
        $limit = $this->limit($key);

        return $limit === self::UNLIMITED || $current <= $limit;
    }

    /**
     * The plan governing this tenant: the live subscription's plan, or `free`.
     */
    public function resolvePlan(): ?Plan
    {
        $subscription = $this->tenant->activeSubscription();

        if ($subscription !== null) {
            return $subscription->plan;
        }

        return Plan::query()->where('key', 'free')->first();
    }

    public function planKey(): string
    {
        return (string) ($this->resolvePlan()?->key ?? 'none');
    }

    /**
     * Casts every value to an int and drops keys the schema does not define.
     *
     * A jsonb blob is untrusted input even when the platform wrote it: a hand-
     * edited row or an older shape must not make a limit comparison behave in a
     * surprising way (e.g. a string `"10"` comparing as a string).
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, int>
     */
    private function normalise(array $raw): array
    {
        $known = ['devices', 'messages_month', 'campaigns', 'team_members', 'webhooks', 'api_rpm', 'storage_bytes'];
        $out = [];

        foreach ($known as $key) {
            $out[$key] = array_key_exists($key, $raw) ? (int) $raw[$key] : self::UNLIMITED;
        }

        return $out;
    }
}
