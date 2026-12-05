<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Models\AuthEvent;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\AuthService;
use App\Support\Auth\TwoFactorService;
use App\Support\ErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Password management, session listing, and two-factor enrolment.
 *
 * Session listing deliberately omits the token value: Sanctum stores a hash, and
 * there is no plaintext to show even if we wanted to.
 *
 * Every state change here writes an audit row. These are the operations an
 * investigation looks for after an account compromise — "was the password changed,
 * was 2FA turned off, was a session revoked" — and a security control whose use
 * leaves no trace is half a control.
 */
final class AccountController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly TwoFactorService $twoFactor,
        private readonly AuditLogger $audit,
    ) {}

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $this->auth->changePassword(
            $user,
            $request->string('current_password')->toString(),
            $request->string('password')->toString(),
            $request,
        );

        // The password itself is never recorded — the log holds only that it
        // changed, which is all an investigation needs and all that is safe to keep.
        $this->audit->record(
            action: 'account.password_changed',
            resourceType: 'user',
            resourceId: (string) $user->getKey(),
            actor: ['type' => 'user', 'id' => (string) $user->getKey()],
        );

        return ApiResponse::success(null, 'Password changed. Other sessions have been signed out.');
    }

    /**
     * Active sessions for the current user.
     */
    public function sessions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $currentId = $user->currentAccessToken()?->getKey();

        $sessions = $user->tokens()
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->getKey(),
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'is_current' => $token->getKey() === $currentId,
            ])
            ->values()
            ->all();

        return ApiResponse::success(['sessions' => $sessions]);
    }

    public function revokeSession(Request $request, string $sessionId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $deleted = $user->tokens()->where('id', $sessionId)->delete();

        if ($deleted === 0) {
            throw ApiException::notFound('That session does not exist or has already been revoked.');
        }

        $this->auth->logout($user, $sessionId);

        // The session id is a bigint (Sanctum's token table), so it cannot go in
        // `resource_id`, which is a uuid column — doing so aborts the transaction
        // and turns a successful revocation into a 500. It is recorded in `after`
        // instead, which is jsonb and has no such shape requirement.
        $this->audit->record(
            action: 'account.session_revoked',
            resourceType: 'personal_access_token',
            after: ['session_id' => $sessionId],
            actor: ['type' => 'user', 'id' => (string) $user->getKey()],
        );

        return ApiResponse::success(null, 'Session revoked.');
    }

    /**
     * Login history for the current user.
     *
     * Only the caller's own events, and only fields safe to show: the raw user
     * agent is included because "was this me?" is the question the page answers,
     * but no fingerprint or IP hash.
     */
    public function loginHistory(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $events = AuthEvent::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('created_at')
            ->limit(50)
            ->get()
            ->map(fn (AuthEvent $event) => [
                'id' => $event->getKey(),
                'event' => $event->event,
                'status' => $event->status,
                'reason' => $event->reason,
                'ip' => $event->ip,
                'user_agent' => $event->user_agent,
                'occurred_at' => $event->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ApiResponse::success(['events' => $events]);
    }

    public function beginTwoFactor(Request $request): JsonResponse
    {
        $result = $this->twoFactor->beginEnrolment($request->user());

        return ApiResponse::success($result, 'Scan the QR code, then confirm with a code from the app.');
    }

    public function confirmTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);

        $result = $this->twoFactor->confirmEnrolment(
            $request->user(),
            $request->string('code')->toString(),
        );

        $this->audit->record(
            action: 'account.two_factor_enabled',
            resourceType: 'user',
            resourceId: (string) $request->user()->getKey(),
            actor: ['type' => 'user', 'id' => (string) $request->user()->getKey()],
        );

        return ApiResponse::success(
            ['recovery_codes' => $result['codes']],
            'Two-factor authentication is enabled. Store these recovery codes somewhere safe — they are shown once.',
        );
    }

    public function disableTwoFactor(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string']]);

        $this->twoFactor->disable(
            $request->user(),
            $request->string('password')->toString(),
        );

        // Disabling a second factor is a security downgrade, so it is recorded with
        // the same weight as enabling it — arguably more, since it is what an
        // attacker with a stolen token would do first.
        $this->audit->record(
            action: 'account.two_factor_disabled',
            resourceType: 'user',
            resourceId: (string) $request->user()->getKey(),
            actor: ['type' => 'user', 'id' => (string) $request->user()->getKey()],
        );

        return ApiResponse::success(null, 'Two-factor authentication is disabled.');
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $codes = $this->twoFactor->regenerateRecoveryCodes($request->user());

        $this->audit->record(
            action: 'account.recovery_codes_regenerated',
            resourceType: 'user',
            resourceId: (string) $request->user()->getKey(),
            actor: ['type' => 'user', 'id' => (string) $request->user()->getKey()],
        );

        return ApiResponse::success(
            ['recovery_codes' => $codes],
            'New recovery codes issued. The previous set no longer works.',
        );
    }

    /**
     * Deletes the account and removes the user from every tenant.
     *
     * A soft delete: the user row is retained (marked DELETED) so audit rows that
     * reference it remain resolvable, and the memberships are revoked so no
     * tenant context can be established. Tokens are deleted outright.
     *
     * Requires the password: an account deletion is irreversible from the user's
     * point of view, so a leaked token must not be able to trigger it.
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string']]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($request->string('password')->toString(), $user->getAuthPassword())) {
            throw new ApiException(ErrorCode::FORBIDDEN, 'The password is not correct.', [
                'reason' => 'invalid_password',
            ]);
        }

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();

            TenantMember::query()
                ->where('user_id', $user->getKey())
                ->update(['status' => 'REMOVED']);

            $user->forceFill([
                'status' => 'DELETED',
                'deleted_at' => now(),
            ])->save();

            // Recorded inside the transaction: if the audit write fails, the
            // deletion is rolled back rather than happening unrecorded.
            $this->audit->record(
                action: 'account.deleted',
                resourceType: 'user',
                resourceId: (string) $user->getKey(),
                actor: ['type' => 'user', 'id' => (string) $user->getKey()],
            );
        });

        $this->auth->logout($user);

        return ApiResponse::success(null, 'Your account has been deleted.');
    }
}
