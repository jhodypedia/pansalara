<?php

namespace App\Support\Auth;

use App\Exceptions\ApiException;
use App\Models\AuthEvent;
use App\Models\ModelHasRole;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use App\Support\ErrorCode;
use App\Support\PublicId;
use App\Support\Rbac\PermissionCatalogue;
use App\Support\Tenancy\TenantSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Registration, login, and session issuance.
 *
 * Design decisions that a reviewer should be able to check:
 *
 *  - **One error for a bad email and a bad password.** `invalid_credentials`,
 *    always. Distinguishing them turns the login form into an account-enumeration
 *    oracle.
 *  - **A missing account still costs a hash.** When no user matches, the service
 *    verifies against a dummy digest so the response time does not reveal whether
 *    the address exists.
 *  - **Suspension is checked after the password.** A suspended user who types the
 *    right password is told they are suspended (they already know they have an
 *    account); a wrong password against a suspended account still says
 *    `invalid_credentials`.
 *  - **Rate limiting is per email+ip**, not per email alone, so an attacker
 *    cannot lock a victim out by hammering their address from elsewhere.
 */
final class AuthService
{
    public function __construct(
        private readonly AuthEventLogger $events,
        private readonly TwoFactorService $twoFactor,
        private readonly TenantSession $session,
    ) {}

    /**
     * Creates a user, a personal workspace, and an owner membership.
     *
     * Registration always produces a workspace. A user with no tenant cannot use
     * any tenant-scoped endpoint, so leaving them tenant-less would be a broken
     * account.
     *
     * @param  array{name: string, email: string, password: string, workspace_name?: string}  $data
     * @return array{user: User, tenant: Tenant, token: string}
     */
    public function register(array $data, Request $request): array
    {
        $email = $this->normaliseEmail($data['email']);

        return DB::transaction(function () use ($data, $email, $request) {
            $user = new User;
            $user->forceFill([
                'name' => $data['name'],
                'email' => $email,
                // The mutator hashes with argon2id; the plaintext never lands in
                // an attribute, a log, or a snapshot.
                'password_hash' => $data['password'],
                'status' => 'ACTIVE',
                'password_changed_at' => now(),
            ]);
            $user->save();

            // Order matters, and it is dictated by RLS rather than preference.
            // Creating a workspace writes a `tenants` row, whose policy admits an
            // insert only from an authenticated caller — so the user must exist and
            // be identified *before* the workspace is created. Same for the
            // membership row below.
            $this->session->focusUser($user);

            $tenant = Tenant::create([
                'public_id' => PublicId::generate('tenant'),
                'name' => $data['workspace_name'] ?? $this->deriveWorkspaceName($data['name']),
                'slug' => $this->uniqueSlug($data['workspace_name'] ?? $data['name']),
                'timezone' => 'UTC',
                'locale' => 'en',
                'settings' => [],
            ]);

            // The membership row is tenant-owned but the tenant is not yet
            // *resolved* for this user — they have no membership to resolve it
            // from. The `tenant_members` policy permits a row whose `user_id`
            // matches `elena.user_id`, so setting that one GUC is exactly enough
            // to write the bootstrap membership, and no more.
            $member = TenantMember::create([
                'tenant_id' => $tenant->getKey(),
                'user_id' => $user->getKey(),
                'status' => 'ACTIVE',
                'joined_at' => now(),
            ]);

            // Now the user is a member, so the tenant is resolvable: activate it
            // fully before writing anything else tenant-owned (the role grant).
            $this->session->activate($tenant, $user);

            $this->assignRole($member, Role::OWNER);

            $this->events->success(AuthEvent::EVENT_LOGIN, $user, $request);

            return [
                'user' => $user,
                'tenant' => $tenant,
                'token' => $this->issueToken($user, $request, 'register'),
            ];
        });
    }

