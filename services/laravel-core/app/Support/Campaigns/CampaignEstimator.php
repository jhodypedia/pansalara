<?php

namespace App\Support\Campaigns;

use App\Models\CampaignDevice;
use Illuminate\Support\Collection;

/**
 * The duration estimate.
 *
 * ## It is an estimate, and it says so
 *
 * Every number this class produces is labelled approximate wherever it surfaces.
 * The estimate assumes a mean transmission latency and a cadence, and neither is a
 * promise: a phone can be slow, a quota can roll over, a quiet window can open
 * halfway through. A customer who treats it as a deadline will be disappointed, and
 * the API says so rather than letting them discover it.
 *
 * ## The shape
 *
 * For each lane:
 *
 *   span = (n - 1) × (interval + latency)     // first send at t=0
 *   span += one day per quota rollover
 *   span += quiet-hours overlap
 *
 * and the campaign's estimate is the longest lane, because lanes run in parallel.
 * Summing them would be the classic mistake: three devices do not take three times
 * as long as one, they take as long as the slowest.
 */
final class CampaignEstimator
{
    /**
     * Assumed mean time from "the scheduler decided to send" to "the engine
     * accepted it".
     *
     * A single number rather than a per-device measurement because the estimate is
     * computed before any send has happened, when no measurement exists. Once a
     * device has history this is the place to use it.
     */
    public const MEAN_LATENCY_MS = 1_200;

    /**
     * @param  Collection<int, CampaignDevice>|array<int, CampaignDevice>  $devices
     * @return array{estimated_end_at: string|null, total_span_ms: int, lanes: list<array<string, mixed>>, assumptions: list<string>}
     */
    public function estimate(int $eligible, Collection|array $devices): array
    {
        $devices = $devices instanceof Collection ? $devices->all() : $devices;

        if ($devices === [] || $eligible <= 0) {
            return [
                'estimated_end_at' => null,
                'total_span_ms' => 0,
                'lanes' => [],
                'assumptions' => $this->assumptions(),
            ];
        }

        // Recipients are distributed round-robin, so each lane gets its share. Using
        // the ceiling for the first `remainder` lanes keeps the total honest rather
        // than under-counting by rounding down.
        $base = intdiv($eligible, count($devices));
        $remainder = $eligible % count($devices);

        $lanes = [];
        $longest = 0;

        foreach (array_values($devices) as $index => $device) {
            $count = $base + ($index < $remainder ? 1 : 0);

            $interval = $device->meanIntervalMs();

            $span = $count <= 0
                ? 0
                : ($count - 1) * ($interval + self::MEAN_LATENCY_MS);

            // Daily quota rollovers. Each time the lane exhausts its quota it waits
            // out the rest of the day, which is a real day of wall-clock time.
            if ($device->daily_quota > 0 && $count > $device->daily_quota) {
                $days = (int) ceil($count / $device->daily_quota) - 1;
                $span += $days * 86_400_000;
            }

            // Quiet hours add wall-clock time inside the span. This is a coarse
            // allowance — one window per day the lane is active — rather than an
            // iterative expansion, because the estimate is advisory and an
            // over-precise number would imply a guarantee.
            $quietHoursPerDay = $this->quietHoursMs($device);

            if ($quietHoursPerDay > 0) {
                $activeDays = max(1, (int) ceil($span / 86_400_000));
                $span += $quietHoursPerDay * $activeDays;
            }

            $lanes[] = [
                'device_id' => $device->device_id,
                'recipients' => $count,
                'interval_ms' => $interval,
                'span_ms' => $span,
            ];

            $longest = max($longest, $span);
        }

        return [
            'estimated_end_at' => now()->addMilliseconds($longest)->toIso8601String(),
            'total_span_ms' => $longest,
            'lanes' => $lanes,
            'assumptions' => $this->assumptions(),
        ];
    }

    /**
     * @return list<string>
     */
    public function assumptions(): array
    {
        return [
            'The first message of each lane is sent immediately; the interval applies between attempts.',
            'Each attempt is assumed to take '.self::MEAN_LATENCY_MS.' ms to be accepted by the engine.',
            'Daily quotas reset at midnight in the device timezone.',
            'Quiet hours add wall-clock time to the span.',
            'This is an estimate, not a guarantee. Real delivery depends on device health and WhatsApp.',
        ];
    }

    /**
     * Total milliseconds of quiet hours configured for one lane, per day.
     */
    private function quietHoursMs(CampaignDevice $device): int
    {
        $windows = $device->quiet_hours;

        if (! is_array($windows)) {
            return 0;
        }

        $total = 0;

        foreach ($windows as $window) {
            if (! is_array($window)) {
                continue;
            }

            $from = $this->minutes($window['from'] ?? null);
            $to = $this->minutes($window['to'] ?? null);

            if ($from === null || $to === null) {
                continue;
            }

            // A window that wraps midnight spans the difference plus a day.
            $duration = $to >= $from
                ? $to - $from
                : (24 * 60) - $from + $to;

            // Weighted by how many days of the week the window applies to.
            $days = is_array($window['days'] ?? null) ? count($window['days']) : 7;

            $total += (int) ($duration * 60_000 * ($days / 7));
        }

        return $total;
    }

    private function minutes(mixed $value): ?int
    {
        if (! is_string($value) || ! str_contains($value, ':')) {
            return null;
        }

        [$hours, $minutes] = array_map('intval', explode(':', $value, 2));

        if ($hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59) {
            return null;
        }

        return ($hours * 60) + $minutes;
    }
}
