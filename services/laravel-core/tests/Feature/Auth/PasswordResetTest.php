<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Password reset and account-level pages.
 *
 * Reset is the most dangerous flow in the auth surface: it lets someone with
 * mailbox access take over an account. The tests therefore focus as much on what
 * must *not* happen (enumeration, token reuse, token leakage in the response) as
 * on the happy path.
 */
final class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_reset_request_never_reveals_whether_the_address_exists(): void
    {
        User::factory()->create(['email' => 'known@example.com']);

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com']);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);

        // Identical status and message. Anything else turns this endpoint into a
        // free "does this person have an account here?" oracle.
        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame($known->json('message'), $unknown->json('message'));
    }

    public function test_a_reset_request_stores_a_token_for_a_real_user_only(): void
    {
        $user = User::factory()->create(['email' => 'known@example.com']);

        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'known@example.com'])->assertOk();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        $this->assertSame($user->getKey(), DB::table('password_reset_tokens')->value('email') === 'known@example.com' ? $user->getKey() : null);
    }

    public function test_a_valid_token_resets_the_password_and_revokes_every_session(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $user->createToken('existing-device', ['session']);

        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'reset@example.com',
            'token' => $token,
            'password' => 'A-Fresh-Password-99!',
            'password_confirmation' => 'A-Fresh-Password-99!',
        ])->assertOk();

        // Asserted *before* signing in again, because a successful login issues a
        // new token — checking afterwards would pass even if the old one survived.
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->getKey())->count());

        // The new password works.
        $this->postJson('/api/v1/auth/login', [
            'email' => 'reset@example.com',
            'password' => 'A-Fresh-Password-99!',
        ])->assertOk();
    }

    public function test_a_reset_token_cannot_be_used_twice(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $token = Password::broker()->createToken($user);

        $payload = [
            'email' => 'reset@example.com',
            'token' => $token,
            'password' => 'A-Fresh-Password-99!',
            'password_confirmation' => 'A-Fresh-Password-99!',
        ];

        $this->postJson('/api/v1/auth/reset-password', $payload)->assertOk();

        // Replaying the same token must fail: it is single-use.
        $this->postJson('/api/v1/auth/reset-password', [
            ...$payload,
            'password' => 'Another-Password-99!',
            'password_confirmation' => 'Another-Password-99!',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('A-Fresh-Password-99!', $user->fresh()->getAuthPassword()));
    }

    public function test_an_invalid_token_is_refused(): void
    {
        User::factory()->create(['email' => 'reset@example.com']);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'reset@example.com',
            'token' => 'not-a-real-token',
            'password' => 'A-Fresh-Password-99!',
            'password_confirmation' => 'A-Fresh-Password-99!',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check(UserFactory::PASSWORD, User::query()->first()->getAuthPassword()));
    }

    public function test_a_weak_password_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => 'reset@example.com',
            'token' => $token,
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422);
    }

    public function test_the_email_verification_link_verifies_the_address(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'verify@example.com']);

        $this->assertNull($user->email_verified_at);

        $url = URL::temporarySignedRoute(
            'api.v1.auth.verify-email',
            now()->addMinutes(30),
            ['id' => $user->getKey(), 'hash' => sha1((string) $user->email)],
        );

        $this->getJson($url)->assertOk();

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_a_tampered_verification_link_is_refused(): void
    {
        $user = User::factory()->unverified()->create(['email' => 'verify@example.com']);

        $url = URL::temporarySignedRoute(
            'api.v1.auth.verify-email',
            now()->addMinutes(30),
            ['id' => $user->getKey(), 'hash' => 'wrong-hash'],
        );

        // The signature covers the whole URL including the hash, but a wrong hash
        // must be refused on its own merits too — otherwise a valid signature for
        // one user could verify a different one.
        $this->getJson($url)->assertStatus(403);

        $this->assertNull($user->fresh()->email_verified_at);
    }
}
