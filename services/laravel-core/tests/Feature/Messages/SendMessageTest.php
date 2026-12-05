<?php

namespace Tests\Feature\Messages;

use App\Exceptions\ApiException;
use App\Models\Contact;
use App\Models\ContactSuppression;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppDevice;
use App\Support\ErrorCode;
use App\Support\Messaging\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The send intent chain, end to end over HTTP.
 *
 * These exercise the real routes, the real middleware and the real database. The
 * only substituted piece is the outbound HTTP call to the gateway, which is faked
 * so the tests can assert what the API claims without needing a running gateway —
 * and, more importantly, so a test can make the gateway say "UNKNOWN" and check
 * that the platform does not retry.
 */
final class SendMessageTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    private WhatsAppDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        ['user' => $this->user, 'tenant' => $this->tenant] = $this->createUserWithTenant('owner', ['email' => 'owner-'.Str::uuid().'@example.test']);

        $this->inTenant($this->tenant, function (): void {
            // The workspace is set up to allow an unsolicited first message, so the
            // tests that are about the send path do not have to create a consent
            // record first. The tests that *are* about consent turn the requirement
            // back on explicitly, which is the direction that matters: the default
            // is the safe one and it is asserted on its own.
            $this->tenant->forceFill(['settings' => ['require_consent' => false]])->save();

            $this->device = WhatsAppDevice::factory()->connected()->create();
        });
    }

    /**
     * Points the gateway at a fake that answers with the given outcome.
     */
    private function fakeGateway(string $outcome = 'SENT', ?string $engineMessageId = null, int $status = 202): void
    {
        Http::fake([
            '*/internal/v1/messages' => Http::response([
                'success' => true,
                'data' => [
                    'command_id' => 'cmd',
                    'engine_message_id' => $engineMessageId ?? ($outcome === 'SENT' ? 'wamid.TEST' : null),
                    'outcome' => $outcome,
                ],
            ], $status),
        ]);
    }

    public function test_a_text_send_is_accepted_and_queued(): void
    {
        $this->fakeGateway();

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Hello from Elena',
            ]);

        $response->assertStatus(202);
        $response->assertJsonPath('data.message.status', 'PROCESSING');
        $response->assertJsonPath('data.message.direction', 'OUT');

        // The response must not claim the message was sent: the engine accepted it,
        // nothing more is known.
        $this->assertNotSame('SENT', $response->json('data.message.status'));
    }

    public function test_the_message_and_its_history_are_persisted(): void
    {
        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Persisted',
            ])
            ->assertStatus(202);

        $this->inTenant($this->tenant, function (): void {
            $message = Message::query()->firstOrFail();

            $this->assertSame('OUT', $message->direction);
            $this->assertSame('text', $message->type);
            $this->assertSame('+15551234567', $message->to_phone_e164);
            $this->assertSame('Persisted', $message->body_text);
            $this->assertNotNull($message->public_id);
            $this->assertStringStartsWith('msg_', $message->public_id);

            // The history starts at QUEUED: the platform's acceptance of the
            // intent, before any transmission was attempted. It then records the
            // gateway's acceptance as PROCESSING — never SENT, which the platform
            // has not observed.
            $statuses = $message->statusHistory()
                ->orderBy('occurred_at')
                ->orderBy('id')
                ->pluck('status')
                ->all();

            $this->assertSame('QUEUED', $statuses[0]);
            $this->assertSame('PROCESSING', $statuses[1]);
        });
    }

    public function test_an_unknown_device_is_a_404_not_another_tenants_device(): void
    {
        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => 'dev_DOESNOTEXIST',
                'to' => '+15551234567',
                'text' => 'Hello',
            ])
            ->assertStatus(404);
    }

    public function test_a_device_from_another_tenant_is_a_404(): void
    {
        ['user' => $otherUser, 'tenant' => $otherTenant] = $this->createUserWithTenant('owner', ['email' => 'owner-'.Str::uuid().'@example.test']);

        $otherDevice = $this->inTenant($otherTenant, fn () => WhatsAppDevice::factory()->connected()->create());

        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $otherDevice->public_id,
                'to' => '+15551234567',
                'text' => 'Hello',
            ])
            ->assertStatus(404);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(0, Message::query()->count());
        });
    }

    public function test_an_unconnected_device_is_refused_with_a_fixable_reason(): void
    {
        $device = $this->inTenant($this->tenant, fn () => WhatsAppDevice::factory()->create());

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $device->public_id,
                'to' => '+15551234567',
                'text' => 'Hello',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', ErrorCode::DEVICE_NOT_CONNECTED);

        Http::assertNothingSent();
    }

    public function test_an_opted_out_contact_is_refused(): void
    {
        $this->inTenant($this->tenant, function (): void {
            Contact::factory()->optedOut()->create(['phone_e164' => '+15551234567']);
        });

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Hello',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'recipient_opted_out');

        Http::assertNothingSent();
    }

    public function test_a_suppressed_number_is_refused_even_when_consent_is_recorded(): void
    {
        $this->inTenant($this->tenant, function (): void {
            Contact::factory()->optedIn()->create(['phone_e164' => '+15551234567']);
            ContactSuppression::create([
                'phone_e164' => '+15551234567',
                'reason' => 'complaint',
            ]);
        });

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Hello',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'recipient_suppressed');
    }

    public function test_consent_is_required_by_default_for_an_unknown_number(): void
    {
        // The workspace has never set `require_consent`, so the safe default
        // applies. This is the behaviour a brand-new tenant gets without doing
        // anything, which is exactly why it is asserted separately.
        $this->inTenant($this->tenant, function (): void {
            $this->tenant->forceFill(['settings' => []])->save();
        });

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15559876543',
                'text' => 'Hello',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'recipient_not_consented');
    }

    public function test_consent_can_be_waived_by_workspace_setting(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $this->tenant->forceFill(['settings' => ['require_consent' => false]])->save();
        });

        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15559876543',
                'text' => 'Hello',
            ])
            ->assertStatus(202);
    }

    public function test_a_phone_number_without_a_country_code_is_refused(): void
    {
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '07700900123',
                'text' => 'Hello',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.reason', 'country_required');
    }

    public function test_a_national_number_resolves_against_the_workspace_country(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $this->tenant->forceFill(['settings' => [
                'require_consent' => false,
                'default_country' => 'GB',
            ]])->save();
        });

        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '07700 900123',
                'text' => 'Hello',
            ])
            ->assertStatus(202);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame('+447700900123', Message::query()->firstOrFail()->to_phone_e164);
        });
    }

    public function test_an_empty_text_is_rejected_by_validation(): void
    {
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => '',
            ])
            ->assertStatus(422);
    }

    public function test_the_monthly_plan_limit_is_enforced(): void
    {
        // The free plan allows 1000 messages a month. Fill it exactly.
        $this->inTenant($this->tenant, function (): void {
            for ($i = 0; $i < 1000; $i++) {
                Message::factory()->sent()->create([
                    'device_id' => $this->device->getKey(),
                    'created_at' => now()->startOfMonth()->addMinutes($i),
                ]);
            }
        });

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Over the limit',
            ])
            ->assertStatus(402)
            ->assertJsonPath('error.code', ErrorCode::QUOTA_EXCEEDED)
            ->assertJsonPath('error.reason', 'message_month_limit_reached');
    }

    public function test_the_device_daily_quota_is_enforced_independently(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $this->device->forceFill(['daily_quota' => 2])->save();

            for ($i = 0; $i < 2; $i++) {
                Message::factory()->sent()->create(['device_id' => $this->device->getKey()]);
            }
        });

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Over the daily limit',
            ])
            ->assertStatus(402)
            ->assertJsonPath('error.reason', 'device_daily_quota_reached');
    }

    public function test_an_idempotency_key_replays_the_first_response(): void
    {
        $this->fakeGateway();

        $payload = [
            'device_id' => $this->device->public_id,
            'to' => '+15551234567',
            'text' => 'Only once',
        ];

        $headers = ['Idempotency-Key' => 'key-abc-123'];

        $first = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->withHeaders($headers)
            ->postJson('/api/v1/messages/send-text', $payload);

        $first->assertStatus(202);

        $second = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->withHeaders($headers)
            ->postJson('/api/v1/messages/send-text', $payload);

        $second->assertStatus(202);

        $this->assertSame(
            $first->json('data.message.id'),
            $second->json('data.message.id'),
            'a replayed idempotency key must return the first message, not create a second',
        );

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(1, Message::query()->count());
        });
    }

    public function test_reusing_an_idempotency_key_with_a_different_body_is_a_conflict(): void
    {
        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->withHeaders(['Idempotency-Key' => 'key-conflict'])
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'First body',
            ])
            ->assertStatus(202);

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->withHeaders(['Idempotency-Key' => 'key-conflict'])
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Different body',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', ErrorCode::IDEMPOTENCY_CONFLICT);
    }

    public function test_an_ambiguous_gateway_outcome_leaves_the_message_unknown_and_opens_a_task(): void
    {
        Http::fake([
            '*/internal/v1/messages' => Http::response([
                'success' => true,
                'data' => [
                    'command_id' => 'cmd',
                    'engine_message_id' => null,
                    'outcome' => 'UNKNOWN',
                    'detail' => 'ENGINE_UNREACHABLE',
                ],
            ], 202),
        ]);

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Maybe sent',
            ]);

        $response->assertStatus(202);
        $response->assertJsonPath('data.message.status', 'UNKNOWN');

        $this->inTenant($this->tenant, function (): void {
            $message = Message::query()->firstOrFail();

            $this->assertSame('UNKNOWN', $message->status);
            $this->assertSame('AMBIGUOUS', $message->failure_class);
            $this->assertNotNull($message->reconciliationTask);
            $this->assertSame('OPEN', $message->reconciliationTask->status);
        });
    }

    public function test_a_gateway_refusal_marks_the_message_failed(): void
    {
        Http::fake([
            '*/internal/v1/messages' => Http::response([
                'success' => false,
                'message' => 'Device is not connected.',
                'error' => ['code' => ErrorCode::DEVICE_NOT_CONNECTED],
            ], 409),
        ]);

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Refused',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.message.status', 'FAILED');

        $this->inTenant($this->tenant, function (): void {
            $message = Message::query()->firstOrFail();
            $this->assertSame('FAILED', $message->status);
            $this->assertSame('PRE_TRANSMISSION', $message->failure_class);
            $this->assertNotNull($message->failed_at);
        });
    }

    public function test_a_connection_failure_to_the_gateway_is_unknown_not_failed(): void
    {
        Http::fake([
            '*/internal/v1/messages' => Http::failedConnection('Connection refused'),
        ]);

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Maybe sent',
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.message.status', 'UNKNOWN');
    }

    public function test_an_unsupported_message_type_is_refused_with_its_limitation(): void
    {
        // The public API has no `send-sticker` route at all; this asserts the
        // service-level refusal that the capability document advertises.
        $service = app(MessageService::class);

        try {
            $this->inTenant($this->tenant, function () use ($service): void {
                $service->send($this->device, [
                    'type' => 'sticker',
                    'to' => '+15551234567',
                ]);
            });

            $this->fail('A sticker send should have been refused.');
        } catch (ApiException $e) {
            $this->assertSame(ErrorCode::UNSUPPORTED_CAPABILITY, $e->errorCode);
            $this->assertSame('L3.2', substr((string) $e->details['limitation_ref'], -4));
        }
    }

    public function test_the_capability_document_reports_delivery_as_unsupported(): void
    {
        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/messages/capabilities');

        $response->assertOk();
        $response->assertJsonPath('data.delivered_supported', false);
        $response->assertJsonPath('data.read_supported', false);
        $this->assertContains('text', $response->json('data.supported'));
        $this->assertArrayHasKey('sticker', $response->json('data.refused'));
    }

    public function test_a_user_without_the_send_permission_cannot_send(): void
    {
        ['user' => $viewer, 'tenant' => $viewerTenant] = $this->createUserWithTenant('viewer', ['email' => 'viewer-'.Str::uuid().'@example.test']);

        $this->actingAsToken($viewer, $viewerTenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Hello',
            ])
            ->assertStatus(403);
    }

    public function test_the_message_log_is_tenant_scoped(): void
    {
        $this->fakeGateway();

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Mine',
            ])
            ->assertStatus(202);

        $list = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/messages');

        $list->assertOk();
        $this->assertCount(1, $list->json('data.messages'));

        // A different workspace sees nothing, even though it asks the same way.
        ['user' => $other, 'tenant' => $otherTenant] = $this->createUserWithTenant('owner', ['email' => 'owner-'.Str::uuid().'@example.test']);

        $otherList = $this->actingAsToken($other, $otherTenant->public_id)->getJson('/api/v1/messages');

        $otherList->assertOk();
        $this->assertCount(0, $otherList->json('data.messages'));
    }

    public function test_a_message_from_another_tenant_is_a_404(): void
    {
        $this->fakeGateway();

        $created = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/messages/send-text', [
                'device_id' => $this->device->public_id,
                'to' => '+15551234567',
                'text' => 'Mine',
            ]);

        $publicId = $created->json('data.message.id');

        ['user' => $other, 'tenant' => $otherTenant] = $this->createUserWithTenant('owner', ['email' => 'owner-'.Str::uuid().'@example.test']);

        $this->actingAsToken($other, $otherTenant->public_id)
            ->getJson('/api/v1/messages/'.$publicId)
            ->assertStatus(404);
    }
}
