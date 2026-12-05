<?php

namespace Tests\Feature\Auth;

use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use App\Support\Auth\Totp;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TwoFactorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The current TOTP code for a user's secret.
     */
    private function codeFor(User $user, ?int $timestamp = null): string
    {
        return Totp::at((string) $user->fresh()->two_factor_secret, $timestamp);
    }

    /**
     * Enrols a user and returns the recovery codes.
     *
     * @return list<string>
     */
    private function enrol(User $user): array
    {
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $begin = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/enable')
            ->assertOk();

        $this->assertNotEmpty($begin->json('data.secret'));
        $this->assertStringStartsWith('otpauth://totp/', $begin->json('data.provisioning_uri'));

        $confirm = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/confirm', ['code' => $this->codeFor($user)])
            ->assertOk();

        return $confirm->json('data.recovery_codes');
    }

    public function test_enrolment_does_not_enable_two_factor_until_a_code_is_confirmed(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/enable')
            ->assertOk();

        // A half-finished enrolment must not lock the user out: the secret exists,
        // but `confirmed_at` is null, so login still only needs the password.
        $this->assertNotNull($user->fresh()->two_factor_secret);
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_confirming_with_a_wrong_code_leaves_two_factor_disabled(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/enable')
            ->assertOk();

        $response = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/confirm', ['code' => '000000']);

        $response->assertStatus(422);
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
        $this->assertSame(0, TwoFactorRecoveryCode::query()->count());
    }

    public function test_confirmation_returns_eight_recovery_codes_and_enables_two_factor(): void
    {
        $user = User::factory()->create();

        $codes = $this->enrol($user);

        $this->assertCount(8, $codes);
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        // Only hashes are stored: the plaintext must never be recoverable from
        // the database.
        foreach (TwoFactorRecoveryCode::query()->get() as $row) {
            $this->assertNotContains($row->code_hash, $codes);
            $this->assertStringStartsWith('$argon2id$', $row->code_hash);
        }
    }

    public function test_login_returns_a_challenge_instead_of_a_token_once_two_factor_is_on(): void
    {
        $user = User::factory()->create(['email' => 'twofactor@example.com']);
        $this->enrol($user);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.two_factor_required', true);
        $this->assertNull($response->json('data.token'));
        $this->assertNotEmpty($response->json('data.challenge_token'));
    }

    public function test_the_challenge_token_cannot_reach_a_normal_endpoint(): void
    {
        $user = User::factory()->create(['email' => 'twofactor@example.com']);
        $this->enrol($user);

        $challenge = $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->json('data.challenge_token');

        // The challenge token is a bearer credential; if it opened a session it
        // would be a complete bypass of the second factor.
        $this->withHeaders(['Authorization' => 'Bearer '.$challenge])
            ->getJson('/api/v1/auth/me')
            ->assertStatus(403);
    }

    public function test_a_valid_code_completes_the_login_and_returns_a_token(): void
    {
        $user = User::factory()->create(['email' => 'twofactor@example.com']);
        $this->enrol($user);

        $challenge = $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->json('data.challenge_token');

        // One step forward: the confirmation code consumed the current counter,
        // and replaying it is refused by design.
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$challenge])
            ->postJson('/api/v1/auth/two-factor-challenge', [
                'code' => Totp::at((string) $user->fresh()->two_factor_secret, time() + 30),
            ]);

        $response->assertOk();
        $this->assertNotEmpty($response->json('data.token'));

        $this
            ->withHeaders(['Authorization' => 'Bearer '.$response->json('data.token')])
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.two_factor_enabled', true);
    }

    public function test_the_same_totp_code_cannot_be_replayed(): void
    {
        $user = User::factory()->create(['email' => 'twofactor@example.com']);
        $this->enrol($user);

        $secret = (string) $user->fresh()->two_factor_secret;
        $code = Totp::at($secret, time() + 30);

        $firstChallenge = $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->json('data.challenge_token');

        $this->withHeaders(['Authorization' => 'Bearer '.$firstChallenge])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => $code])
            ->assertOk();

        $secondChallenge = $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->json('data.challenge_token');

        // Same code, second use: refused. Without this a code captured over a
        // shoulder stays valid for its whole 30s window plus drift.
        $replay = $this->withHeaders(['Authorization' => 'Bearer '.$secondChallenge])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => $code]);

        $replay->assertStatus(401);
        $replay->assertJsonPath('error.reason', '2fa_code_replayed');
    }

    public function test_a_recovery_code_works_once_and_only_once(): void
    {
        $user = User::factory()->create(['email' => 'twofactor@example.com']);
        $codes = $this->enrol($user);

        $challenge = fn () => $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->json('data.challenge_token');

        $first = $this->withHeaders(['Authorization' => 'Bearer '.$challenge()])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => $codes[0]]);

        $first->assertOk();
        $this->assertNotEmpty($first->json('data.token'));

        $second = $this->withHeaders(['Authorization' => 'Bearer '.$challenge()])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => $codes[0]]);

        $second->assertStatus(401);

        // A *different* code still works — consuming one must not burn the set.
        $this->withHeaders(['Authorization' => 'Bearer '.$challenge()])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => $codes[1]])
            ->assertOk();
    }

    public function test_a_wrong_code_counts_as_a_failure_but_does_not_lock_the_password(): void
    {
        $user = User::factory()->create(['email' => 'twofactor@example.com']);
        $this->enrol($user);

        $challenge = $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->json('data.challenge_token');

        $this->withHeaders(['Authorization' => 'Bearer '.$challenge])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => '123456'])
            ->assertStatus(401);

        $this->assertDatabaseHas('auth_events', [
            'user_id' => $user->getKey(),
            'reason' => '2fa_invalid_code',
            'status' => 'FAILURE',
        ]);

        // The password was correct; a wrong 2FA code must not be counted toward
        // the password throttle, or an attacker could deny service to a user who
        // does hold the password.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'twofactor@example.com',
            'password' => UserFactory::PASSWORD,
        ])->assertOk();
    }

    public function test_disabling_two_factor_requires_the_password(): void
    {
        $user = User::factory()->create();
        $this->enrol($user);

        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->deleteJson('/api/v1/auth/two-factor', ['password' => 'wrong-password'])
            ->assertStatus(403);

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->deleteJson('/api/v1/auth/two-factor', ['password' => UserFactory::PASSWORD])
            ->assertOk();

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
        $this->assertNull($user->fresh()->two_factor_secret);

        // Recovery codes are a credential with no purpose once the factor is gone.
        $this->assertSame(0, TwoFactorRecoveryCode::query()->count());
    }

    public function test_regenerating_recovery_codes_invalidates_the_old_set(): void
    {
        $user = User::factory()->create();
        $old = $this->enrol($user);

        $token = $user->createToken('test', ['session'])->plainTextToken;

        $new = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/recovery-codes')
            ->assertOk()
            ->json('data.recovery_codes');

        $this->assertCount(8, $new);
        $this->assertNotEquals($old, $new);

        // An old code must no longer authenticate.
        $challenge = $user->createToken('2fa-challenge', ['two-factor-challenge'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$challenge])
            ->postJson('/api/v1/auth/two-factor-challenge', ['code' => $old[0]])
            ->assertStatus(401);
    }

    public function test_enrolling_twice_is_refused(): void
    {
        $user = User::factory()->create();
        $this->enrol($user);

        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/enable')
            ->assertStatus(409);
    }
}
