<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Auth\Totp;
use App\Support\Tenancy\TenantSession;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Proves sensitive mutations leave an audit trail, and that the trail is safe.
 *
 * Two properties are asserted throughout:
 *
 *  - **A row exists** for each sensitive action. A security control with no record
 *    of its use cannot be reviewed after an incident.
 *  - **No credential reaches the row.** The logger redacts by attribute name, and
 *    these tests feed it real secrets to prove the redaction actually fires rather
 *    than trusting that it would.
 */
final class AuditTrailTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Audit rows are tenant-less or tenant-owned depending on the action; reading
     * them back requires the same bypass a reviewer would use.
     *
     * @return Collection<int, AuditLog>
     */
    private function auditRows(): Collection
    {
        return app(TenantSession::class)->withoutIsolation(
            fn () => AuditLog::query()->orderBy('occurred_at')->get(),
        );
    }

    private function assertAudited(string $action): AuditLog
    {
        $row = $this->auditRows()->firstWhere('action', $action);

        $this->assertNotNull($row, "Expected an audit row for [{$action}].");

        return $row;
    }

    public function test_changing_a_password_is_audited_without_the_password(): void
    {
        $account = $this->createUserWithTenant();

        $this->actingAsToken($account['user'])
            ->postJson('/api/v1/auth/password', [
                'current_password' => UserFactory::PASSWORD,
                'password' => 'A-Brand-New-Password-42!',
            ])
            ->assertOk();

        $row = $this->assertAudited('account.password_changed');

        // The actor is the user themselves, and the resource is their own account.
        $this->assertSame((string) $account['user']->getKey(), $row->actor_id);
        $this->assertSame((string) $account['user']->getKey(), $row->resource_id);

        // `before`/`after` are empty here by design, but assert nothing
        // password-shaped leaked in any case.
        $this->assertStringNotContainsString('A-Brand-New-Password-42!', json_encode($row->toArray()));
        $this->assertStringNotContainsString(UserFactory::PASSWORD, json_encode($row->toArray()));
    }

    public function test_disabling_two_factor_is_audited(): void
    {
        $user = User::factory()->create();
        $enrolled = $this->createUserWithTenant(userAttributes: ['email' => 'audit2fa@example.com']);
        $user = $enrolled['user'];

        // Enrol properly so the disable path is the real one.
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/enable')
            ->assertOk();

        $code = Totp::at((string) $user->fresh()->two_factor_secret);

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/confirm', ['code' => $code])
            ->assertOk();

        $this->assertAudited('account.two_factor_enabled');

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->deleteJson('/api/v1/auth/two-factor', ['password' => UserFactory::PASSWORD])
            ->assertOk();

        $row = $this->assertAudited('account.two_factor_disabled');
        $this->assertSame((string) $user->getKey(), $row->actor_id);
    }

    public function test_regenerating_recovery_codes_is_audited_without_the_codes(): void
    {
        $account = $this->createUserWithTenant();
        $user = $account['user'];
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/enable')
            ->assertOk();

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/confirm', [
                'code' => Totp::at((string) $user->fresh()->two_factor_secret),
            ])->assertOk();

        $codes = $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->postJson('/api/v1/auth/two-factor/recovery-codes')
            ->assertOk()
            ->json('data.recovery_codes');

        $row = $this->assertAudited('account.recovery_codes_regenerated');

        // The codes are bearer credentials; not one of them may appear in the log.
        $serialised = json_encode($row->toArray());
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $serialised);
        }
    }

    public function test_revoking_a_session_is_audited(): void
    {
        $account = $this->createUserWithTenant();
        $user = $account['user'];

        $current = $user->createToken('current', ['session'])->plainTextToken;
        $other = $user->createToken('other-device', ['session']);

        $this->withHeaders(['Authorization' => 'Bearer '.$current])
            ->deleteJson('/api/v1/auth/sessions/'.$other->accessToken->getKey())
            ->assertOk();

        $row = $this->assertAudited('account.session_revoked');
        $this->assertSame((string) $other->accessToken->getKey(), $row->after['session_id']);
    }

    public function test_deleting_an_account_is_audited(): void
    {
        $account = $this->createUserWithTenant();
        $user = $account['user'];
        $token = $user->createToken('test', ['session'])->plainTextToken;

        $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->deleteJson('/api/v1/auth/account', ['password' => UserFactory::PASSWORD])
            ->assertOk();

        $row = $this->assertAudited('account.deleted');
        $this->assertSame((string) $user->getKey(), $row->resource_id);
    }

    public function test_the_redactor_strips_credential_shaped_attributes(): void
    {
        $rows = app(TenantSession::class)->withoutIsolation(fn () => app(AuditLogger::class)
            ->record(
                action: 'test.redaction',
                resourceType: 'user',
                resourceId: '00000000-0000-7000-8000-000000000000',
                before: [
                    'email' => 'before@example.com',
                    'password_hash' => '$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA',
                    'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
                ],
                after: [
                    'email' => 'after@example.com',
                    'recovery_codes' => ['abc-def'],
                    'api_token' => 'plaintext-token',
                ],
                actor: ['type' => 'system', 'id' => null],
            ));

        $serialised = json_encode($rows->toArray());

        // Non-sensitive attributes are kept: the diff is what makes the log useful.
        $this->assertStringContainsString('before@example.com', $serialised);
        $this->assertStringContainsString('after@example.com', $serialised);

        // Everything credential-shaped is gone.
        foreach ([
            '$argon2id$v=19$m=65536,t=4,p=1$c2FsdA$aGFzaA',
            'JBSWY3DPEHPK3PXP',
            'abc-def',
            'plaintext-token',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $serialised);
        }

        $this->assertStringContainsString('[redacted]', $serialised);
    }

    public function test_an_audit_row_carries_the_request_id_for_correlation(): void
    {
        $account = $this->createUserWithTenant();

        $response = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/auth/password', [
                'current_password' => UserFactory::PASSWORD,
                'password' => 'Another-New-Password-42!',
            ]);

        $response->assertOk();

        $row = $this->assertAudited('account.password_changed');

        // The point of the column: a customer quotes the request id from the error
        // envelope, and an operator can find the exact audit row it produced.
        $this->assertSame($response->json('meta.request_id'), $row->request_id);
    }
}
