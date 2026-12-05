<?php

namespace App\Support\Campaigns;

use App\Exceptions\ApiException;
use App\Models\Campaign;
use App\Models\CampaignDevice;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\DeviceQueueState;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns a campaign into recipient rows, one per person, each pinned to a device.
 *
 * ## The preview and the materialisation are the same query
 *
 * Both go through `AudienceResolver`, which queries `v_campaign_eligible_contacts`.
 * That is the whole point: a preview that says 1,000 and a run that writes 987 is a
 * bug nobody can explain, and it would be caused by two `where` clauses that drifted
 * apart. Here there is one.
 *
 * ## Assignment happens once, and is stored
 *
 * Every recipient gets a concrete `device_id` and a `position` at this moment. Not
 * a "pool" that the scheduler picks from later — a fixed assignment. That decides
 * three things up front: nobody can be sent to twice through two devices, the
 * duration estimate is per lane and therefore additive, and a restart re-reads the
 * same assignment instead of reshuffling who is in which lane.
 *
 * Round-robin is the default distribution and it is still *materialised*, so
 * "automatic" never means "decided at dispatch time".
 *
 * ## Order is by phone number, not by insertion
 *
 * Recipients are ordered by `phone_e164` before positions are assigned. Two
 * materialisations of the same audience therefore produce the same lane order even
 * if the underlying rows came back in a different order — which matters because the
 * customer's estimate was quoted against a specific cadence.
 */
final class CampaignMaterializer
{
    public function __construct(private readonly AudienceResolver $audience) {}

