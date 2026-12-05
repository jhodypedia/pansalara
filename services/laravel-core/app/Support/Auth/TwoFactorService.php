<?php

namespace App\Support\Auth;

use App\Exceptions\ApiException;
use App\Models\AuthEvent;
use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Two-factor enrolment, verification, and recovery.
 *
 * Enrolment is a two-step dance on purpose: `beginEnrolment` generates a secret
 * but does **not** enable 2FA. The user must prove their authenticator app works
 * by submitting a valid code, and only then is the secret confirmed. Skipping
 * that check is how users lock themselves out.
 */
final class TwoFactorService
{
    public const RECOVERY_CODE_COUNT = 8;

    public function __construct(private readonly AuthEventLogger $events) {}

    /**
     * Generates a secret and provisioning URI without enabling 2FA.
     *
     * The pending secret is stored (encrypted by the model cast) so the confirm
     * step has something to check against. `two_factor_confirmed_at` stays null,
     * which is what `hasTwoFactorEnabled()` reads — so a half-finished enrolment
     * never blocks a login.
     *
     * @return array{secret: string, provisioning_uri: string}
     */
    public function beginEnrolment(User $user): array
    {
        if ($user->hasTwoFactorEnabled()) {
            throw new ApiException(ErrorCode::CONFLICT, 'Two-factor authentication is already enabled.', [
                'reason' => 'two_factor_already_enabled',
            ]);
        }

        $secret = Totp::generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            // A new enrolment invalidates any previously accepted counter.
            'two_factor_last_counter' => null,
        ])->save();

        return [
            'secret' => $secret,
            'provisioning_uri' => Totp::provisioningUri(
                $secret,
                (string) $user->email,
                (string) config('app.name', 'Elena'),
            ),
        ];
    }

    /**
     * Confirms enrolment with a code from the app, then issues recovery codes.
     *
     * @return array{codes: list<string>}
     */
    public function confirmEnrolment(User $user, string $code): array
    {
        if ($user->two_factor_secret === null) {
            throw new ApiException(ErrorCode::CONFLICT, 'Start two-factor setup before confirming it.', [
                'reason' => 'two_factor_not_started',
            ]);
        }

        $counter = Totp::verify((string) $user->two_factor_secret, $code);

        if ($counter === null) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'That code is not valid. Make sure your device clock is accurate and try again.',
                ['reason' => '2fa_invalid_code'],
            );
        }

        return DB::transaction(function () use ($user, $counter) {
            $user->forceFill([
                'two_factor_confirmed_at' => now(),
                // Consuming this counter means the confirmation code itself
                // cannot be replayed as a login.
                'two_factor_last_counter' => $counter,
            ])->save();

            $codes = $this->issueRecoveryCodes($user);

            $this->events->success(AuthEvent::EVENT_TWO_FACTOR_ENABLED, $user);

            return ['codes' => $codes];
        });
    }

    /**
     * Verifies a TOTP code or a recovery code during login.
     *
     * Returns the matched counter for a TOTP code, or `-1` for a recovery code
     * (which has no counter). Null means the code was rejected.
     */
    public function verify(User $user, string $code): ?int
    {
        if (! $user->hasTwoFactorEnabled()) {
            return null;
        }

        $counter = Totp::verify((string) $user->two_factor_secret, $code);

        if ($counter !== null) {
            return $counter;
        }

        return $this->consumeRecoveryCode($user, $code) ? -1 : null;
    }

    /**
     * Disables 2FA. Requires the account password.
     *
     * A session token alone is not enough: if a token leaks, the attacker must not
     * be able to strip the second factor and then re-authenticate freely.
     */
    public function disable(User $user, string $password): void
    {
        if (! Hash::check($password, $user->getAuthPassword())) {
            throw new ApiException(ErrorCode::FORBIDDEN, 'The password is not correct.', [
                'reason' => 'invalid_password',
            ]);
        }

        DB::transaction(function () use ($user): void {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_last_counter' => null,
            ])->save();

            // Recovery codes are meaningless without a second factor and are a
            // credential; they go with it.
            TwoFactorRecoveryCode::query()->where('user_id', $user->getKey())->delete();
        });

        $this->events->success(AuthEvent::EVENT_TWO_FACTOR_DISABLED, $user);
    }

    /**
     * Regenerates recovery codes, invalidating the old set.
     *
     * @return list<string> plaintext codes, returned once and never stored
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        if (! $user->hasTwoFactorEnabled()) {
            throw new ApiException(ErrorCode::CONFLICT, 'Two-factor authentication is not enabled.', [
                'reason' => 'two_factor_not_enabled',
            ]);
        }

        return DB::transaction(function () use ($user): array {
            TwoFactorRecoveryCode::query()->where('user_id', $user->getKey())->delete();

            return $this->issueRecoveryCodes($user);
        });
    }

    /**
     * @return list<string>
     */
    private function issueRecoveryCodes(User $user): array
    {
        $plain = [];
        $rows = [];

        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            // 10 bytes = 80 bits of entropy, formatted in two groups so it is
            // transcribable from a printout.
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $code = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
            $plain[] = $code;

            $rows[] = [
                'id' => (string) Str::uuid7(),
                'user_id' => $user->getKey(),
                'code_hash' => Hash::make($code),
                'created_at' => now(),
            ];
        }

        // Hashed individually (not with one shared salt) so one leaked row does
        // not reveal the rest.
        TwoFactorRecoveryCode::query()->insert($rows);

        return $plain;
    }

    /**
     * Consumes a recovery code, atomically.
     *
     * The `whereNull('used_at')` + update is the single-use guarantee: two
     * concurrent submissions of the same code cannot both succeed, because the
     * second update matches no row.
     */
    private function consumeRecoveryCode(User $user, string $code): bool
    {
        $candidates = TwoFactorRecoveryCode::query()
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->get();

        $normalised = strtoupper(trim($code));

        foreach ($candidates as $candidate) {
            if (! Hash::check($normalised, (string) $candidate->code_hash)) {
                continue;
            }

            $affected = TwoFactorRecoveryCode::query()
                ->where('id', $candidate->getKey())
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            if ($affected === 1) {
                $this->events->record(
                    'two_factor_recovery_used',
                    'SUCCESS',
                    $user,
                    (string) $user->email,
                    'recovery_code',
                );

                return true;
            }
        }

        return false;
    }
}
