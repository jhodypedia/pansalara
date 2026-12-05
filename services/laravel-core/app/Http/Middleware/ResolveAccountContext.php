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
 * Resolves the *account-level* principal for an authenticated request.
 *
 * Runs after `auth:sanctum` on routes that belong to the user rather than to a
 * workspace: the profile, the session list, the login history, the 2FA
 * enrolment. Those must work for a user who has no accepted invitation yet, or
 * for a platform operator with no workspace of their own — refusing them would
 * make the account unusable rather than safer.
 *
 * When the caller does have an accessible workspace, it is resolved and bound
 * too, so `/auth/me` can report it and so a request that happens to be
 * account-level still sees consistent state. But an absent workspace is not an
 * error here. That distinction is why this class is separate from
 * `EstablishTenantContext`, which *does* fail when no tenant is reachable.
 */
final class ResolveAccountContext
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

        // Resolution reads `tenant_members`, which is RLS-protected and admits only
        // rows matching `elena.user_id`. Without this the caller looks like they
        // belong to nothing, and `/me` would report `tenant: null` for a workspace
        // owner — a wrong answer that looks like a data problem.
        $this->session->focusUser($user);

        $requested = $request->header('X-Tenant-Id');

        // Naming a workspace you cannot access is a refusal, even here: silently
        // falling back to another workspace would hide a client bug and could show
        // the wrong tenant's name on the profile screen.
        //
        // The one exception is platform staff. The platform surface is cross-tenant
        // by definition, so a tenant header carries no meaning there — and a client
        // that sets the header once for all calls would otherwise be unable to reach
        // `/platform/*` at all. For them the header is ignored rather than honoured.
        $principal = $this->resolver->resolve($user, is_string($requested) ? $requested : null)
            ?? ($requested ? null : $this->resolver->bare($user));

        if ($principal === null) {
            $platform = $this->resolver->platformOnlyPrincipal($user);

            if ($platform === null) {
                throw new ApiException(
                    ErrorCode::FORBIDDEN,
                    'You are not a member of that workspace.',
                    ['reason' => 'tenant_not_accessible'],
                );
            }

            $principal = $platform;
        }

        app()->instance(Principal::class, $principal);
        $request->attributes->set('principal', $principal);
        $request->attributes->set('tenant_id', $principal->tenant?->getKey());

        // The account routes do not query tenant-owned tables, but a controller that
        // reads one (the tenant name on `/me`, for instance) must not be handed an
        // empty result by a missing GUC. If a tenant was resolved, activate it; the
        // teardown is unconditional either way.
        if ($principal->tenant === null) {
            return $next($request);
        }

        $this->session->activate($principal->tenant, $principal->user);

        try {
            return $next($request);
        } finally {
            $this->session->clear();
        }
    }
}
