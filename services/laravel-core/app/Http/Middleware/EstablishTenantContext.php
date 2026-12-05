<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;
use App\Support\Tenancy\Principal;
use App\Support\Tenancy\TenantResolver;
use App\Support\Tenancy\TenantSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Establishes the tenant for an authenticated request.
 *
 * Runs after `auth:sanctum`, so a user is known. It then resolves the tenant from
 * the user's own memberships (never from request input), activates it in both the
 * model layer and the database, and exposes the resulting `Principal`.
 *
 * The teardown is unconditional. `TenantSession::clear()` in `finally` plus the
 * connection-established reset in `AppServiceProvider` mean a pooled connection
 * cannot carry tenant A's id into tenant B's next request — the failure mode that
 * would turn RLS from a defence into a source of leaks.
 */
final class EstablishTenantContext
{
    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly TenantSession $session,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            throw new ApiException(ErrorCode::UNAUTHENTICATED, 'Authentication is required.');
        }

        // Resolution reads `tenant_members`, which is RLS-protected. The policy
        // admits the caller's own rows via `elena.user_id`, so that GUC has to be
        // set *before* the query — otherwise every user reads as "no membership"
        // and the whole workspace surface is unreachable. Only the user GUC is set
        // here: no tenant is active yet, and granting more would widen the policy
        // for no reason.
        $this->session->focusUser($user);

        // Untrusted, but only ever compared against the caller's own memberships.
        // A value that matches nothing yields a refusal, never a fallback.
        $requested = $request->header('X-Tenant-Id');

        $principal = $this->resolver->resolve($user, is_string($requested) ? $requested : null);

        if ($principal === null) {
            $this->session->clear();

            throw new ApiException(
                ErrorCode::FORBIDDEN,
                'You are not a member of an active workspace.',
                ['reason' => $requested ? 'tenant_not_accessible' : 'no_membership'],
            );
        }

        app()->instance(Principal::class, $principal);
        $request->attributes->set('principal', $principal);

        if ($principal->tenant === null) {
            // Platform staff with no workspace of their own. There is no tenant to
            // activate; a tenant-scoped query in this request will throw, which is
            // the correct outcome rather than a silent empty result.
            $request->attributes->set('tenant_id', null);

            return $next($request);
        }

        $this->session->activate($principal->tenant, $principal->user);
        $request->attributes->set('tenant_id', $principal->tenant->getKey());

        try {
            return $next($request);
        } finally {
            $this->session->clear();
        }
    }
}
