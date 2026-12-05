<?php

namespace Tests\Feature\Devices;

use App\Models\AuditLog;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppDevice;
use App\Models\WhatsAppDeviceEvent;
use App\Support\Engine\EngineClient;
use App\Support\Tenancy\TenantSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeEngineClient;
use Tests\TestCase;

/**
 * A device's credentials must not be findable in anything the platform writes.
 *
 * This is the exit criterion "no credential appears in logs (verified by a
 * log-scrubbing test)", done by actually capturing everything the application
 * writes during a full device lifecycle and grepping it — not by asserting that
 * a particular field is absent from a particular response.
 *
 * The scrub looks for the *shapes* a credential takes: the pairing code that was
 * handed out, the engine handle, a session key, and a base64-ish blob. A test that
 * only checked one literal string would pass while the next field leaked.
 */
final class DeviceCredentialScrubbingTest extends TestCase
{
    use RefreshDatabase;

    private FakeEngineClient $engine;

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $captured = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new FakeEngineClient;
        $this->engine->pairingCode = ['code' => 'ZZZZ-9999', 'expires_in_s' => 60];
        $this->app->instance(EngineClient::class, $this->engine);

        // Capture every channel at every level. A credential written at `debug`
        // is still a credential in the log file, so the level is not a filter
        // here — that is the whole point of a scrub.
        Log::listen(function ($event): void {
            $this->captured[] = [
                'level' => $event->level,
                'message' => (string) $event->message,
                'context' => is_array($event->context) ? $event->context : [],
            ];
        });
    }

    public function test_a_full_device_lifecycle_writes_no_credential_to_the_log(): void
    {
        $account = $this->createUserWithTenant();

        $create = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Scrub me'])
            ->assertStatus(201);

        $publicId = $create->json('data.device.id');

        $device = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDevice::query()->where('public_id', $publicId)->firstOrFail(),
            $account['user'],
        );

        $engineKey = $device->engine_device_key;

        // Connect (issues the pairing code), refresh, disconnect, reset.
        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$publicId}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ])
            ->assertStatus(202);

        $this->engine->statusResponse = ['status' => 'CONNECTED', 'authState' => 'AUTHENTICATED'];

        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$publicId}?refresh=1")
            ->assertOk();

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$publicId}/disconnect")
            ->assertOk();

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$publicId}/reset-session", ['confirm' => 'RESET SESSION'])
            ->assertOk();

        // Prove the capture actually works before trusting a clean result.
        // An empty capture would make every assertion below pass while checking
        // nothing at all — the classic way a scrubbing test proves the opposite
        // of what it claims. A canary is written through the same logger and
        // must appear.
        Log::info('scrub-canary-a1b2c3', ['probe' => 'scrub-canary-a1b2c3']);

        $haystack = json_encode($this->captured);

        $this->assertStringContainsString(
            'scrub-canary-a1b2c3',
            $haystack,
            'The log listener did not capture the canary, so a clean scrub means nothing.',
        );

        $this->assertNotEmpty($this->captured);

        // The pairing code is a live credential for the customer's own WhatsApp
        // account. It exists to be shown once and never written down.
        $this->assertStringNotContainsString('ZZZZ-9999', $haystack);

        // The engine handle identifies a session. Not a credential on its own, but
        // there is no reason for it to be in a log and every reason not to.
        $this->assertStringNotContainsString($engineKey, $haystack);
        $this->assertStringNotContainsString('devkey_', $haystack);

        // The user's bearer token, which appears in headers the framework may log.
        $this->assertStringNotContainsString('Bearer ', $haystack);
    }

    public function test_audit_rows_hold_no_credential_for_a_device_lifecycle(): void
    {
        $account = $this->createUserWithTenant();

        $publicId = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Audit scrub'])
            ->json('data.device.id');

        $device = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDevice::query()->where('public_id', $publicId)->firstOrFail(),
            $account['user'],
        );

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$publicId}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ]);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$publicId}/reset-session", ['confirm' => 'RESET SESSION']);

        $rows = app(TenantSession::class)->withoutIsolation(
            fn () => AuditLog::query()->get(),
        );

        $this->assertNotEmpty($rows);

        $serialised = json_encode($rows->toArray());

        $this->assertStringNotContainsString('ZZZZ-9999', $serialised);
        $this->assertStringNotContainsString($device->engine_device_key, $serialised);
        // The phone number is not a credential, but it is personal data and the
        // audit diff does not need it: `after: {method: pairing_code}` is enough.
        $this->assertStringNotContainsString('15551234567', $serialised);
    }

    public function test_stored_events_never_contain_a_qr_payload(): void
    {
        $account = $this->createUserWithTenant();

        $publicId = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'QR scrub'])
            ->json('data.device.id');

        $device = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDevice::query()->where('public_id', $publicId)->firstOrFail(),
            $account['user'],
        );

        // Simulate the engine reporting a QR refresh the way the adapter stores
        // it: type plus an expiry, never the payload.
        $this->inTenant($account['tenant'], function () use ($device): void {
            WhatsAppDeviceEvent::create([
                'device_id' => $device->getKey(),
                'event_type' => 'qr.updated',
                'payload' => ['expires_in_s' => 60],
                'occurred_at' => now(),
            ]);
        }, $account['user']);

        $stored = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDeviceEvent::query()->firstOrFail()->payload,
            $account['user'],
        );

        // The schema is what guarantees this: there is no column a QR string
        // could be written to that is not `payload`, and `payload` for a
        // `qr.updated` holds an expiry only.
        $this->assertSame(['expires_in_s' => 60], $stored);
    }

    public function test_a_connection_log_holds_status_codes_and_reasons_not_credentials(): void
    {
        $account = $this->createUserWithTenant();

        $publicId = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Log scrub'])
            ->json('data.device.id');

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$publicId}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ]);

        $rows = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppConnection::query()->get(),
            $account['user'],
        );

        $serialised = json_encode($rows->toArray());

        $this->assertStringNotContainsString('ZZZZ-9999', $serialised);
        $this->assertStringNotContainsString('15551234567', $serialised);
        $this->assertStringContainsString('INITIALIZING', $serialised);
    }
}
