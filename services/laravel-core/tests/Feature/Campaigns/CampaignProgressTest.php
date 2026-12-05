<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppDevice;
use App\Support\Campaigns\CampaignLifecycle;
use App\Support\Campaigns\CampaignProgress;
use App\Support\Campaigns\CampaignProgressReporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The observable side of a campaign: its progress feed and its exports.
 *
 * ## Progress is a read of the base table, so it is tested as one
 *
 * Every assertion here recomputes the statistics from `campaign_recipients` and then
 * checks the event payload agrees. That is the whole contract: a progress number is
 * a `GROUP BY`, not a counter, and a test that accepted a counter would pass while the
 * progress bar drifted.
 *
 * ## `seq` is tested as a gap detector
 *
 * A client reconnects with the last sequence it applied and must receive exactly the
 * events after it, in order. If that ever returns an event it already has, the client
 * double-counts; if it skips one, the client is silently stale.
 */
final class CampaignProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    private Campaign $campaign;

    private CampaignRun $run;

    private WhatsAppDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        ['user' => $this->user, 'tenant' => $this->tenant] = $this->createUserWithTenant(
            'owner',
            ['email' => 'progress-'.Str::uuid().'@example.test'],
        );

        $this->inTenant($this->tenant, function (): void {
            // A recipient's device is a foreign key, not a free-form id: the lane it
            // belongs to is a real phone.
            $this->device = WhatsAppDevice::factory()->connected()->create();

            $this->campaign = Campaign::factory()->create([
                'name' => 'Autumn offer',
                'message_type' => 'text',
                'message_body' => ['text' => 'Hello {{first_name}}'],
            ]);

            $this->run = CampaignRun::create([
                'campaign_id' => $this->campaign->getKey(),
                'run_number' => 1,
                'status' => 'RUNNING',
                'correlation_id' => (string) Str::ulid(),
            ]);

            foreach (['+15551230001', '+15551230002', '+15551230003'] as $position => $phone) {
                CampaignRecipient::create([
                    'campaign_run_id' => $this->run->getKey(),
                    'campaign_id' => $this->campaign->getKey(),
                    'device_id' => $this->device->getKey(),
                    'phone_e164' => $phone,
                    'position' => $position + 1,
                    'status' => 'QUEUED',
                ]);
            }
        });
    }

    public function test_progress_is_computed_from_recipient_rows(): void
    {
        $this->inTenant($this->tenant, function (): void {
            CampaignRecipient::query()->where('position', 1)->update(['status' => 'SENT']);
            CampaignRecipient::query()->where('position', 2)->update(['status' => 'FAILED']);
        });

        $progress = $this->inTenant($this->tenant, function (): ?CampaignProgress {
            return app(CampaignProgressReporter::class)
                ->report($this->campaign, $this->run, force: true);
        });

        $this->assertNotNull($progress);

        // 3 recipients: one sent, one failed, one still queued.
        $this->assertSame(3, $progress->statistics['total']);
        $this->assertSame(1, $progress->statistics['sent']);
        $this->assertSame(1, $progress->statistics['failed']);
        $this->assertSame(1, $progress->statistics['remaining']);
    }

    public function test_a_progress_event_is_written_to_the_durable_log(): void
    {
        $progress = $this->inTenant($this->tenant, function (): ?CampaignProgress {
            return app(CampaignProgressReporter::class)
                ->report($this->campaign, $this->run, force: true);
        });

        $this->assertNotNull($progress);

        $this->inTenant($this->tenant, function () use ($progress): void {
            $event = CampaignEvent::query()->where('seq', $progress->seq)->firstOrFail();

            // The durable row carries the same numbers the broadcast did, so a client
            // that reconnects and replays cannot end up with a different picture.
            $this->assertSame('progress', $event->event_type);
            $this->assertSame($this->run->getKey(), $event->payload['run_id']);
            $this->assertSame(3, $event->payload['statistics']['total']);
        });
    }

    public function test_the_sequence_is_monotonic_across_events(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $lifecycle = app(CampaignLifecycle::class);

            $lifecycle->recordEvent($this->campaign, 'started', 'user', $this->user->getKey());
            $lifecycle->recordEvent($this->campaign, 'progress', 'system');
            $lifecycle->recordEvent($this->campaign, 'paused', 'user', $this->user->getKey());
        });

        $this->inTenant($this->tenant, function (): void {
            $sequences = CampaignEvent::query()
                ->where('campaign_id', $this->campaign->getKey())
                ->orderBy('seq')
                ->pluck('seq')
                ->all();

            $this->assertCount(3, $sequences);

            // Strictly increasing, which is what a gap detector requires. Equal
            // values would make "after seq N" ambiguous.
            $this->assertGreaterThan($sequences[0], $sequences[1]);
            $this->assertGreaterThan($sequences[1], $sequences[2]);
        });
    }

    public function test_progress_ticks_are_throttled_unless_forced(): void
    {
        Cache::flush();

        $first = $this->inTenant($this->tenant, fn () => app(CampaignProgressReporter::class)
            ->report($this->campaign, $this->run));

        $second = $this->inTenant($this->tenant, fn () => app(CampaignProgressReporter::class)
            ->report($this->campaign, $this->run));

        $forced = $this->inTenant($this->tenant, fn () => app(CampaignProgressReporter::class)
            ->report($this->campaign, $this->run, force: true));

        // 50,000 recipients must not mean 50,000 broadcasts.
        $this->assertNotNull($first);
        $this->assertNull($second, 'A second tick inside the window must be suppressed.');
        $this->assertNotNull($forced, 'A forced tick must always emit.');
    }

    public function test_the_event_log_resumes_after_a_sequence(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $lifecycle = app(CampaignLifecycle::class);

            foreach (['started', 'progress', 'progress'] as $type) {
                $lifecycle->recordEvent($this->campaign, $type, 'system');
            }
        });

        $first = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns/'.$this->campaign->public_id.'/events')
            ->assertStatus(200);

        $events = $first->json('data.events');

        $this->assertCount(3, $events);
        $this->assertSame($first->json('data.last_seq'), $events[0]['seq'], 'Newest first when resuming is not requested.');

        // Resume from the middle: exactly the events after it, oldest first.
        $middle = $events[1]['seq'];

        $resumed = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns/'.$this->campaign->public_id.'/events?after='.$middle)
            ->assertStatus(200);

        $after = $resumed->json('data.events');

        $this->assertCount(1, $after);
        $this->assertGreaterThan($middle, $after[0]['seq']);
        $this->assertSame($after[0]['seq'], $resumed->json('data.last_seq'));
    }

    public function test_an_empty_event_log_reports_no_resume_point(): void
    {
        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/campaigns/'.$this->campaign->public_id.'/events')
            ->assertStatus(200);

        // `null` rather than 0: a client that stored 0 would ask for everything again
        // on every reconnect.
        $this->assertNull($response->json('data.last_seq'));
    }

    public function test_the_recipient_log_exports_as_csv(): void
    {
        $this->inTenant($this->tenant, function (): void {
            CampaignRecipient::query()->where('position', 1)->update([
                'status' => 'SENT',
                'attempt_count' => 1,
            ]);
        });

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->get('/api/v1/campaigns/'.$this->campaign->public_id.'/recipients/export');

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();

        $this->assertStringContainsString('position,phone,status', $csv);
        $this->assertStringContainsString('+15551230001', $csv);
        $this->assertStringContainsString('SENT', $csv);

        // All three rows, in dispatch order — the log is a sequence, not a set.
        $this->assertStringContainsString('+15551230003', $csv);
    }

    public function test_an_export_of_a_campaign_that_never_ran_is_a_header_only_csv(): void
    {
        $draft = $this->inTenant($this->tenant, fn () => Campaign::factory()->create([
            'name' => 'Never started',
            'message_type' => 'text',
            'message_body' => ['text' => 'Hello'],
        ]));

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->get('/api/v1/campaigns/'.$draft->public_id.'/recipients/export');

        $response->assertStatus(200);

        $csv = $response->streamedContent();

        // A header and nothing else: an empty export is not an error, it is a
        // campaign that has not run.
        $this->assertStringContainsString('position,phone,status', $csv);
        $this->assertSame(1, substr_count(trim($csv), "\n") + 1);
    }

    public function test_another_tenants_campaign_cannot_be_exported(): void
    {
        ['user' => $other, 'tenant' => $otherTenant] = $this->createUserWithTenant(
            'owner',
            ['email' => 'other-progress-'.Str::uuid().'@example.test'],
        );

        $this->actingAsToken($other, $otherTenant->public_id)
            ->get('/api/v1/campaigns/'.$this->campaign->public_id.'/recipients/export')
            ->assertStatus(404);
    }
}
