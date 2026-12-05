<?php

namespace Tests\Feature\Campaigns;

use App\Exceptions\ApiException;
use App\Models\Campaign;
use App\Models\CampaignDevice;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\DeviceQueueState;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppDevice;
use App\Support\Campaigns\CampaignLifecycle;
use App\Support\ErrorCode;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The campaign status ladder.
 *
 * ## What these tests protect
 *
 * A campaign's status decides whether the scheduler touches it. If an illegal
 * transition were possible — a completed campaign marked running again — the
 * scheduler's `WHERE status = 'RUNNING'` would pick it up and re-send. So the table
 * in `Campaign::TRANSITIONS` is the safety property, and these tests are the proof
 * that it is actually consulted rather than merely documented.
 *
 * ## Pause is not instant
 *
 * The pause tests assert the two halves of `PAUSING`: no new claims, but an attempt
 * already on the wire is left alone. Collapsing that into an immediate `PAUSED`
 * would either lose a transmission or fabricate an outcome for it, and the platform
 * does neither.
 */
final class LifecycleTest extends TestCase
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
            ['email' => 'lifecycle-'.Str::uuid().'@example.test'],
        );

        $this->inTenant($this->tenant, function (): void {
            $this->device = WhatsAppDevice::factory()->connected()->create();
        });
    }

    /**
     * Builds a campaign in a chosen status, with a run and lanes in matching states.
     *
     * Written as one helper because the interesting cases are all "given this state,
     * what may happen next", and constructing each by hand would bury that.
     */
    private function campaignIn(string $status, string $runStatus = 'RUNNING', int $inflight = 0): array
    {
        return $this->inTenant($this->tenant, function () use ($status, $runStatus, $inflight): array {
            $campaign = Campaign::factory()->create([
                'status' => $status,
                'audience_def' => ['type' => 'all_contacts'],
            ]);

            CampaignDevice::create([
                'campaign_id' => $campaign->getKey(),
                'device_id' => $this->device->getKey(),
                'delay_mode' => 'FIXED',
                'delay_min_ms' => 10_000,
                'delay_max_ms' => 10_000,
                'delay_default_ms' => 10_000,
                'concurrency' => 1,
                'daily_quota' => 500,
                'quiet_hours' => [],
            ]);

            $run = CampaignRun::create([
                'campaign_id' => $campaign->getKey(),
                'run_number' => 1,
                'status' => $runStatus,
                'correlation_id' => (string) Str::uuid(),
            ]);

            DeviceQueueState::create([
                'campaign_run_id' => $run->getKey(),
                'device_id' => $this->device->getKey(),
                'status' => $runStatus === 'PAUSED' ? 'PAUSED' : 'RUNNING',
                'next_eligible_at' => now()->subMinute(),
                'inflight_count' => $inflight,
            ]);

            return [$campaign->refresh(), $run->refresh()];
        });
    }

    public function test_a_draft_can_be_started(): void
    {
        [$campaign] = $this->campaignIn('DRAFT', 'PREPARING');

        $this->inTenant($this->tenant, function () use ($campaign): void {
            $moved = app(CampaignLifecycle::class)->transition($campaign, 'PREPARING', 'user');

            $this->assertSame('PREPARING', $moved->status);
        });
    }

    public function test_a_completed_campaign_cannot_be_restarted(): void
    {
        [$campaign] = $this->campaignIn('COMPLETED', 'COMPLETED');

        $this->inTenant($this->tenant, function () use ($campaign): void {
            try {
                app(CampaignLifecycle::class)->transition($campaign, 'RUNNING', 'user');
                $this->fail('A completed campaign must not become running again.');
            } catch (ApiException $e) {
                $this->assertSame(ErrorCode::CONFLICT, $e->errorCode);
                $this->assertSame('illegal_transition', $e->details['reason']);
                $this->assertSame('COMPLETED', $e->details['from']);
                $this->assertSame('RUNNING', $e->details['to']);
            }
        });
    }

    public function test_a_cancelled_campaign_is_terminal(): void
    {
        [$campaign] = $this->campaignIn('CANCELLED', 'CANCELLED');

        $this->inTenant($this->tenant, function () use ($campaign): void {
            foreach (['DRAFT', 'RUNNING', 'PAUSED', 'SCHEDULED'] as $target) {
                $this->assertFalse(
                    $campaign->canTransitionTo($target),
                    "A cancelled campaign must not move to {$target}.",
                );
            }
        });
    }

    public function test_the_same_transition_twice_records_one_event(): void
    {
        [$campaign] = $this->campaignIn('DRAFT', 'PREPARING');

        $this->inTenant($this->tenant, function () use ($campaign): void {
            $lifecycle = app(CampaignLifecycle::class);

            $lifecycle->transition($campaign, 'PREPARING', 'user');
            $lifecycle->transition($campaign->refresh(), 'PREPARING', 'user');

            // A double-clicked button must not produce two events for one change,
            // or the timeline shows the campaign prepared twice.
            $this->assertSame(
                1,
                CampaignEvent::query()->where('campaign_id', $campaign->getKey())->where('event_type', 'updated')->count(),
            );
        });
    }

    public function test_pausing_with_nothing_in_flight_pauses_immediately(): void
    {
        [$campaign, $run] = $this->campaignIn('RUNNING', 'RUNNING', 0);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignLifecycle::class)->pause($campaign, $run, 'user');

            $this->assertSame('PAUSED', $run->refresh()->status);

            // The lane, not the run, is what the scheduler queries — so this is the
            // assertion that a pause actually stops work.
            $lane = DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->first();
            $this->assertSame('PAUSED', $lane->status);
        });
    }

    public function test_pausing_with_an_attempt_in_flight_goes_through_pausing(): void
    {
        [$campaign, $run] = $this->campaignIn('RUNNING', 'RUNNING', 1);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignLifecycle::class)->pause($campaign, $run, 'user');

            // Not `PAUSED`: a message is on the wire and its outcome is not yet
            // known. Claiming the pause is complete would be a lie the customer
            // would eventually catch.
            $this->assertSame('PAUSING', $run->refresh()->status);
            $this->assertSame('PAUSING', $campaign->refresh()->status);
        });
    }

    public function test_resuming_after_a_long_pause_does_not_produce_a_burst(): void
    {
        [$campaign, $run] = $this->campaignIn('PAUSED', 'PAUSED');

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            $lane = DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->first();

            // The lane's cadence instant is far in the past: the campaign was paused
            // for an hour while it was due every ten seconds.
            $stale = now()->subHour();
            $lane->forceFill(['next_eligible_at' => $stale])->save();

            app(CampaignLifecycle::class)->resume($campaign, $run, 'user');

            $resumed = DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->first();

            // `GREATEST(persisted, now)` — so exactly one send happens on resume, not
            // the sixty that elapsed. A cadence that "catches up" is a burst, and a
            // burst is how a number gets banned.
            //
            // Compared against the stale value that was written, not against `now()`
            // to the second: the instant is computed by PostgreSQL, and comparing two
            // processes' clocks to sub-second precision tests the clocks rather than
            // the scheduler.
            $this->assertTrue(
                $resumed->next_eligible_at->greaterThan($stale->copy()->addMinutes(30)),
                'Resuming must not schedule a catch-up burst.',
            );
            $this->assertSame('RUNNING', $resumed->status);
        });
    }

    public function test_cancelling_leaves_in_flight_recipients_alone(): void
    {
        [$campaign, $run] = $this->campaignIn('RUNNING', 'RUNNING', 1);

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            foreach (['QUEUED', 'PROCESSING'] as $index => $status) {
                CampaignRecipient::create([
                    'campaign_run_id' => $run->getKey(),
                    'campaign_id' => $campaign->getKey(),
                    'device_id' => $this->device->getKey(),
                    'phone_e164' => '+1555000000'.$index,
                    'position' => $index,
                    'status' => $status,
                    'attempt_count' => 0,
                    'max_attempts' => 3,
                ]);
            }

            app(CampaignLifecycle::class)->cancel($campaign, $run, 'user');

            $statuses = CampaignRecipient::query()
                ->orderBy('position')
                ->pluck('status', 'position')
                ->all();

            $this->assertSame('CANCELLED', $statuses[0], 'An unclaimed recipient is cancelled.');
            $this->assertSame(
                'PROCESSING',
                $statuses[1],
                'An in-flight recipient is not cancelled: its outcome must be recorded, not overwritten.',
            );
        });
    }

    public function test_cancelling_cancels_every_lane(): void
    {
        [$campaign, $run] = $this->campaignIn('RUNNING', 'RUNNING');

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            app(CampaignLifecycle::class)->cancel($campaign, $run, 'user');

            $lane = DeviceQueueState::query()->where('campaign_run_id', $run->getKey())->first();

            $this->assertSame('CANCELLED', $lane->status);
            // The lease is dropped with the lane: a cancelled lane must not keep a
            // device's slot in the one-active-lane index.
            $this->assertNull($lane->lease_owner);
        });
    }

    public function test_a_paused_campaign_still_owns_its_device(): void
    {
        [$campaign, $run] = $this->campaignIn('PAUSED', 'PAUSED');

        $this->inTenant($this->tenant, function (): void {
            // A second campaign on the same device must not be able to start: the
            // paused lane holds the slot, or the second campaign would jump the
            // queue and the first would resume into a device already sending.
            $second = Campaign::factory()->create(['audience_def' => ['type' => 'all_contacts']]);

            $secondRun = CampaignRun::create([
                'campaign_id' => $second->getKey(),
                'run_number' => 1,
                'status' => 'RUNNING',
                'correlation_id' => (string) Str::uuid(),
            ]);

            try {
                // A nested transaction so the constraint violation rolls back to a
                // savepoint instead of aborting the test's surrounding transaction —
                // PostgreSQL refuses every later statement otherwise.
                DB::transaction(function () use ($secondRun): void {
                    DeviceQueueState::create([
                        'campaign_run_id' => $secondRun->getKey(),
                        'device_id' => $this->device->getKey(),
                        'status' => 'RUNNING',
                        'next_eligible_at' => now(),
                    ]);
                });

                $this->fail('A device must not be driven by two live lanes.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('lane_one_active_per_device_uq', $e->getMessage());
            }
        });
    }

    public function test_completing_a_run_records_an_event(): void
    {
        [$campaign, $run] = $this->campaignIn('RUNNING', 'RUNNING');

        $this->inTenant($this->tenant, function () use ($campaign, $run): void {
            $run->forceFill(['status' => 'COMPLETED', 'completed_at' => now()])->save();
            app(CampaignLifecycle::class)->transition($campaign, 'COMPLETED', 'system');

            $this->assertSame(
                1,
                CampaignEvent::query()
                    ->where('campaign_id', $campaign->getKey())
                    ->where('event_type', 'completed')
                    ->count(),
            );
        });
    }
}
