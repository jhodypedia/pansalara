<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\TwoFactorChallengeRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\Auth\AuthService;
use App\Support\ErrorCode;
use App\Support\Tenancy\Principal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Registration and sign-in.
 *
 * These endpoints are the only ones reachable without a token. Everything they
 * return is deliberately narrow: a token, the user's own profile, and the tenant
 * they landed in. No membership list, no role internals.
 */
final class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        // Registration is a write with an expensive hash behind it. Throttling per
        // IP keeps a script from turning sign-up into a CPU-exhaustion vector.
        $this->throttle($request, 'auth:register', maxAttempts: 10);

        $result = $this->auth->register($request->validated(), $request);

        return ApiResponse::success(
            [
                'token' => $result['token'],
                'user' => $this->userPayload($result['user']),
                'tenant' => $this->tenantPayload($result['tenant']),
            ],
            'Your workspace is ready.',
            status: 201,
        );
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->auth->login(
            $request->string('email')->toString(),
            $request->string('password')->toString(),
            $request,
        );

        if (($result['two_factor_required'] ?? false) === true) {
            // Not a success: the caller must complete the challenge. 200 with an
            // explicit flag keeps the client from treating it as a session.
            return ApiResponse::success(
                [
                    'two_factor_required' => true,
                    'challenge_token' => $result['challenge_token'],
                ],
                'Enter the code from your authenticator app.',
            );
        }

        return ApiResponse::success(
            [
                'token' => $result['token'],
                'user' => $this->userPayload($result['user']),
            ],
            'Signed in.',
        );
    }

    /**
     * Completes a 2FA login with the challenge token from `login`.
     */
    public function twoFactorChallenge(TwoFactorChallengeRequest $request): JsonResponse
    {
        $this->throttle($request, 'auth:2fa', maxAttempts: 10);

        $user = $request->user();

        $token = $this->auth->completeTwoFactorLogin(
            $user,
            $request->string('code')->toString(),
            $request,
        );

        // The challenge token has done its job; the real session replaces it.
        $user->currentAccessToken()?->delete();

        return ApiResponse::success(
            ['token' => $token, 'user' => $this->userPayload($user)],
            'Signed in.',
        );
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($request->user());

        return ApiResponse::success(null, 'Signed out.');
    }

    /**
     * The authenticated user's own profile, plus the tenant they are acting in.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $principal = app()->bound(Principal::class)
            ? app(Principal::class)
            : null;

        return ApiResponse::success([
            'user' => $this->userPayload($user),
            'tenant' => $principal?->tenant !== null ? $this->tenantPayload($principal->tenant) : null,
            'roles' => $principal?->roles ?? [],
            'permissions' => $principal?->permissions ?? [],
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
            'email_verified' => $user->email_verified_at !== null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'status' => $user->status,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function tenantPayload(Tenant $tenant): array
    {
        return [
            'id' => $tenant->public_id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'timezone' => $tenant->timezone,
            'locale' => $tenant->locale,
            'status' => $tenant->status,
        ];
    }

    private function throttle(Request $request, string $prefix, int $maxAttempts): void
    {
        $key = $prefix.':'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            throw new ApiException(
                ErrorCode::RATE_LIMITED,
                'Too many requests. Try again shortly.',
                ['retry_after_seconds' => RateLimiter::availableIn($key)],
            );
        }

        RateLimiter::hit($key, 60);
    }
}