    /**
     * Authenticates and issues a token.
     *
     * Returns a second factor requirement instead of a token when 2FA is enabled:
     * the password alone is not sufficient, and the caller must present a code.
     *
     * @return array{token?: string, user?: User, two_factor_required?: bool, challenge_token?: string}
     */
    public function login(string $email, string $password, Request $request): array
    {
        $email = $this->normaliseEmail($email);

        $this->guardAgainstBruteForce($email, $request);

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            // Constant-ish time: verify against a real digest so a missing account
            // is not measurably faster than a wrong password.
            Hash::check($password, $this->dummyHash());

            $this->recordFailure($email, 'unknown_account', $request);

            throw $this->invalidCredentials();
        }

        if (! Hash::check($password, $user->getAuthPassword())) {
            $this->recordFailure($email, 'invalid_password', $request, $user);

            throw $this->invalidCredentials();
        }

        // Password is correct: from here the reasons may be specific, because the
        // caller has already proven they own the account.
        if ($user->status === 'SUSPENDED') {
            $this->recordFailure($email, 'account_suspended', $request, $user);

            throw new ApiException(
                ErrorCode::FORBIDDEN,
                'This account is suspended. Contact support if you believe this is a mistake.',
                ['reason' => 'account_suspended'],
            );
        }

        if ($user->status === 'DELETED' || $user->deleted_at !== null) {
            $this->recordFailure($email, 'account_deleted', $request, $user);

            throw $this->invalidCredentials();
        }

        if ($user->hasTwoFactorEnabled()) {
            $this->events->record(
                AuthEvent::EVENT_TWO_FACTOR_CHALLENGE,
                'CHALLENGE',
                $user,
                $email,
                'awaiting_totp',
                $request,
            );

            return [
                'two_factor_required' => true,
                // A short-lived token that authorises *only* the 2FA step. It is
                // a token ability, not a session, so it cannot reach any other
                // endpoint.
                'challenge_token' => $this->issueChallengeToken($user, $request),
            ];
        }

        $this->clearBruteForce($email, $request);
        RateLimiter::clear($this->throttleKey($email, $request));

        $user->forceFill(['last_login_at' => now()])->save();

        if ($this->events->isNewDevice($user, $request)) {
            // Recorded, not blocked. Locking out a legitimate new phone would be
            // a worse failure than the signal it buys.
            $this->events->record('new_device_login', 'SUCCESS', $user, $email, 'unrecognised_device', $request);
        }

        $this->events->success(AuthEvent::EVENT_LOGIN, $user, $request);

