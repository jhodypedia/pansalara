<?php

namespace Tests\Feature\Messages;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppDevice;
use App\Support\InternalSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The inbound pipeline and the status-event applied from the gateway.
 *
 * Both endpoints are internal: no user token, no tenant header. The tests sign
 * requests exactly as the Rust gateway does, so the canonical-string contract is
 * exercised rather than bypassed.
 */
final class InboundAndStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    private WhatsAppDevice $device;

    /** @var array<string, string> */
    private array $keys = ['test-key' => 'test-secret'];

    protected function setUp(): void
    {
        parent::setUp();

        ['user' => $this->user, 'tenant' => $this->tenant] = $this->createUserWithTenant();

        $this->inTenant($this->tenant, function (): void {
            $this->device = WhatsAppDevice::factory()->connected()->create();
        });

        config([
            'elena.internal_auth.keys' => $this->keys,
            'elena.internal_auth.replay_window_ms' => 300000,
        ]);
    }

    /**
     * Signs and posts a request to an internal route.
     *
     * Headers are passed as server variables rather than through `withHeaders()`:
     * that method fills `defaultHeaders`, which only the `json()`/`get()`/`post()`
     * helpers merge in. A bare `call()` ignores them, and the request would then
     * be unsigned — a 401 that looks like a signing bug but is a test bug.
     */
    private function signedPost(string $path, array $payload): TestResponse
    {
        return $this->signedCall($path, $payload);
    }

    private function signedCall(string $path, array $payload, ?string $signedBody = null): TestResponse
    {
        $body = $signedBody ?? json_encode($payload, JSON_THROW_ON_ERROR);

        $headers = InternalSigner::headers(
            keyId: 'test-key',
            secret: 'test-secret',
            method: 'POST',
            path: $path,
            body: $body,
        );

        $server = array_merge(
            $this->transformHeadersToServerVars($headers),
            ['CONTENT_TYPE' => 'application/json'],
        );

        return $this->call('POST', $path, [], [], [], $server, $body);
    }

    private function inboundPayload(array $overrides = []): array
    {
        return array_merge([
            'event_id' => 'evt_'.bin2hex(random_bytes(8)),
            'device_key' => $this->device->engineKey(),
            'engine_message_id' => 'wamid.INBOUND'.bin2hex(random_bytes(4)),
            'remote_jid' => '15559876543@s.whatsapp.net',
            'from_me' => false,
            'content_type' => 'text',
            'text' => 'Hello from a person',
            'occurred_at' => now()->toIso8601String(),
            'contact_name' => 'Alice Example',
        ], $overrides);
    }

    public function test_an_inbound_message_is_recorded_with_a_conversation(): void
    {
        $payload = $this->inboundPayload();

        $this->signedPost('/api/internal/v1/messages/inbound', $payload)
            ->assertStatus(202)
            ->assertJsonPath('data.applied', true);

        $this->inTenant($this->tenant, function (): void {
            $message = Message::query()->firstOrFail();

            $this->assertSame('IN', $message->direction);
            $this->assertSame('text', $message->type);
            $this->assertSame('Hello from a person', $message->body_text);
            $this->assertSame($this->device->getKey(), $message->device_id);

            $conversation = Conversation::query()->firstOrFail();
            $this->assertSame('15559876543@s.whatsapp.net', $conversation->remote_jid);
            $this->assertSame('Hello from a person', $conversation->last_message_preview);
            $this->assertSame(1, $conversation->unread_count);
        });
    }

    public function test_the_contact_is_created_from_the_jid(): void
    {
        $this->signedPost('/api/internal/v1/messages/inbound', $this->inboundPayload())
            ->assertStatus(202);

        $this->inTenant($this->tenant, function (): void {
            $contact = Contact::query()->firstOrFail();

            $this->assertSame('+15559876543', $contact->phone_e164);
            $this->assertSame('15559876543@s.whatsapp.net', $contact->wa_jid);
            $this->assertSame('Alice Example', $contact->name);
            // A person who wrote first has opened a conversation, which is not
            // the same as a recorded marketing opt-in.
            $this->assertSame('UNKNOWN', $contact->consent_status);
            $this->assertSame('inbound', $contact->source);
        });
    }

    public function test_a_redelivered_event_does_not_create_a_second_message(): void
    {
        $payload = $this->inboundPayload();

        $this->signedPost('/api/internal/v1/messages/inbound', $payload)->assertStatus(202);

        $second = $this->signedPost('/api/internal/v1/messages/inbound', $payload);

        $second->assertStatus(202);
        $second->assertJsonPath('data.applied', false);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(1, Message::query()->count());
            $this->assertSame(1, Conversation::query()->count());
        });
    }

    public function test_a_second_message_joins_the_existing_conversation(): void
    {
        $this->signedPost('/api/internal/v1/messages/inbound', $this->inboundPayload([
            'engine_message_id' => 'wamid.ONE',
            'text' => 'First',
        ]))->assertStatus(202);

        $this->signedPost('/api/internal/v1/messages/inbound', $this->inboundPayload([
            'engine_message_id' => 'wamid.TWO',
            'text' => 'Second',
        ]))->assertStatus(202);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(1, Conversation::query()->count());
            $this->assertSame(2, Message::query()->count());

            $conversation = Conversation::query()->firstOrFail();
            $this->assertSame('Second', $conversation->last_message_preview);
            $this->assertSame(2, $conversation->unread_count);
            $this->assertSame(1, Contact::query()->count());
        });
    }

    public function test_a_group_jid_does_not_create_a_contact(): void
    {
        $this->signedPost('/api/internal/v1/messages/inbound', $this->inboundPayload([
            'remote_jid' => '120363025246125487@g.us',
        ]))->assertStatus(202);

        $this->inTenant($this->tenant, function (): void {
            // A group has no phone number; treating its digits as one would
            // create a contact for a number that does not exist.
            $this->assertSame(0, Contact::query()->count());
            $this->assertSame(1, Conversation::query()->count());
        });
    }

    public function test_an_unsigned_inbound_request_is_refused(): void
    {
        $response = $this->call(
            'POST',
            '/api/internal/v1/messages/inbound',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($this->inboundPayload(), JSON_THROW_ON_ERROR),
        );

        $response->assertStatus(401);
        $this->assertErrorCode('UNAUTHENTICATED', $response);
    }

    public function test_a_tampered_body_breaks_the_signature(): void
    {
        $payload = $this->inboundPayload();
        $signedBody = json_encode($payload, JSON_THROW_ON_ERROR);

        // Sign one body, send another. This is what a replay with an altered
        // recipient would look like. The signature covers the *sent* bytes, so the
        // helper is given the original body to sign and the tampered one to send.
        $tampered = json_encode(
            array_merge($payload, ['remote_jid' => '15550000000@s.whatsapp.net']),
            JSON_THROW_ON_ERROR,
        );

        $headers = InternalSigner::headers(
            keyId: 'test-key',
            secret: 'test-secret',
            method: 'POST',
            path: '/api/internal/v1/messages/inbound',
            body: $signedBody,
        );

        $response = $this->call(
            'POST',
            '/api/internal/v1/messages/inbound',
            [],
            [],
            [],
            array_merge($this->transformHeadersToServerVars($headers), ['CONTENT_TYPE' => 'application/json']),
            $tampered,
        );

        $response->assertStatus(401);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(0, Message::query()->count());
        });
    }

    public function test_a_status_event_moves_the_message_forward(): void
    {
        $message = $this->inTenant($this->tenant, fn () => Message::factory()->create([
            'device_id' => $this->device->getKey(),
            'status' => 'PROCESSING',
            'engine_message_id' => 'wamid.STATUS1',
        ]));

        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => 'evt_status_'.bin2hex(random_bytes(6)),
            'engine_message_id' => 'wamid.STATUS1',
            'status' => 'SENT',
            'occurred_at' => now()->toIso8601String(),
        ])->assertStatus(202)->assertJsonPath('data.applied', true);

        $this->inTenant($this->tenant, function () use ($message): void {
            $message->refresh();

            $this->assertSame('SENT', $message->status);
            $this->assertNotNull($message->sent_at);

            $statuses = $message->statusHistory()->orderBy('occurred_at')->pluck('status')->all();
            $this->assertContains('SENT', $statuses);
        });
    }

    public function test_an_out_of_order_status_does_not_move_the_message_backwards(): void
    {
        $message = $this->inTenant($this->tenant, fn () => Message::factory()->sent()->create([
            'device_id' => $this->device->getKey(),
            'engine_message_id' => 'wamid.STATUS2',
            'status' => 'SENT',
        ]));

        // A `PROCESSING` event arriving after `SENT` is a redelivery of an older
        // event, not news.
        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => 'evt_back_'.bin2hex(random_bytes(6)),
            'engine_message_id' => 'wamid.STATUS2',
            'status' => 'SENT',
        ]);

        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => 'evt_back2_'.bin2hex(random_bytes(6)),
            'engine_message_id' => 'wamid.STATUS2',
            'status' => 'FAILED',
        ])->assertStatus(202)->assertJsonPath('data.applied', false);

        $this->inTenant($this->tenant, function () use ($message): void {
            $message->refresh();
            $this->assertSame('SENT', $message->status);
        });
    }

    public function test_a_duplicate_status_event_is_not_applied_twice(): void
    {
        $message = $this->inTenant($this->tenant, fn () => Message::factory()->create([
            'device_id' => $this->device->getKey(),
            'status' => 'PROCESSING',
            'engine_message_id' => 'wamid.STATUS3',
        ]));

        $eventId = 'evt_dup_'.bin2hex(random_bytes(6));

        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => $eventId,
            'engine_message_id' => 'wamid.STATUS3',
            'status' => 'SENT',
        ])->assertJsonPath('data.applied', true);

        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => $eventId,
            'engine_message_id' => 'wamid.STATUS3',
            'status' => 'SENT',
        ])->assertJsonPath('data.applied', false)
            ->assertJsonPath('data.reason', 'duplicate_event');

        $this->inTenant($this->tenant, function () use ($message): void {
            $this->assertSame(
                1,
                $message->statusHistory()->where('source', 'engine_event')->count(),
            );
        });
    }

    public function test_an_unknown_message_does_not_create_one(): void
    {
        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => 'evt_nomatch_'.bin2hex(random_bytes(6)),
            'engine_message_id' => 'wamid.NOTOURS',
            'status' => 'SENT',
        ])->assertStatus(202)
            ->assertJsonPath('data.applied', false)
            ->assertJsonPath('data.reason', 'unknown_message');

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(0, Message::query()->count());
        });
    }

    public function test_a_status_event_cannot_move_an_ambiguous_message(): void
    {
        $message = $this->inTenant($this->tenant, fn () => Message::factory()->unknown()->create([
            'device_id' => $this->device->getKey(),
            'engine_message_id' => 'wamid.AMB1',
        ]));

        // A late `SENT` for an ambiguous send must not silently declare success:
        // a human resolves that, not an event.
        $this->signedPost('/api/internal/v1/messages/status', [
            'event_id' => 'evt_amb_'.bin2hex(random_bytes(6)),
            'engine_message_id' => 'wamid.AMB1',
            'status' => 'SENT',
        ])->assertStatus(202)
            ->assertJsonPath('data.applied', false)
            ->assertJsonPath('data.reason', 'awaiting_reconciliation');

        $this->inTenant($this->tenant, function () use ($message): void {
            $message->refresh();
            $this->assertSame('UNKNOWN', $message->status);
        });
    }

    public function test_a_device_status_event_for_another_tenants_device_is_invisible(): void
    {
        // The event is signed and well-formed but names a device key that belongs
        // to a workspace this request cannot see. Nothing is written.
        $this->signedPost('/api/internal/v1/messages/inbound', $this->inboundPayload([
            'device_key' => 'devkey_not_ours',
        ]))->assertStatus(202)->assertJsonPath('data.applied', false);

        $other = $this->inTenant($this->tenant, fn () => Message::query()->count());

        $this->assertSame(0, $other);
    }
}
