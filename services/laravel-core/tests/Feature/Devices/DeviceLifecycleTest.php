<?php

namespace Tests\Feature\Devices;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantMember;
use App\Models\User;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppDevice;
use App\Models\WhatsAppDeviceEvent;
use App\Support\Engine\EngineClient;
use App\Support\Tenancy\TenantSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeEngineClient;
use Tests\TestCase;

/**
 * Device lifecycle: creation, plan limits, connect/disconnect, session reset.
 *
 * The question every test here is really asking: does the platform ever claim
 * something about a device that it does not know? A status column is a statement
 * about a customer's phone, so writing `CONNECTED` because an HTTP call returned
 * 202 would be a lie the UI then repeats.
 */
final class DeviceLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private FakeEngineClient $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->engine = new FakeEngineClient;
        $this->app->instance(EngineClient::class, $this->engine);
    }

    public function test_a_device_can_be_created_and_starts_at_created(): void
    {
        $account = $this->createUserWithTenant();

        $response = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Support line']);

        $response->assertStatus(201);
        $response->assertJsonPath('data.device.name', 'Support line');
        $response->assertJsonPath('data.device.status', 'CREATED');
        $response->assertJsonPath('data.device.auth_state', 'NONE');
        $response->assertJsonPath('data.device.has_stored_credentials', false);

        // Creating a device must not touch the engine: it is bookkeeping, and a
        // failure there should not stop an operator naming a device before they
        // have the phone in hand.
        $this->assertSame([], $this->engine->operations());
    }

    public function test_a_created_device_never_returns_its_engine_key(): void
    {
        $account = $this->createUserWithTenant();

        $body = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Support line'])
            ->assertStatus(201)
            ->getContent();

        // The engine handle is an internal routing key. It is not a credential, but
        // it names a session and has no business in a customer response.
        $this->assertStringNotContainsString('engine_device_key', $body);
        $this->assertStringNotContainsString('devkey_', $body);
    }

    public function test_the_device_id_returned_is_the_public_id_not_the_uuid(): void
    {
        $account = $this->createUserWithTenant();

        $id = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Support line'])
            ->json('data.device.id');

        $this->assertStringStartsWith('dev_', $id);

        $device = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDevice::query()->firstOrFail(),
            $account['user'],
        );

        $this->assertSame($device->public_id, $id);
        $this->assertNotSame($device->getKey(), $id);
    }

    public function test_a_device_is_created_with_the_configured_defaults(): void
    {
        config(['elena.devices.default_delay_ms' => 15000, 'elena.devices.default_daily_quota' => 1000]);

        $account = $this->createUserWithTenant();

        $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Defaults'])
            ->assertStatus(201)
            ->assertJsonPath('data.device.default_delay_ms', 15000)
            ->assertJsonPath('data.device.daily_quota', 1000);
    }

    public function test_free_plan_device_limit_is_enforced_at_creation(): void
    {
        $account = $this->createUserWithTenant();

        // The `free` plan allows one device.
        $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'First'])
            ->assertStatus(201);

        $response = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Second']);

        // 402, not 403: this is a billing limit, and the client should send the
        // user to the upgrade page rather than to a permission error.
        $response->assertStatus(402);
        $this->assertErrorCode('QUOTA_EXCEEDED', $response);
        $response->assertJsonPath('error.reason', 'device_limit_reached');
        $this->assertSame(1, $this->countDevices($account));
    }

    public function test_the_limit_counts_only_the_current_tenant(): void
    {
        $first = $this->createUserWithTenant(userAttributes: ['email' => 'a@example.com']);
        $second = $this->createUserWithTenant(userAttributes: ['email' => 'b@example.com']);

        $this->actingAsToken($first['user'])
            ->postJson('/api/v1/devices', ['name' => 'Mine'])
            ->assertStatus(201);

        // The second tenant must get its own allowance, not inherit the first's
        // usage. A global count would make the limit depend on other customers.
        $this->actingAsToken($second['user'])
            ->postJson('/api/v1/devices', ['name' => 'Theirs'])
            ->assertStatus(201);
    }

    public function test_a_delay_below_the_floor_is_refused(): void
    {
        $account = $this->createUserWithTenant();

        $response = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Too fast', 'default_delay_ms' => 100]);

        $response->assertStatus(422);
        // The message explains *why*, because the reason is not obvious from the
        // constraint: sending faster than this gets the customer's number banned.
        $response->assertJsonFragment(['default_delay_ms' => ['A delay below 250ms will get the number rate-limited or banned.']]);
    }

    public function test_connecting_a_device_issues_a_pairing_code_and_stops_at_initializing(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ]);

        $response->assertStatus(202);
        $response->assertJsonPath('data.pairing_code', 'ABCD-1234');
        $response->assertJsonPath('data.expires_in_s', 60);

        // The claim under test: a 202 means "we asked", so the device is
        // INITIALIZING, not CONNECTED. Anything else would be the platform
        // asserting something only the phone can decide.
        $response->assertJsonPath('data.device.status', 'INITIALIZING');
        $response->assertJsonPath('data.device.auth_state', 'PENDING');
        $response->assertJsonPath('data.device.has_stored_credentials', false);

        $this->assertSame(['pairing-code', 'connect'], $this->engine->operations());
    }

    public function test_the_pairing_code_is_never_persisted(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ])
            ->assertStatus(202);

        // A pairing code is a live credential for the customer's own WhatsApp
        // account. It must exist only in the response that handed it to a human.
        $everything = $this->inTenant($account['tenant'], function (): string {
            $device = WhatsAppDevice::query()->firstOrFail();

            return json_encode([
                $device->toArray(),
                WhatsAppConnection::query()->get()->toArray(),
                WhatsAppDeviceEvent::query()->get()->toArray(),
            ]);
        }, $account['user']);

        $this->assertStringNotContainsString('ABCD-1234', $everything);
    }

    public function test_a_connect_without_a_phone_is_refused(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", ['method' => 'pairing_code'])
            ->assertStatus(422);

        $this->assertSame([], $this->engine->operations());
    }

    public function test_qr_pairing_is_refused_while_the_observation_is_open(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", ['method' => 'qr']);

        // O1 is not closed: the ledger has not confirmed that the documented QR
        // event carries a scannable payload. Offering the option would ship a
        // button that cannot work.
        $response->assertStatus(422);
        $this->assertSame([], $this->engine->operations());
    }

    public function test_connecting_a_connected_device_is_refused(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'CONNECTED', 'auth_state' => 'AUTHENTICATED']);

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ]);

        $response->assertStatus(409);
        $this->assertErrorCode('CONFLICT', $response);

        // Refused locally, before the engine is bothered: re-pairing a working
        // device would drop a session the customer is relying on.
        $this->assertSame([], $this->engine->operations());
    }

    public function test_disconnecting_keeps_the_credentials(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'CONNECTED', 'auth_state' => 'AUTHENTICATED']);

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/disconnect");

        $response->assertOk();
        $response->assertJsonPath('data.device.status', 'DISCONNECTED');

        // The distinction that matters to a user: "stop for now" does not mean
        // "unlink my phone". A DISCONNECTED device still holds a session and
        // reconnects without re-pairing.
        $response->assertJsonPath('data.device.has_stored_credentials', true);

        $this->assertTrue($this->engine->called('disconnect'));
    }

    public function test_disconnecting_a_device_that_is_not_connected_is_refused(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'DISCONNECTED']);

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/disconnect");

        $response->assertStatus(409);
        $this->assertSame([], $this->engine->operations());
    }

    public function test_resetting_a_session_requires_the_confirmation_phrase(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'DISCONNECTED', 'auth_state' => 'AUTHENTICATED']);

        foreach ([['confirm' => true], ['confirm' => 'yes'], []] as $payload) {
            $this->actingAsToken($account['user'])
                ->postJson("/api/v1/devices/{$device->public_id}/reset-session", $payload)
                ->assertStatus(422);
        }

        // Nothing reached the engine: an unconfirmed reset must not purge a
        // customer's credentials even for a moment.
        $this->assertFalse($this->engine->called('destroy'));
        $this->assertSame('AUTHENTICATED', $this->reload($account, $device)->auth_state);
    }

    public function test_resetting_a_session_purges_it_and_requires_re_pairing(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'DISCONNECTED', 'auth_state' => 'AUTHENTICATED']);

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/reset-session", ['confirm' => 'RESET SESSION']);

        $response->assertOk();
        $response->assertJsonPath('data.device.status', 'LOGGED_OUT');
        $response->assertJsonPath('data.device.auth_state', 'NONE');
        $response->assertJsonPath('data.device.has_stored_credentials', false);

        $this->assertTrue($this->engine->called('destroy'));
    }

    public function test_a_session_reset_is_audited_with_the_previous_state(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'DISCONNECTED', 'auth_state' => 'AUTHENTICATED']);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/reset-session", ['confirm' => 'RESET SESSION'])
            ->assertOk();

        $row = app(TenantSession::class)->withoutIsolation(
            fn () => AuditLog::query()->where('action', 'device.session_reset')->first(),
        );

        $this->assertNotNull($row);
        // "Who unlinked this number, and was it linked before?" has to be
        // answerable afterwards — that is the whole point of auditing this one.
        $this->assertSame(['auth_state' => 'AUTHENTICATED'], $row->before);
        $this->assertSame(['auth_state' => 'NONE'], $row->after);
    }

    public function test_an_engine_failure_leaves_the_device_state_unchanged(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'CREATED']);

        $this->engine->failWith = $this->engine->engineUnreachable();

        $response = $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ]);

        $response->assertStatus(503);
        $this->assertErrorCode('DEPENDENCY_UNAVAILABLE', $response);

        // The critical assertion: an unreachable engine tells us nothing, so the
        // device must not have moved. Marking it INITIALIZING would make the UI
        // show progress for a request that never landed.
        $this->assertSame('CREATED', $this->reload($account, $device)->status);
    }

    public function test_a_status_refresh_records_a_transition_only_when_it_changed(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'INITIALIZING']);

        // The engine reports what it actually saw: the phone completed pairing.
        $this->engine->statusResponse = ['status' => 'CONNECTED', 'authState' => 'AUTHENTICATED'];

        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}?refresh=1")
            ->assertOk()
            ->assertJsonPath('data.device.status', 'CONNECTED')
            ->assertJsonPath('data.device.has_stored_credentials', true);

        $connections = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppConnection::query()->orderBy('occurred_at')->get(),
            $account['user'],
        );

        $this->assertCount(1, $connections);
        $this->assertSame('INITIALIZING', $connections[0]->from_status);
        $this->assertSame('CONNECTED', $connections[0]->to_status);

        // A second refresh that reports the same status must not write a second
        // row: a polling UI would otherwise fill the log with "no change".
        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}?refresh=1")
            ->assertOk();

        $this->assertSame(1, $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppConnection::query()->count(),
            $account['user'],
        ));
    }

    public function test_an_unknown_status_from_the_engine_is_discarded(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'INITIALIZING']);

        // A status string we do not know is not coerced to the nearest one we do:
        // guessing is how an invented state gets into the product.
        $this->engine->statusResponse = ['status' => 'SOME_FUTURE_STATE', 'authState' => 'AUTHENTICATED'];

        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}?refresh=1")
            ->assertOk()
            ->assertJsonPath('data.device.status', 'INITIALIZING');
    }

    public function test_a_device_from_another_tenant_is_not_found(): void
    {
        $owner = $this->createUserWithTenant(userAttributes: ['email' => 'owner@example.com']);
        $intruder = $this->createUserWithTenant(userAttributes: ['email' => 'intruder@example.com']);

        $device = $this->makeDevice($owner, ['name' => 'Support line']);

        // 404, not 403: the device does not exist from the intruder's point of
        // view, and confirming that an id exists would leak their customer list.
        foreach ([
            ['get', "/api/v1/devices/{$device->public_id}"],
            ['patch', "/api/v1/devices/{$device->public_id}"],
            ['delete', "/api/v1/devices/{$device->public_id}"],
            ['post', "/api/v1/devices/{$device->public_id}/disconnect"],
        ] as [$method, $uri]) {
            $this->actingAsToken($intruder['user'])
                ->json($method, $uri, ['name' => 'hijacked'])
                ->assertStatus(404);
        }

        $this->assertSame('Support line', $this->reload($owner, $device)->name);
    }

    public function test_the_device_list_is_confined_to_the_tenant(): void
    {
        $first = $this->createUserWithTenant(userAttributes: ['email' => 'a@example.com']);
        $second = $this->createUserWithTenant(userAttributes: ['email' => 'b@example.com']);

        $this->makeDevice($first, ['name' => 'First tenant device']);
        $this->makeDevice($second, ['name' => 'Second tenant device']);

        $names = collect(
            $this->actingAsToken($first['user'])->getJson('/api/v1/devices')->json('data.devices')
        )->pluck('name')->all();

        $this->assertSame(['First tenant device'], $names);
    }

    public function test_a_device_without_the_permission_cannot_be_created(): void
    {
        $account = $this->createUserWithTenant(roleKey: Role::VIEWER);

        $response = $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Nope']);

        $response->assertStatus(403);
        $this->assertErrorCode('FORBIDDEN', $response);
        $this->assertSame(0, $this->countDevices($account));
    }

    public function test_a_viewer_may_read_but_not_connect(): void
    {
        $owner = $this->createUserWithTenant(userAttributes: ['email' => 'owner@example.com']);
        $device = $this->makeDevice($owner);

        $viewer = $this->createUserWithTenant(roleKey: Role::VIEWER, userAttributes: ['email' => 'v@example.com']);

        $this->actingAsToken($viewer['user'])
            ->getJson("/api/v1/devices/{$device->public_id}")
            ->assertStatus(404);

        // A viewer is not a member of the owner's tenant, so the device is not
        // even visible. Within their own tenant a viewer can read:
        $ownDevice = $this->makeDevice($viewer, ['name' => 'Viewer device']);

        $this->actingAsToken($viewer['user'])
            ->getJson("/api/v1/devices/{$ownDevice->public_id}")
            ->assertOk();

        $this->actingAsToken($viewer['user'])
            ->postJson("/api/v1/devices/{$ownDevice->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ])
            ->assertStatus(403);
    }

    public function test_deleting_a_connected_device_is_refused(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'CONNECTED']);

        $response = $this->actingAsToken($account['user'])
            ->deleteJson("/api/v1/devices/{$device->public_id}");

        $response->assertStatus(409);
        $response->assertJsonPath('error.reason', 'device_connected');

        // Still live: the refusal is what was asked for, so the assertion is that
        // nothing was deleted.
        $this->assertNull($this->reload($account, $device)->deleted_at);
    }

    public function test_deleting_a_device_soft_deletes_it_and_frees_the_name(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['name' => 'Reusable']);

        $this->actingAsToken($account['user'])
            ->deleteJson("/api/v1/devices/{$device->public_id}")
            ->assertOk();

        $this->assertNotNull($this->reload($account, $device)->deleted_at);

        // The partial unique index only covers live rows, so the name is free
        // again — otherwise a deleted device would reserve its name forever.
        $this->actingAsToken($account['user'])
            ->postJson('/api/v1/devices', ['name' => 'Reusable'])
            ->assertStatus(201);
    }

    public function test_the_detail_payload_reports_unbuilt_features_as_null_not_zero(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $data = $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}")
            ->assertOk()
            ->json('data.device');

        // Queue size and current campaign arrive in Phases 5–6. Reporting 0 would
        // make the UI display "0 queued" for a feature that does not exist yet,
        // which reads as "nothing is happening" rather than "not built".
        $this->assertNull($data['queue_size']);
        $this->assertNull($data['current_campaign']);
        $this->assertNull($data['daily_usage']);
    }

    public function test_the_observations_endpoint_passes_the_engine_answer_through(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $this->engine->observationsResponse = ['observed' => ['delivery_receipts'], 'stored' => false];

        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}/observations")
            ->assertOk()
            ->assertJsonPath('data.observed', ['delivery_receipts'])
            ->assertJsonPath('data.stored', false);
    }

    public function test_every_transition_is_written_to_the_event_feed(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ])
            ->assertStatus(202);

        $events = $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDeviceEvent::query()->orderBy('occurred_at')->get(),
            $account['user'],
        );

        $this->assertCount(1, $events);
        $this->assertSame('status.changed', $events[0]->event_type);
        $this->assertSame('CREATED', $events[0]->payload['from']);
        $this->assertSame('INITIALIZING', $events[0]->payload['to']);

        // The feed is what a client re-syncs from after a dropped socket, so it
        // must never carry a credential — a replayed feed would hand one out.
        $serialised = json_encode($events[0]->payload);
        $this->assertStringNotContainsString('ABCD-1234', $serialised);
        $this->assertStringNotContainsString('15551234567', $serialised);
    }

    public function test_the_event_feed_is_readable_through_the_api(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/connect", [
                'method' => 'pairing_code',
                'phone' => '15551234567',
            ]);

        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}/events")
            ->assertOk()
            ->assertJsonPath('data.events.0.event_type', 'status.changed')
            ->assertJsonPath('data.events.0.payload.to', 'INITIALIZING');
    }

    public function test_the_connection_log_is_readable_through_the_api(): void
    {
        $account = $this->createUserWithTenant();
        $device = $this->makeDevice($account, ['status' => 'CONNECTED']);

        $this->actingAsToken($account['user'])
            ->postJson("/api/v1/devices/{$device->public_id}/disconnect")
            ->assertOk();

        $this->actingAsToken($account['user'])
            ->getJson("/api/v1/devices/{$device->public_id}/connections")
            ->assertOk()
            ->assertJsonPath('data.connections.0.from_status', 'CONNECTED')
            ->assertJsonPath('data.connections.0.to_status', 'DISCONNECTED')
            ->assertJsonPath('data.connections.0.reason', 'disconnect requested');
    }

    /**
     * @param  array{user: User, tenant: Tenant, member: TenantMember}  $account
     * @param  array<string, mixed>  $attributes
     */
    private function makeDevice(array $account, array $attributes = []): WhatsAppDevice
    {
        return $this->inTenant($account['tenant'], function () use ($attributes): WhatsAppDevice {
            return WhatsAppDevice::factory()->create($attributes);
        }, $account['user']);
    }

    /**
     * @param  array{user: User, tenant: Tenant, member: TenantMember}  $account
     */
    private function reload(array $account, WhatsAppDevice $device): WhatsAppDevice
    {
        return $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDevice::withTrashed()->where('id', $device->getKey())->firstOrFail(),
            $account['user'],
        );
    }

    /**
     * @param  array{user: User, tenant: Tenant, member: TenantMember}  $account
     */
    private function countDevices(array $account): int
    {
        return $this->inTenant(
            $account['tenant'],
            fn () => WhatsAppDevice::query()->count(),
            $account['user'],
        );
    }
}
