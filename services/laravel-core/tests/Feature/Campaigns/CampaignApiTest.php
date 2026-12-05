<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignDevice;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\Contact;
use App\Models\DeviceQueueState;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The campaign HTTP surface.
 *
 * ## What is worth asserting over HTTP rather than in a unit test
 *
 * Three things that only the real request path proves: the permission middleware
 * actually guards each verb, a campaign from another workspace is a 404 rather than
 * someone else's data, and `start` returns `202` — never `200` — because the work is
 * materialised and queued, not done.
 *
 * The lifecycle rules themselves are covered by `LifecycleTest`; repeating them here
 * would test the same table twice through a slower path.
 */
final class CampaignApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    private WhatsAppDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        ['user' => $this->user, 'tenant' => $this->tenant] = $this->createUserWithTenant(
            'owner',
            ['email' => 'campaign-api-'.Str::uuid().'@example.test'],
        );

        $this->inTenant($this->tenant, function (): void {
            $this->device = WhatsAppDevice::factory()->connected()->create();
        });
    }

    /**
     * A valid create payload, with overridable parts.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Spring launch',
            'description' => 'Announce the spring collection',
            'message_type' => 'text',
            'message_body' => ['text' => 'Hello {{first_name}}!'],
            'audience' => ['type' => 'all_contacts'],
            'devices' => [[
                'device_id' => $this->device->public_id,
                'delay_mode' => 'FIXED',
                'delay_min_ms' => 15_000,
                'delay_max_ms' => 15_000,
                'delay_default_ms' => 15_000,
                'daily_quota' => 200,
                'quiet_hours' => [],
            ]],
        ], $overrides);
    }

    public function test_a_campaign_can_be_created(): void
    {
        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload());

        $response->assertStatus(201);
        $response->assertJsonPath('data.campaign.name', 'Spring launch');
        $response->assertJsonPath('data.campaign.status', 'DRAFT');
        $response->assertJsonPath('data.campaign.device_count', 1);

        // The public id, not the uuid — the same rule every resource follows.
        $this->assertStringStartsWith('cmp_', $response->json('data.campaign.id'));
    }

    public function test_a_campaign_without_a_device_is_rejected(): void
    {
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload(['devices' => []]))
            ->assertStatus(422)
            // Validation details live under `error.fields`, which is the one
            // envelope every endpoint uses.
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['fields' => ['devices']]]);
    }

    public function test_a_fixed_interval_with_a_range_is_rejected(): void
    {
        // FIXED with min != max is an instruction the sampler cannot follow. The
        // database refuses it too, but a 422 says which field is wrong.
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload([
                'devices' => [[
                    'device_id' => $this->device->public_id,
                    'delay_mode' => 'FIXED',
                    'delay_min_ms' => 5_000,
                    'delay_max_ms' => 30_000,
                    'daily_quota' => 100,
                ]],
            ]))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['devices.0.delay_max_ms']]]);
    }

    public function test_an_unsupported_message_type_is_rejected(): void
    {
        // `sticker` is on the unsupported list, so a campaign for it would be one
        // the platform refuses at dispatch time — better to refuse at creation.
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload(['message_type' => 'sticker']))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['message_type']]]);
    }

    public function test_the_same_device_twice_is_rejected(): void
    {
        $device = [
            'device_id' => $this->device->public_id,
            'delay_mode' => 'FIXED',
            'delay_min_ms' => 5_000,
            'delay_max_ms' => 5_000,
            'daily_quota' => 100,
        ];

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload(['devices' => [$device, $device]]))
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['fields' => ['devices.1.device_id']]]);
    }

    public function test_a_campaign_from_another_workspace_is_a_404(): void
    {
        $mine = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        ['user' => $other, 'tenant' => $otherTenant] = $this->createUserWithTenant(
            'owner',
            ['email' => 'other-'.Str::uuid().'@example.test'],
        );

        $this->actingAsToken($other, $otherTenant->public_id)
            ->getJson("/api/v1/campaigns/{$mine}")
            ->assertStatus(404);
    }

    public function test_a_viewer_cannot_create_a_campaign(): void
    {
        ['user' => $viewer, 'tenant' => $viewerTenant] = $this->createUserWithTenant(
            'viewer',
            ['email' => 'viewer-'.Str::uuid().'@example.test'],
        );

        $this->actingAsToken($viewer, $viewerTenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->assertStatus(403);
    }

    public function test_a_viewer_can_read_campaigns(): void
    {
        ['user' => $viewer, 'tenant' => $viewerTenant] = $this->createUserWithTenant(
            'viewer',
            ['email' => 'viewer-read-'.Str::uuid().'@example.test'],
        );

        $this->actingAsToken($viewer, $viewerTenant->public_id)
            ->getJson('/api/v1/campaigns')
            ->assertStatus(200)
            ->assertJsonPath('data.campaigns', []);
    }

    public function test_a_draft_can_be_deleted(): void
    {
        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->deleteJson("/api/v1/campaigns/{$id}")
            ->assertStatus(200);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(0, Campaign::query()->count());
        });
    }

    public function test_starting_materialises_and_answers_202(): void
    {
        foreach (range(1, 3) as $n) {
            $this->inTenant($this->tenant, fn () => Contact::factory()->create([
                'phone_e164' => '+1555000000'.$n,
            ]));
        }

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        // 202, not 200: the audience was materialised and the run queued. Nothing
        // has been sent yet, and claiming otherwise would be the exact lie the
        // status ladder exists to prevent.
        $response->assertStatus(202);
        $response->assertJsonPath('data.run.total_recipients', 3);
        $response->assertJsonPath('data.run.status', 'RUNNING');

        $this->inTenant($this->tenant, function () use ($id): void {
            $campaign = Campaign::query()->where('public_id', $id)->firstOrFail();
            $run = CampaignRun::query()->where('campaign_id', $campaign->getKey())->firstOrFail();

            $this->assertSame(3, CampaignRecipient::query()->where('campaign_run_id', $run->getKey())->count());
            $this->assertSame(1, DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->count());

            // The lane is claimable immediately — the first recipient of a lane is
            // sent now, not after an interval.
            $lane = DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->first();
            $this->assertTrue($lane->next_eligible_at->lessThanOrEqualTo(now()->addSecond()));
        });
    }

    public function test_starting_a_campaign_with_no_audience_creates_an_empty_run(): void
    {
        // An empty audience is not an error: the customer may have started a
        // campaign before importing. The run completes immediately and says zero.
        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        $response->assertStatus(202);
        $response->assertJsonPath('data.run.total_recipients', 0);
    }

    public function test_pause_then_resume_round_trips(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15550000001']));

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start")
            ->assertStatus(202);

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/pause")
            ->assertStatus(200)
            ->assertJsonPath('data.campaign.status', 'PAUSED');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/resume")
            ->assertStatus(200)
            ->assertJsonPath('data.campaign.status', 'RUNNING');
    }

    public function test_cancelling_a_campaign_settles_its_recipients(): void
    {
        $this->inTenant($this->tenant, function (): void {
            foreach (range(1, 2) as $n) {
                Contact::factory()->create(['phone_e164' => '+1555000000'.$n]);
            }
        });

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.campaign.status', 'CANCELLED');

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(0, CampaignRecipient::query()->whereIn('status', ['QUEUED', 'RETRY_READY'])->count());
        });
    }

    public function test_pausing_a_campaign_that_never_ran_is_a_409(): void
    {
        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/pause")
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'no_live_run');
    }

    public function test_a_running_campaign_cannot_be_edited(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15550000001']));

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        // The template was snapshotted at materialisation, so an edit would not
        // change the live run. Refusing is clearer than silently applying it to the
        // next one.
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->putJson("/api/v1/campaigns/{$id}", $this->payload(['name' => 'Renamed']))
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'not_editable');
    }

    public function test_a_running_campaign_cannot_be_deleted(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15550000001']));

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        // The recipients cascade with the campaign, so deleting would delete the
        // record of what was sent to real people.
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->deleteJson("/api/v1/campaigns/{$id}")
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'not_a_draft');
    }

    public function test_duplicating_copies_the_devices_but_not_the_runs(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15550000001']));

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        $copy = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/duplicate")
            ->assertStatus(201)
            ->assertJsonPath('data.campaign.status', 'DRAFT')
            ->assertJsonPath('data.campaign.device_count', 1)
            ->json('data.campaign.id');

        $this->inTenant($this->tenant, function () use ($copy): void {
            $campaign = Campaign::query()->where('public_id', $copy)->firstOrFail();

            // The definition carries over; the history does not.
            $this->assertSame(0, CampaignRun::query()->where('campaign_id', $campaign->getKey())->count());
            $this->assertSame(1, CampaignDevice::query()->where('campaign_id', $campaign->getKey())->count());
            $this->assertSame(15_000, CampaignDevice::query()->where('campaign_id', $campaign->getKey())->first()->delay_min_ms);
        });
    }

    public function test_archiving_hides_a_campaign_from_the_default_list(): void
    {
        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/archive")
            ->assertStatus(200);

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns')
            ->assertStatus(200)
            ->assertJsonPath('data.campaigns', []);

        // Still readable when explicitly asked for: archived is hidden, not deleted.
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns?include_archived=1')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.campaigns');
    }

    public function test_the_preview_counts_the_audience_and_flags_unknown_placeholders(): void
    {
        $this->inTenant($this->tenant, function (): void {
            Contact::factory()->create([
                'phone_e164' => '+15550000001',
                'first_name' => 'Ada',
            ]);
            Contact::factory()->create([
                'phone_e164' => '+15550000002',
                'first_name' => 'Grace',
            ]);
        });

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload([
                // `{{nickname}}` is not in the vocabulary, so the preview must name
                // it rather than discover it recipient by recipient at send time.
                'message_body' => ['text' => 'Hi {{first_name}}, your {{nickname}} awaits'],
            ]))
            ->json('data.campaign.id');

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/preview");

        $response->assertStatus(200);
        $response->assertJsonPath('data.eligible_count', 2);
        $response->assertJsonPath('data.approximate', true);
        $response->assertJsonPath('data.personalization.unknown', ['nickname']);

        // The estimate is labelled and explains its assumptions, because a number
        // presented as a deadline will be treated as one.
        $this->assertNotEmpty($response->json('data.estimate.assumptions'));
    }

    public function test_the_recipient_log_lists_who_was_targeted(): void
    {
        $this->inTenant($this->tenant, function (): void {
            foreach (range(1, 3) as $n) {
                Contact::factory()->create(['phone_e164' => '+1555000000'.$n]);
            }
        });

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson("/api/v1/campaigns/{$id}/recipients")
            ->assertStatus(200)
            ->assertJsonCount(3, 'data.recipients')
            ->assertJsonPath('data.recipients.0.status', 'QUEUED');
    }

    public function test_statistics_report_zero_delivered(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15550000001']));

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson("/api/v1/campaigns/{$id}/statistics");

        $response->assertStatus(200);
        $response->assertJsonPath('data.statistics.total', 1);
        $response->assertJsonPath('data.statistics.delivered', 0);
        // Stated on the response itself: the ladder stops at SENT until the
        // receipt event shape is confirmed against a real device.
        $response->assertJsonPath('data.delivered_supported', false);
    }

    public function test_the_event_log_records_creation_and_start(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15550000001']));

        $id = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload())
            ->json('data.campaign.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/campaigns/{$id}/start");

        $types = collect(
            $this->actingAsToken($this->user, $this->tenant->public_id)
                ->getJson("/api/v1/campaigns/{$id}/events")
                ->assertStatus(200)
                ->json('data.events'),
        )->pluck('event_type')->all();

        $this->assertContains('created', $types);
        $this->assertContains('started', $types);
    }

    public function test_a_campaign_list_is_paginated(): void
    {
        foreach (range(1, 3) as $n) {
            $this->actingAsToken($this->user, $this->tenant->public_id)
                ->postJson('/api/v1/campaigns', $this->payload(['name' => "Campaign {$n}"]));
        }

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns?per_page=2');

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data.campaigns');
        $response->assertJsonPath('meta.pagination.total', 3);
        $response->assertJsonPath('meta.pagination.last_page', 2);
    }

    public function test_campaigns_can_be_searched_by_name(): void
    {
        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload(['name' => 'Spring launch']));

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson('/api/v1/campaigns', $this->payload(['name' => 'Winter clearance']));

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns?search=spring')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.campaigns')
            ->assertJsonPath('data.campaigns.0.name', 'Spring launch');
    }
}
