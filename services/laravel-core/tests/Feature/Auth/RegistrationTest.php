<?php

namespace Tests\Feature\Auth;

use App\Models\Role;
use App\Models\TenantMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_a_user_a_workspace_and_an_owner_membership(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ada Lovelace',
            'email' => 'Ada@Example.com',
            'password' => 'Str0ng-Passphrase-Here',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('data.user.email', 'ada@example.com');
        $response->assertJsonStructure([
            'data' => ['token', 'user' => ['id', 'name', 'email'], 'tenant' => ['id', 'name', 'slug']],
        ]);

        $user = User::query()->where('email', 'ada@example.com')->firstOrFail();

        // The email is normalised to lower case on write.
        $this->assertSame('ada@example.com', $user->email);

        // The password is an argon2id digest, and never the plaintext.
        $this->assertNotSame('Str0ng-Passphrase-Here', $user->password_hash);
        $this->assertSame('argon2id', password_get_info($user->password_hash)['algoName']);
        $this->assertTrue(Hash::check('Str0ng-Passphrase-Here', $user->password_hash));

        // Exactly one membership, ACTIVE, with the owner role.
        $membership = TenantMember::query()->where('user_id', $user->getKey())->sole();
        $this->assertSame('ACTIVE', $membership->status);
        $this->assertSame('owner', $membership->roleAssignments()->first()->role->key);

        // The token works immediately.
        $this->withHeaders(['Authorization' => 'Bearer '.$response->json('data.token')])
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.roles', ['owner']);
    }

    public function test_a_case_variant_of_a_taken_email_is_rejected(): void
    {
        User::factory()->create(['email' => 'someone@example.com']);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Other Person',
            'email' => 'SOMEONE@example.com',
            'password' => 'Str0ng-Passphrase-Here',
        ]);

        $response->assertStatus(422);
        $this->assertErrorCode('VALIDATION_ERROR', $response);
        $response->assertJsonPath('error.fields.email.0', 'An account with that email address already exists.');
    }

    public function test_a_weak_password_is_rejected_with_the_policy_reason(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'password' => 'short',
        ]);

        $response->assertStatus(422);
        $this->assertErrorCode('VALIDATION_ERROR', $response);
        $this->assertArrayHasKey('password', $response->json('error.fields'));
    }

    public function test_registration_cannot_set_its_own_status_or_tenant(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'password' => 'Str0ng-Passphrase-Here',
            // Neither of these is in the request rules, so validation strips them.
            'status' => 'SUSPENDED',
            'tenant_id' => '11111111-1111-1111-1111-111111111111',
        ]);

        $response->assertCreated();

        $user = User::query()->where('email', 'ada@example.com')->firstOrFail();
        $this->assertSame('ACTIVE', $user->status);
    }
}