    /**
     * Materialises a run: writes recipients, lanes and statistics in one transaction.
     *
     * Returns the run with `total_recipients` / `eligible_recipients` filled.
     */
    public function materialize(Campaign $campaign, CampaignRun $run): CampaignRun
    {
        $devices = $this->devices($campaign);

        if ($devices === []) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'A campaign needs at least one device before it can be prepared.',
                ['reason' => 'no_devices'],
            );
        }

        $rows = $this->audience
            ->eligibleQuery($campaign->audience_def ?? [], $campaign->exclusion_def ?? [])
            ->orderBy('phone_e164')
            ->get(['id', 'phone_e164']);

        return DB::transaction(function () use ($campaign, $run, $devices, $rows): CampaignRun {
            // A re-materialisation must not double the audience. Clearing only the
            // rows this run owns is safe because nothing has been dispatched yet —
            // the caller is required to be in PREPARING, and that is checked before
            // this runs.
            CampaignRecipient::query()
                ->where('campaign_run_id', $run->getKey())
                ->delete();

            // The lanes go too, and they must go *before* the new ones are created:
            // `device_queue_state` has a unique key on `(campaign_run_id, device_id)`,
            // so re-materialising would otherwise collide with the lanes the first
            // pass wrote. Safe for the same reason the recipient delete is — the run
            // is `PREPARING`, so no lane has ever been claimed.
            DeviceQueueState::query()
                ->where('campaign_run_id', $run->getKey())
                ->delete();

            $cursor = array_fill_keys(array_map(
                static fn (CampaignDevice $d): string => (string) $d->device_id,
                $devices,
            ), 0);

            $now = now();
            $batch = [];

            foreach ($rows as $row) {
                // Stable round-robin in the order the devices were configured, so
                // the same audience and the same device list always produce the same
                // split.
                $device = $devices[$this->nextDeviceIndex($devices, $cursor)];

                $position = $cursor[(string) $device->device_id]++;

                $batch[] = [
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $campaign->tenant_id,
                    'campaign_run_id' => $run->getKey(),
                    'campaign_id' => $campaign->getKey(),
                    'contact_id' => $row->id,
                    'device_id' => $device->device_id,
                    'phone_e164' => $row->phone_e164,
                    'position' => $position,
                    'status' => 'QUEUED',
                    'attempt_count' => 0,
                    'max_attempts' => $campaign->max_attempts,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($batch) >= 500) {
                    DB::table('campaign_recipients')->insert($batch);
                    $batch = [];
                }
            }

            if ($batch !== []) {
                DB::table('campaign_recipients')->insert($batch);
            }

            // The per-device count the UI shows, materialised so a list of devices
            // does not require a `GROUP BY` over recipients on every render.
            $counts = DB::table('campaign_recipients')
                ->where('campaign_run_id', $run->getKey())
                ->groupBy('device_id')
                ->selectRaw('device_id, count(*) as aggregate')
                ->pluck('aggregate', 'device_id');

            foreach ($devices as $device) {
                CampaignDevice::query()
                    ->where('campaign_id', $campaign->getKey())
                    ->where('device_id', $device->device_id)
                    ->update(['recipient_count' => (int) ($counts[$device->device_id] ?? 0)]);
            }

            $total = count($rows);

            $run->forceFill([
                'total_recipients' => $total,
                'eligible_recipients' => $total,
            ])->save();

            // One lane per device. `next_eligible_at` is `now()` — the first
            // recipient of a lane is sent immediately; the interval applies between
            // attempts, never before the first one.
            foreach ($devices as $device) {
                DeviceQueueState::create([
                    'campaign_run_id' => $run->getKey(),
                    'device_id' => $device->device_id,
                    'status' => 'QUEUED',
                    'next_eligible_at' => now(),
                ]);
            }

            $this->recomputeStatistics($run);

            return $run->refresh();
        });
    }

    /**
     * Recomputes `campaign_statistics` from the base table.
     *
     * Never incremented. If this row ever disagrees with `campaign_recipients`, the
     * recipient table is right and this method is how it is fixed.
     */
    public function recomputeStatistics(CampaignRun $run): void
    {
        $byStatus = DB::table('campaign_recipients')
            ->where('campaign_run_id', $run->getKey())
            ->groupBy('status')
            ->selectRaw('status, count(*) as aggregate')
            ->pluck('aggregate', 'status');

        $int = static fn (string $key): int => (int) ($byStatus[$key] ?? 0);

        $total = (int) $byStatus->sum();

        $sent = $int('SENT') + $int('DELIVERED') + $int('READ');

        $remaining = $int('QUEUED') + $int('PROCESSING') + $int('RETRY_READY');

        DB::table('campaign_statistics')->upsert([[
            'campaign_run_id' => $run->getKey(),
            'tenant_id' => $run->tenant_id,
            'total' => $total,
            'eligible' => $total,
            'queued' => $int('QUEUED'),
            'processing' => $int('PROCESSING'),
            'attempted' => $sent + $int('FAILED') + $int('UNKNOWN') + $int('RETRY_READY'),
            'sent' => $sent,
            'delivered' => $int('DELIVERED') + $int('READ'),
            'read' => $int('READ'),
            'failed' => $int('FAILED'),
            'skipped' => $int('SKIPPED'),
            'cancelled' => $int('CANCELLED'),
            'unknown' => $int('UNKNOWN'),
            'remaining' => $remaining,
            'computed_at' => now(),
        ]], ['campaign_run_id'], [
            'total', 'eligible', 'queued', 'processing', 'attempted', 'sent',
            'delivered', 'read', 'failed', 'skipped', 'cancelled', 'unknown',
            'remaining', 'computed_at',
        ]);
    }

    /**
     * The devices this campaign will use, in configured order.
     *
     * @return list<CampaignDevice>
     */
    private function devices(Campaign $campaign): array
    {
        return CampaignDevice::query()
            ->where('campaign_id', $campaign->getKey())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Least-loaded round-robin: hand the next recipient to whichever lane has the
     * fewest assigned so far, breaking ties by configured order.
     *
     * This is not "balance on the fly" — it is a one-time distribution whose result
     * is written down. Least-loaded rather than strict round-robin so that a
     * campaign with an uneven recipient count still spreads evenly.
     *
     * @param  list<CampaignDevice>  $devices
     * @param  array<string, int>  $cursor
     */
    private function nextDeviceIndex(array $devices, array $cursor): int
    {
        $best = 0;

        foreach ($devices as $index => $device) {
            if ($cursor[(string) $device->device_id] < $cursor[(string) $devices[$best]->device_id]) {
                $best = $index;
            }
        }

        return $best;
    }
}
