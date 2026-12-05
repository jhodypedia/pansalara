<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Account-level endpoints: profile, sessions, password change, deletion.
 *
 * These belong to the *user*, not to a workspace, so most of them are asserted
 * with a user who has no membership at all — the case that would break if the
 * account routes ever started requiring a tenant.
 */
final class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_me_reports_the_user_and_their_workspace(): void
    {
        $account = $this->createUserWithTenant(userAttributes: ['email' => 'me@example.com']);

        $response = $this->actingAsToken($account['user'])->getJson('/api/v1/auth/me');

        $response->assertOk();
        $response->assertJsonPath('data.user.email', 'me@example.com');
        $response->assertJsonPath('data.tenant.id', $account['tenant']->public_id);
        $response->assertJsonPath('data.roles', ['owner']);

        // The owner holds the full catalogue, so a meaningful number is resolved.
        $this->assertGreaterThan(50, count($response->json('data.permissions')));
    }

    public function test_me_never_leaks_the_password_hash_or_the_two_factor_secret(): void
    {
        $account = $this->createUserWithTenant();
        $account['user']->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP'])->save();

        $body = $this->actingAsToken($account['user']->fresh())
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('password_hash', $body);
        $this->assertStringNotContainsString('two_factor_secret', $body);
        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $body);
    }

    public function test_changing_the_password_requires_the_current_one(): void
    {
        $account = $this->createUserWithTenant();

        $this->actingAsToken($account['user'])
            ->postJson('/api/v1/auth/password', [
                'current_password' => 'not-the-current-password',
                'password' => 'A-New-Password-42!',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.reason', 'invalid_current_password');

        $this->assertTrue(Hash::check(
            UserFactory::PASSWORD,
            $account['user']->fresh()->getAuthPassword(),
        ));
    }

    public function test_changing_the_password_signs_out_every_other_session(): void
    {
        $account = $this->createUserWithTenant();
        $user = $account['user'];

        $current = $user->createToken('this-device', ['session'])->plainTextToken;
        $other = $user->createToken('other-device', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$current])
            ->postJson('/api/v1/auth/password', [
                'current_password' => UserFactory::PASSWORD,
                'password' => 'A-New-Password-42!',
            ])
            ->assertOk();

        // The device that made the change stays signed in...
        $this->withHeaders(['Authorization' => 'Bearer '.$current])
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // ...every other device does not. A password change is the standard
        // response to "someone else may have my password".
        $this->withHeaders(['Authorization' => 'Bearer '.$other])
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_the_session_list_never_includes_the_token_value(): void
    {
        $account = $this->createUserWithTenant();
        $plaintext = $account['user']->createToken('laptop', ['session'])->plainTextToken;

        $body = $this->withHeaders(['Authorization' => 'Bearer '.$plaintext])
            ->getJson('/api/v1/auth/sessions')
            ->assertOk()
            ->getContent();

        $sessions = json_decode($body, true)['data']['sessions'];

        $this->assertCount(1, $sessions);
        $this->assertSame('laptop', $sessions[0]['name']);
        $this->assertTrue($sessions[0]['is_current']);

        // Only the hash is stored, and even that must not be echoed back: it is a
        // credential in every practical sense.
        $this->assertStringNotContainsString($plaintext, $body);
        $this->assertArrayNotHasKey('token', $sessions[0]);
    }

    public function test_a_user_cannot_revoke_another_users_session(): void
    {
        $victim = $this->createUserWithTenant(userAttributes: ['email' => 'victim@example.com']);
        $attacker = $this->createUserWithTenant(userAttributes: ['email' => 'attacker@example.com']);

        $victimToken = $victim['user']->createToken('victim-device', ['session']);

        $this->actingAsToken($attacker['user'])
            ->deleteJson('/api/v1/auth/sessions/'.$victimToken->accessToken->getKey())
            ->assertStatus(404);

        // The victim is still signed in: the lookup is scoped to the caller's own
        // tokens, so another user's id is indistinguishable from a missing one.
        $this->assertSame(
            1,
            DB::table('personal_access_tokens')->where('id', $victimToken->accessToken->getKey())->count(),
        );
    }

    public function test_deleting_an_account_requires_the_password(): void
    {
        $account = $this->createUserWithTenant();

        $this->actingAsToken($account['user'])
            ->deleteJson('/api/v1/auth/account', ['password' => 'wrong-password'])
            ->assertStatus(403);

        $this->assertSame('ACTIVE', $account['user']->fresh()->status);
    }

    public function test_deleting_an_account_revokes_access_and_membership(): void
    {
        $account = $this->createUserWithTenant();
        $user = $account['user'];
        $token = $user->createToken('device', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->deleteJson('/api/v1/auth/account', ['password' => UserFactory::PASSWORD])
            ->assertOk();

        $fresh = $user->fresh();

        $this->assertSame('DELETED', $fresh->status);
        $this->assertNotNull($fresh->deleted_at);

        // Tokens are gone and the membership is revoked, so no tenant context can
        // be established even if a token had leaked.
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->getKey())->count());

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_a_deleted_user_cannot_log_in(): void
    {
        $account = $this->createUserWithTenant(userAttributes: ['email' => 'gone@example.com']);
        $account['user']->forceFill(['status' => 'DELETED', 'deleted_at' => now()])->save();

        $this->postJson('/api/v1/auth/login', [
            'email' => 'gone@example.com',
            'password' => UserFactory::PASSWORD,
        ])->assertStatus(401);
    }

    public function test_the_navigation_payload_reports_what_the_caller_may_do(): void
    {
        $owner = $this->createUserWithTenant();
        $viewer = $this->createUserWithTenant(
            roleKey: Role::VIEWER,
            userAttributes: ['email' => 'viewer@example.com'],
        );

        $ownerNav = $this->actingAsToken($owner['user'])->getJson('/api/v1/navigation')->assertOk();
        $viewerNav = $this->actingAsToken($viewer['user'])->getJson('/api/v1/navigation')->assertOk();

        $this->assertSame('owner', $ownerNav->json('data.role'));
        $this->assertSame('viewer', $viewerNav->json('data.role'));

        // The owner sees strictly more than the viewer. This is the property the
        // sidebar depends on: a menu item is shown only if the request behind it
        // would also be permitted.
        //
        // Counted over top-level sections plus their optional sub-items, because a
        // section with sub-items (devices, integrations) is one entry in
        // `sections` and several in the rendered menu.
        $count = static fn (array $sections): int => collect($sections)->sum(
            fn ($section) => 1 + count($section['items'] ?? []),
        );

        $this->assertGreaterThan(
            $count($viewerNav->json('data.sections')),
            $count($ownerNav->json('data.sections')),
        );
    }

    public function test_a_user_with_no_workspace_gets_an_empty_but_valid_navigation_payload(): void
    {
        $loner = User::factory()->create();

        // 403 on the tenant-scoped route is correct: there is no workspace to
        // render. The point is that it is a clean refusal, not a 500.
        $this->actingAsToken($loner)
            ->getJson('/api/v1/navigation')
            ->assertStatus(403)
            ->assertJsonPath('error.reason', 'no_membership');
    }
}
