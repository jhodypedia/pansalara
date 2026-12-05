<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Support\Tenancy\Principal;
use App\Support\Tenancy\TenantSession;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Writes the audit trail.
 *
 * Every sensitive mutation goes through `record()`. Two design choices matter:
 *
 *  - **The diff, not the row.** `before`/`after` hold only changed attributes.
 *    Copying whole rows would put password hashes and encrypted 2FA seeds into a
 *    log operators read; a diff also answers "what changed" directly.
 *  - **Redaction by attribute name.** `redact()` strips any attribute whose name
 *    looks like a credential, unconditionally, so a newly added secret column
 *    cannot leak by being forgotten in a list.
 *
 * A failed audit write must not silently swallow the mutation. If the insert
 * throws, the exception propagates: an unaudited sensitive change is a compliance
 * failure, and losing the request is the correct trade.
 */
final class AuditLogger
{
    public function __construct(private readonly TenantSession $session) {}

    /**
     * Attribute names that must never appear in a log, matched case-insensitively
     * as `*fragment*`.
     *
     * Deliberately broad. A false positive (redacting `password_reset_at`) costs
     * a little clarity; a false negative leaks a credential.
     *
     * `recovery` and `code` are here because TOTP recovery codes are bearer
     * credentials: anyone holding one can complete a 2FA login. They are not
     * named "token" or "secret", so an earlier, narrower list let them through —
     * which a test caught.
     */
    private const REDACTED_FRAGMENTS = [
        'password',
        'secret',
        'token',
        'hash',
        'key',
        'credential',
        'authorization',
        'private',
        'salt',
        'signature',
        'recovery',
        'code',
    ];

    /**
     * Records a mutation.
     *
     * @param  string  $action  dotted action name (`device.reset_session`)
     * @param  array<string, mixed>  $before  changed attributes, pre-mutation
     * @param  array<string, mixed>  $after  changed attributes, post-mutation
     * @param  array{type?: string, id?: string|null}  $actor  defaults to the request principal
     */
    public function record(
        string $action,
        ?string $resourceType = null,
        ?string $resourceId = null,
        array $before = [],
        array $after = [],
        array $actor = [],
        ?string $tenantId = null,
    ): AuditLog {
        $principal = app()->bound(Principal::class) ? app(Principal::class) : null;

        [$actorType, $actorId] = $this->resolveActor($actor, $principal);

        // A row with no tenant (a platform action, or work done before a tenant
        // exists) cannot satisfy the tenant policy on `audit_logs` — `tenant_id =
        // NULL` is never true, so the insert is refused. It is written under the
        // platform bypass instead, which is precisely the affirmative marker
        // reserved for cross-tenant/platform writes. Scoped to just this insert,
        // so nothing else in the request runs widened.
        //
        // The decision is based on the *row's* tenant, not the actor's: a platform
        // administrator has a workspace of their own, and their platform reads must
        // still produce tenant-less audit rows.
        $rowTenantId = $tenantId ?? $principal?->tenantId();

        $write = function () use ($action, $resourceType, $resourceId, $before, $after, $actorType, $actorId, $rowTenantId): AuditLog {
            $log = new AuditLog;
            $log->forceFill([
                'tenant_id' => $rowTenantId,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'action' => $action,
                'resource_type' => $resourceType,
                'resource_id' => $resourceId,
                'before' => $this->redact($before) ?: null,
                'after' => $this->redact($after) ?: null,
                'ip' => $this->clientIp(),
                'user_agent' => $this->userAgent(),
                'request_id' => $this->requestId(),
                'occurred_at' => now(),
            ]);
            $log->save();

            return $log;
        };

        if ($rowTenantId === null) {
            return $this->session->withoutIsolation($write);
        }

        return $write();
    }

    /**
     * Records a change to a model by diffing its original attributes.
     *
     * Convenience for the common case: call after `save()` and pass the model.
     * `wasChanged()`/`getOriginal()` give exactly the changed set.
     */
    public function recordModelChange(string $action, Model $model, array $actor = []): AuditLog
    {
        $changed = array_keys($model->getChanges());
        unset($changed[array_search('updated_at', $changed, true)]);

        $before = [];
        $after = [];
        foreach ($changed as $attribute) {
            $before[$attribute] = $model->getOriginal($attribute);
            $after[$attribute] = $model->getAttribute($attribute);
        }

        return $this->record(
            action: $action,
            resourceType: $model::class,
            resourceId: (string) $model->getKey(),
            before: $before,
            after: $after,
            actor: $actor,
            tenantId: $model->getAttribute('tenant_id'),
        );
    }

    /**
     * Removes credential-shaped attributes.
     *
     * Recurses into nested arrays because a JSON column may hold one.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function redact(array $attributes): array
    {
        $clean = [];

        foreach ($attributes as $key => $value) {
            if (is_string($key) && $this->isSensitive($key)) {
                $clean[$key] = '[redacted]';

                continue;
            }

            $clean[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $clean;
    }

    private function isSensitive(string $key): bool
    {
        $lower = strtolower($key);

        foreach (self::REDACTED_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{type?: string, id?: string|null}  $actor
     * @return array{0: string, 1: string|null}
     */
    private function resolveActor(array $actor, ?Principal $principal): array
    {
        if (isset($actor['type'])) {
            return [$actor['type'], $actor['id'] ?? null];
        }

        if ($principal !== null) {
            return [$principal->isPlatformStaff() ? 'platform_admin' : 'user', $principal->user->getKey()];
        }

        // No principal: a background job or a console command. Recorded as such
        // rather than blamed on a user.
        return ['system', null];
    }

    private function clientIp(): ?string
    {
        $request = app()->bound('request') ? app('request') : null;

        return $request?->ip();
    }

    private function userAgent(): ?string
    {
        $request = app()->bound('request') ? app('request') : null;

        $agent = $request?->userAgent();

        // Bound the length: a user agent is attacker-controlled.
        return is_string($agent) ? mb_substr($agent, 0, 500) : null;
    }

    private function requestId(): ?string
    {
        if (! app()->bound('request_id')) {
            return null;
        }

        $id = app('request_id');

        return is_string($id) ? $id : null;
    }
}
