<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignDevice;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\CampaignStatistic;
use App\Models\Contact;
use App\Models\ContactSuppression;
use App\Models\DeviceQueueState;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppDevice;
use App\Support\Campaigns\AudienceResolver;
use App\Support\Campaigns\CampaignMaterializer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Audience resolution and materialisation.
 *
 * The property these tests exist for: **the preview count and the materialised count
 * are the same number, always**. They are produced by one query (`AudienceResolver`
 * over `v_campaign_eligible_contacts`), and this suite is what proves the two callers
 * have not drifted apart.
 *
 * The exclusions are the interesting part. An opted-out contact must never enter
 * `campaign_recipients`, and — this is the subtle one — a suppressed contact must not
 * enter through a *manual number list* either, because otherwise "opt out" would only
 * work for people who were already contacts.
 */
final class MaterializationTest extends TestCase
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
            ['email' => 'campaigns-'.Str::uuid().'@example.test'],
        );

        $this->inTenant($this->tenant, function (): void {
            $this->device = WhatsAppDevice::factory()->connected()->create();
        });
    }

    private function campaign(array $audience, array $exclusions = [], ?WhatsAppDevice $device = null): Campaign
    {
        return $this->inTenant($this->tenant, function () use ($audience, $exclusions, $device): Campaign {
            $campaign = Campaign::factory()->create([
                'audience_def' => $audience,
                'exclusion_def' => $exclusions,
            ]);

            CampaignDevice::create([
                'campaign_id' => $campaign->getKey(),
                'device_id' => ($device ?? $this->device)->getKey(),
                'delay_mode' => 'FIXED',
                'delay_min_ms' => 15_000,
                'delay_max_ms' => 15_000,
                'delay_default_ms' => 15_000,
                'concurrency' => 1,
                'daily_quota' => 1000,
                'quiet_hours' => [],
            ]);

            return $campaign->refresh();
        });
    }

    private function newRun(Campaign $campaign): CampaignRun
    {
        return $this->inTenant($this->tenant, fn (): CampaignRun => CampaignRun::create([
            'campaign_id' => $campaign->getKey(),
            'run_number' => 1,
            'status' => 'PREPARING',
            'correlation_id' => (string) Str::uuid(),
        ]));
    }

    private function contact(string $phone, array $attributes = []): Contact
    {
        return $this->inTenant($this->tenant, fn (): Contact => Contact::factory()->create([
            'phone_e164' => $phone,
            ...$attributes,
        ]));
    }

    public function test_preview_count_equals_materialized_count(): void
    {
        $this->contact('+15550000001');
        $this->contact('+15550000002');
        $this->contact('+15550000003');

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        // The preview runs inside the tenant scope on purpose: the eligibility
        // view is `security_invoker`, so outside a tenant it correctly sees nothing.
        // A preview that counted every workspace's contacts would be a leak, so the
        // scope is the test's subject as much as the number is.
        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            $preview = app(AudienceResolver::class)
                ->count($campaign->audience_def);

            $this->assertSame(3, $preview);

            app(CampaignMaterializer::class)->materialize($campaign, $run);

            $this->assertSame($preview, CampaignRecipient::query()->count());
        });
    }

    public function test_opted_out_contacts_never_reach_the_recipient_table(): void
    {
        $this->contact('+15550000001', ['consent_status' => 'OPTED_IN']);
        $this->contact('+15550000002', ['consent_status' => 'OPTED_OUT']);
        $this->contact('+15550000003', ['consent_status' => 'OPTED_IN']);

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            $preview = app(AudienceResolver::class)->count($campaign->audience_def);
            $this->assertSame(2, $preview);

            app(CampaignMaterializer::class)->materialize($campaign, $run);

            $numbers = CampaignRecipient::query()->pluck('phone_e164')->all();

            $this->assertSame(['+15550000001', '+15550000003'], $numbers);
            $this->assertNotContains('+15550000002', $numbers);
        });
    }

    public function test_a_suppression_excludes_a_number_even_from_a_manual_list(): void
    {
        // The number was never a contact: someone opted out by replying STOP to a
        // message sent to a raw number. A manual audience must still not reach them,
        // or "opt out" would only work for people who were already in the address
        // book.
        $this->contact('+15550000001');

        $this->inTenant($this->tenant, function (): void {
            ContactSuppression::create([
                'phone_e164' => '+15559999999',
                'reason' => 'opted_out',
                'source' => 'inbound',
                'suppressed_at' => now(),
            ]);
        });

        $campaign = $this->campaign([
            'type' => 'manual',
            'numbers' => ['+15550000001', '+15559999999'],
        ]);

        $run = $this->newRun($campaign);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            $preview = app(AudienceResolver::class)->count($campaign->audience_def);
            $this->assertSame(1, $preview);

            app(CampaignMaterializer::class)->materialize($campaign, $run);

            $numbers = CampaignRecipient::query()->pluck('phone_e164')->all();

            $this->assertSame(['+15550000001'], $numbers);
        });
    }

    public function test_every_recipient_gets_a_concrete_device_and_a_unique_position(): void
    {
        foreach (range(1, 10) as $n) {
            $this->contact('+155500000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT));
        }

        $second = $this->inTenant($this->tenant, fn (): WhatsAppDevice => WhatsAppDevice::factory()->connected()->create());

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        // A second device on the same campaign, so the split has something to split
        // across.
        $this->inTenant($this->tenant, function () use ($campaign, $second): void {
            CampaignDevice::create([
                'campaign_id' => $campaign->getKey(),
                'device_id' => $second->getKey(),
                'delay_mode' => 'FIXED',
                'delay_min_ms' => 20_000,
                'delay_max_ms' => 20_000,
                'delay_default_ms' => 20_000,
                'concurrency' => 1,
                'daily_quota' => 1000,
                'quiet_hours' => [],
            ]);
        });

        $this->inTenant($this->tenant, function () use ($campaign, $run, $second): void {
            app(CampaignMaterializer::class)->materialize($campaign->refresh(), $run);

            $recipients = CampaignRecipient::query()->get();

            $this->assertCount(10, $recipients);

            // No recipient is unassigned: `device_id` is NOT NULL by schema, and this
            // asserts the split actually produced both lanes rather than defaulting
            // everything to the first device.
            $byDevice = $recipients->groupBy('device_id');

            $this->assertCount(2, $byDevice);
            $this->assertArrayHasKey($second->getKey(), $byDevice->all());

            // Position is unique within a lane, which the unique index also
            // guarantees — asserting it here names the invariant if it ever breaks.
            foreach ($byDevice as $deviceRecipients) {
                $positions = $deviceRecipients->pluck('position')->all();
                $this->assertSame($positions, array_unique($positions));
            }
        });
    }

    public function test_a_recipient_belongs_to_exactly_one_lane(): void
    {
        foreach (range(1, 6) as $n) {
            $this->contact('+155500000'.str_pad((string) $n, 2, '0', STR_PAD_LEFT));
        }

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignMaterializer::class)->materialize($campaign, $run);

            // One row per phone number, and one device per row. The unique index on
            // `(campaign_run_id, phone_e164)` is what makes the first true; the
            // second is what makes a double-send across devices impossible.
            $phones = CampaignRecipient::query()->pluck('phone_e164')->all();

            $this->assertSame(count($phones), count(array_unique($phones)));

            foreach (CampaignRecipient::query()->get() as $recipient) {
                $this->assertNotNull($recipient->device_id);
            }
        });
    }

    public function test_materialization_is_idempotent_within_a_run(): void
    {
        $this->contact('+15550000001');
        $this->contact('+15550000002');

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignMaterializer::class)->materialize($campaign, $run);
            app(CampaignMaterializer::class)->materialize($campaign, $run);

            // Re-materialising replaces the run's rows rather than appending. A
            // second call after a crash must not double the audience.
            $this->assertSame(2, CampaignRecipient::query()->count());
        });
    }

    public function test_one_lane_is_created_per_device(): void
    {
        $this->contact('+15550000001');

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignMaterializer::class)->materialize($campaign, $run);

            $lanes = DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->get();

            $this->assertCount(1, $lanes);

            // `next_eligible_at` is now, not now + interval: the first recipient of a
            // lane is sent immediately. A pre-delay here would make C3 fail.
            $this->assertTrue($lanes->first()->next_eligible_at->lessThanOrEqualTo(now()->addSecond()));
        });
    }

    public function test_statistics_are_recomputed_from_the_recipient_table(): void
    {
        $this->contact('+15550000001');
        $this->contact('+15550000002');
        $this->contact('+15550000003');

        $campaign = $this->campaign(['type' => 'all_contacts']);
        $run = $this->newRun($campaign);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignMaterializer::class)->materialize($campaign, $run);

            // Change the base table behind the cache's back, the way a real dispatch
            // would.
            CampaignRecipient::query()->where('position', 0)->update(['status' => 'SENT']);

            app(CampaignMaterializer::class)->recomputeStatistics($run);

            $statistics = CampaignStatistic::query()
                ->where('campaign_run_id', $run->getKey())
                ->first();

            $this->assertNotNull($statistics);
            $this->assertSame(3, $statistics->total);
            $this->assertSame(1, $statistics->sent);
            $this->assertSame(2, $statistics->remaining);
            // Delivered stays zero: the ladder has not reached it, and nothing in the
            // platform invents it.
            $this->assertSame(0, $statistics->delivered);
        });
    }
}
