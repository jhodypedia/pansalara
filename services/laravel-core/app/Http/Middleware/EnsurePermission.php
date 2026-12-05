<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;
use App\Support\Tenancy\Principal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces a permission before the controller runs.
 *
 * Used as `->middleware('permission:device.create')`. A route may require several
 * permissions by comma-separating them, in which case all are required (an
 * endpoint that needs both `device.view` and `device.logs.view` is not satisfied
 * by one of them).
 *
 * The check reads the already-resolved `Principal`, so it never re-queries roles.
 * If the principal is missing the route was wired wrong; that is a 500-worthy
 * bug, not a 403, and it is surfaced as such so it is noticed in development.
 */
final class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $principal = app()->bound(Principal::class) ? app(Principal::class) : null;

        if (! $principal instanceof Principal) {
            throw new ApiException(
                ErrorCode::INTERNAL_ERROR,
                'Authorization context is missing for this route.',
                ['reason' => 'principal_not_resolved'],
            );
        }

        foreach ($permissions as $permission) {
            if (! $principal->can($permission)) {
                throw new ApiException(
                    ErrorCode::FORBIDDEN,
                    'You do not have permission to perform this action.',
                    ['required_permission' => $permission],
                );
            }
        }

        return $next($request);
    }
}
