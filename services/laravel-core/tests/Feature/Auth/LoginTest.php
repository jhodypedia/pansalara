<?php

namespace Tests\Feature\Auth;

use App\Models\AuthEvent;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

final class LoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The limiter lives in the cache, which RefreshDatabase does not clear.
        RateLimiter::clear('auth:login:'.sha1('someone@example.com|127.0.0.1'));
    }

    public function test_a_valid_password_returns_a_token_that_works(): void
    {
        $user = User::factory()->create(['email' => 'someone@example.com']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'someone@example.com',
            'password' => UserFactory::PASSWORD,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.user.id', $user->getKey());
        $this->assertNotEmpty($response->json('data.token'));

        $this->withHeaders(['Authorization' => 'Bearer '.$response->json('data.token')])
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->getKey());
    }

    public function test_the_email_is_matched_case_insensitively(): void
    {
        User::factory()->create(['email' => 'someone@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'SomeOne@Example.COM',
            'password' => UserFactory::PASSWORD,
        ])->assertOk();
    }

    public function test_a_wrong_password_and_an_unknown_email_are_indistinguishable(): void
    {
        User::factory()->create(['email' => 'known@example.com']);

        $wrongPassword = $this->postJson('/api/v1/auth/login', [
            'email' => 'known@example.com',
            'password' => 'definitely-not-the-password',
        ]);

        $unknownEmail = $this->postJson('/api/v1/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'definitely-not-the-password',
        ]);

        // Same status, same code, same message: the response is not an
        // account-enumeration oracle.
        $wrongPassword->assertStatus(401);
        $unknownEmail->assertStatus(401);

        $this->assertErrorCode('UNAUTHENTICATED', $wrongPassword);
        $this->assertErrorCode('UNAUTHENTICATED', $unknownEmail);

        $this->assertSame(
            $wrongPassword->json('error.reason'),
            $unknownEmail->json('error.reason'),
        );
        $this->assertSame($wrongPassword->json('message'), $unknownEmail->json('message'));
    }

    public function test_a_failed_login_against_an_unknown_email_is_still_recorded(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'whatever-it-is',
        ])->assertStatus(401);

        // This row is the entire signal for credential stuffing; without it an
        // attack against non-existent accounts is invisible.
        $this->assertDatabaseHas('auth_events', [
            'event' => AuthEvent::EVENT_FAILED_LOGIN,
            'status' => 'FAILURE',
            'email' => 'nobody@example.com',
            'user_id' => null,
        ]);
    }

    public function test_repeated_failures_are_rate_limited(): void
    {
        User::factory()->create(['email' => 'someone@example.com']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'someone@example.com',
                'password' => 'wrong-password-'.$attempt,
            ])->assertStatus(401);
        }

        $blocked = $this->postJson('/api/v1/auth/login', [
            'email' => 'someone@example.com',
            'password' => UserFactory::PASSWORD,
        ]);

        $blocked->assertStatus(429);
        $this->assertErrorCode('RATE_LIMITED', $blocked);
    }

    public function test_a_suspended_user_with_the_right_password_is_told_they_are_suspended(): void
    {
        User::factory()->suspended()->create(['email' => 'suspended@example.com']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'suspended@example.com',
            'password' => UserFactory::PASSWORD,
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('error.reason', 'account_suspended');
    }

    public function test_a_suspended_user_with_the_wrong_password_gets_the_generic_error(): void
    {
        User::factory()->suspended()->create(['email' => 'suspended@example.com']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => 'suspended@example.com',
            'password' => 'not-the-password',
        ]);

        // Telling an attacker "suspended" before proving they own the account
        // would leak that the account exists.
        $response->assertStatus(401);
        $response->assertJsonPath('error.reason', 'invalid_credentials');
    }

    public function test_logout_revokes_only_the_token_used(): void
    {
        $user = User::factory()->create();

        $first = $user->createToken('device-one', ['session'])->plainTextToken;
        $second = $user->createToken('device-two', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$first])
            ->postJson('/api/v1/auth/logout')
            ->assertOk();

        $this->assertSame(1, $user->tokens()->count());

        $this
            ->withHeaders(['Authorization' => 'Bearer '.$first])
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        // The other session is untouched — a logout is a logout, not "revoke all".
        $this
            ->withHeaders(['Authorization' => 'Bearer '.$second])
            ->getJson('/api/v1/auth/me')
            ->assertOk();
    }

    public function test_a_login_records_the_event_and_updates_last_login(): void
    {
        $user = User::factory()->create([
            'email' => 'someone@example.com',
            'last_login_at' => null,
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'someone@example.com',
            'password' => UserFactory::PASSWORD,
        ])->assertOk();

        $this->assertNotNull($user->fresh()->last_login_at);

        $this->assertDatabaseHas('auth_events', [
            'user_id' => $user->getKey(),
            'event' => AuthEvent::EVENT_LOGIN,
            'status' => 'SUCCESS',
        ]);
    }

    public function test_the_login_history_is_visible_only_to_its_owner(): void
    {
        $owner = User::factory()->create(['email' => 'owner@example.com']);
        $other = User::factory()->create(['email' => 'other@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'owner@example.com',
            'password' => UserFactory::PASSWORD,
        ])->assertOk();

        $token = $owner->createToken('test', ['session'])->plainTextToken;

        $events = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v1/auth/login-history')
            ->assertOk()
            ->json('data.events');

        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            $this->assertNotSame($other->getKey(), $event['id']);
        }
    }
}
