<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;
use App\Support\Tenancy\Principal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to platform staff holding a specific platform permission.
 *
 * Separate from `EnsurePermission` on purpose: tenant permissions and platform
 * permissions are disjoint vocabularies, and mixing them would let a tenant role
 * name collide with a platform capability. A route protected here is never
 * reachable with a tenant-only principal, no matter which tenant role they hold.
 */
final class EnsurePlatformPermission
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

        if (! $principal->isPlatformStaff()) {
            throw new ApiException(
                ErrorCode::FORBIDDEN,
                'This area is restricted to platform staff.',
                ['reason' => 'not_platform_staff'],
            );
        }

        foreach ($permissions as $permission) {
            if (! $principal->canPlatform($permission)) {
                throw new ApiException(
                    ErrorCode::FORBIDDEN,
                    'You do not have permission to perform this action.',
                    ['required_platform_permission' => $permission],
                );
            }
        }

        return $next($request);
    }
}