        return [
            'user' => $user,
            'token' => $this->issueToken($user, $request, $request->userAgent() ?? 'login'),
        ];
    }

    /**
     * Completes a 2FA login with a TOTP code or a recovery code.
     *
     * Enforces single use. For TOTP the accepted counter is persisted, so a replay
     * of the same code — even inside its validity window — is refused; that is the
     * difference between a second factor and a bearer token an observer can reuse.
     * Recovery codes are consumed atomically in `TwoFactorService`.
     *
     * Recovery codes matter for availability: without a working fallback, a user
     * whose phone is lost is permanently locked out of their own account.
     */
    public function completeTwoFactorLogin(User $user, string $code, Request $request): string
    {
        if (! $user->hasTwoFactorEnabled()) {
            throw new ApiException(ErrorCode::FORBIDDEN, 'Two-factor authentication is not enabled.', [
                'reason' => 'two_factor_not_enabled',
            ]);
        }

        $matched = $this->twoFactor->verify($user, $code);

        if ($matched === null) {
            $this->recordFailure((string) $user->email, '2fa_invalid_code', $request, $user);

            throw new ApiException(
                ErrorCode::UNAUTHENTICATED,
                'That code is not valid. Check your authenticator app and try again.',
                ['reason' => '2fa_invalid_code'],
            );
        }

        // `-1` marks a recovery code, which has no counter and is already consumed.
        if ($matched >= 0) {
            $lastCounter = $user->getAttribute('two_factor_last_counter');

            if ($lastCounter !== null && $matched <= (int) $lastCounter) {
                $this->recordFailure((string) $user->email, '2fa_code_replayed', $request, $user);

                throw new ApiException(
                    ErrorCode::UNAUTHENTICATED,
                    'That code has already been used. Wait for the next one.',
                    ['reason' => '2fa_code_replayed'],
                );
            }

            $user->forceFill(['two_factor_last_counter' => $matched])->save();
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $this->events->success(AuthEvent::EVENT_LOGIN, $user, $request);

        return $this->issueToken($user, $request, $request->userAgent() ?? 'login');
    }

    /**
     * Issues the challenge token used between password and TOTP.
     *
     * It carries a single ability that no route accepts, so it cannot be used as a
     * session even if it leaks.
     */
    private function issueChallengeToken(User $user, Request $request): string
    {
        return $user->createToken(
            name: '2fa-challenge',
            abilities: ['two-factor-challenge'],
            expiresAt: now()->addMinutes(5),
        )->plainTextToken;
    }

    public function logout(User $user, ?string $tokenId = null): void
    {
        if ($tokenId !== null) {
            $user->tokens()->where('id', $tokenId)->delete();
        } else {
            // Revoke only the token that made this request.
            $current = $user->currentAccessToken();

            if ($current !== null) {
                $current->delete();
            }
        }

        $this->events->success(AuthEvent::EVENT_SESSION_REVOKED, $user);
    }

    /**
     * Changes a password and revokes every other session.
     *
     * Revoking the others is the point: a password change is the action a user
     * takes when they think someone else has access, so leaving that someone's
     * token alive defeats it.
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword, Request $request): void
    {
        if (! Hash::check($currentPassword, $user->getAuthPassword())) {
            $this->recordFailure((string) $user->email, 'password_change_bad_current', $request, $user);

            throw new ApiException(ErrorCode::FORBIDDEN, 'The current password is not correct.', [
                'reason' => 'invalid_current_password',
            ]);
        }

        DB::transaction(function () use ($user, $newPassword): void {
            $user->forceFill([
                'password_hash' => $newPassword,
                'password_changed_at' => now(),
            ])->save();

            $currentId = $user->currentAccessToken()?->getKey();

            // Keep the session that performed the change, drop the rest.
            $user->tokens()
                ->when($currentId !== null, fn ($q) => $q->where('id', '!=', $currentId))
                ->delete();
        });

        $this->events->success(AuthEvent::EVENT_PASSWORD_CHANGED, $user, $request);

        $this->clearBruteForce((string) $user->email, $request);
    }

    /**
     * Issues a session token.
     *
     * The ability is explicit (`session`) rather than the Sanctum default `*`. That
     * makes the two token kinds mutually exclusive: a session token cannot complete
     * a 2FA challenge, and the short-lived challenge token cannot open a session.
     * Relying on `*` for sessions would mean the challenge token — which carries a
     * single ability — was the only thing distinguishing them, and any route that
     * forgot an ability check would accept either.
     *
     * The token name is bounded and sanitised: it is derived from a user agent,
     * which is attacker-controlled, and it is displayed in the session list.
     */
    public function issueToken(User $user, Request $request, string $label): string
    {
        $name = mb_substr(preg_replace('/[^\P{C}]+/u', '', $label) ?: 'session', 0, 120);

        return $user->createToken($name, ['session'])->plainTextToken;
    }

    /**
     * Assigns a system role to a membership.
     *
     * The role row is looked up by key within the tenant's scope (or platform
     * scope for platform roles), never created on demand: a typo must fail rather
     * than silently create a role that grants nothing.
     */
    public function assignRole(TenantMember $member, string $roleKey): void
    {
        $role = Role::query()
            ->where('key', $roleKey)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $member->tenant_id))
            ->first();

        if ($role === null) {
            throw new ApiException(
                ErrorCode::INTERNAL_ERROR,
                "Role [{$roleKey}] is not seeded. Run the RBAC seeder.",
                ['reason' => 'role_missing'],
            );
        }

        ModelHasRole::firstOrCreate([
            'tenant_id' => $member->tenant_id,
            'role_id' => $role->getKey(),
            'model_type' => TenantMember::class,
            'model_id' => $member->getKey(),
        ]);
    }

    private function recordFailure(string $email, string $reason, Request $request, ?User $user = null): void
    {
        $this->events->failure(AuthEvent::EVENT_FAILED_LOGIN, $email, $reason, $user, $request);

        // Count only genuine failures towards the limit. A 2FA failure is a
        // *successful* password check, and locking the account there would let an
        // attacker deny service to a user who does hold the password.
        if (str_starts_with($reason, '2fa_')) {
            return;
        }

        RateLimiter::hit($this->throttleKey($email, $request), decaySeconds: 900);
    }

    private function guardAgainstBruteForce(string $email, Request $request): void
    {
        $key = $this->throttleKey($email, $request);

        if (RateLimiter::tooManyAttempts($key, maxAttempts: 5)) {
            $seconds = RateLimiter::availableIn($key);

            throw new ApiException(
                ErrorCode::RATE_LIMITED,
                'Too many sign-in attempts. Try again in a few minutes.',
                ['reason' => 'too_many_attempts', 'retry_after_seconds' => $seconds],
            );
        }
    }

    private function clearBruteForce(string $email, Request $request): void
    {
        RateLimiter::clear($this->throttleKey($email, $request));
    }

    /**
     * Limits per (email, ip) pair.
     *
     * Keying on email alone would let one attacker lock out a victim globally;
     * keying on ip alone would let a botnet spread attempts. The pair bounds both.
     */
    private function throttleKey(string $email, Request $request): string
    {
        return 'auth:login:'.sha1($email.'|'.$request->ip());
    }

    private function dummyHash(): string
    {
        // A fixed, valid argon2id digest of a random value. Verifying against it
        // takes the same time as a real check without matching any input.
        static $hash = null;

        return $hash ??= '$argon2id$v=19$m=65536,t=4,p=1$'.base64_encode(random_bytes(16)).'$'.base64_encode(random_bytes(32));
    }

    private function invalidCredentials(): ApiException
    {
        return new ApiException(
            ErrorCode::UNAUTHENTICATED,
            'The email address or password is incorrect.',
            ['reason' => 'invalid_credentials'],
        );
    }

    public function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function deriveWorkspaceName(string $personName): string
    {
        $first = Str::of($personName)->trim()->explode(' ')->first() ?: 'My';

        return "{$first}'s workspace";
    }

    private function uniqueSlug(string $source): string
    {
        $base = Str::slug($source) ?: 'workspace';
        $slug = $base;
        $suffix = 1;

        while (Tenant::withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$suffix);
        }

        return $slug;
    }

    /**
     * Registers a new user into an *existing* tenant by invitation.
     */
    public function acceptInvitation(User $user, Tenant $tenant, string $roleKey): TenantMember
    {
        // Accepting an invitation means the user is about to *become* a member,
        // so the membership does not exist yet. The same bootstrap rule as
        // registration applies: their own `user_id` GUC is what authorises the
        // insert, and the full activation follows once the row exists.
        $this->session->focusUser($user);

        $member = TenantMember::firstOrCreate(
            ['tenant_id' => $tenant->getKey(), 'user_id' => $user->getKey()],
            ['status' => 'ACTIVE', 'joined_at' => now()],
        );

        if ($member->status !== 'ACTIVE') {
            $member->forceFill(['status' => 'ACTIVE', 'joined_at' => now()])->save();
        }

        $this->session->activate($tenant, $user);

        if (in_array($roleKey, PermissionCatalogue::tenantRoleKeys(), true)) {
            $this->assignRole($member, $roleKey);
        }

        return $member;
    }
}
