<?php

namespace App\Http\Requests\Campaigns;

use App\Support\Campaigns\AudienceResolver;
use App\Support\Messaging\MessageTypes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Creating or updating a campaign definition.
 *
 * ## The delay lives per device, so it is validated per device
 *
 * A campaign's cadence is not one number — it is one number *per device*, and the
 * request reflects that. The `devices` array is required and each entry carries its
 * own interval, quota and quiet hours, because that is what the scheduler reads.
 * Accepting a campaign-level delay and copying it down would produce rows whose
 * values nobody chose.
 *
 * ## Milliseconds only
 *
 * The unit selector is a UI concern. Accepting "1.5 minutes" here would mean a float
 * that drifts, and a cadence that drifts is a cadence whose tests are lies.
 */
final class StoreCampaignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $minDelay = (int) config('elena.scheduling.min_delay_ms', 250);
        $maxDelay = (int) config('elena.scheduling.max_delay_ms', 86_400_000);

        return [
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['string', 'max:64'],
            'category' => ['sometimes', 'nullable', 'string', 'max:64'],

            // Must be one the engine can actually send. Validated against the same
            // list the send endpoints use, so a campaign cannot be created for a
            // type the platform would refuse at dispatch time.
            'message_type' => ['required', 'string', 'in:'.implode(',', array_keys(MessageTypes::SUPPORTED))],
            'message_body' => ['required', 'array'],

            'audience' => ['required', 'array'],
            'audience.type' => ['required', 'string', 'in:'.implode(',', AudienceResolver::TYPES)],

            'exclusions' => ['sometimes', 'array'],

            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],

            'devices' => ['required', 'array', 'min:1', 'max:20'],
            'devices.*.device_id' => ['required', 'string', 'max:64'],
            'devices.*.delay_mode' => ['required', 'string', 'in:FIXED,RANGE'],
            'devices.*.delay_min_ms' => ['required', 'integer', "min:{$minDelay}", "max:{$maxDelay}"],
            'devices.*.delay_max_ms' => ['required', 'integer', "min:{$minDelay}", "max:{$maxDelay}"],
            'devices.*.delay_default_ms' => ['sometimes', 'integer', "min:{$minDelay}", "max:{$maxDelay}"],
            'devices.*.daily_quota' => ['required', 'integer', 'min:1', 'max:100000'],
            'devices.*.concurrency' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'devices.*.quiet_hours' => ['sometimes', 'array', 'max:20'],
            'devices.*.quiet_hours.*.days' => ['required', 'array', 'min:1'],
            'devices.*.quiet_hours.*.days.*' => ['integer', 'between:1,7'],
            'devices.*.quiet_hours.*.from' => ['required', 'date_format:H:i'],
            'devices.*.quiet_hours.*.to' => ['required', 'date_format:H:i'],
            'devices.*.quiet_hours.*.tz' => ['required', 'string', 'timezone'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $devices = $this->input('devices');

                if (! is_array($devices)) {
                    return;
                }

                $seen = [];

                foreach ($devices as $index => $device) {
                    if (! is_array($device)) {
                        continue;
                    }

                    // A FIXED lane with min != max is not a range; it is an
                    // instruction the sampler cannot follow. The database refuses it
                    // too, but a 422 explains it better than a constraint violation.
                    if (($device['delay_mode'] ?? null) === 'FIXED'
                        && ($device['delay_min_ms'] ?? null) !== ($device['delay_max_ms'] ?? null)) {
                        $validator->errors()->add(
                            "devices.{$index}.delay_max_ms",
                            'A fixed interval must have the same minimum and maximum.',
                        );
                    }

                    if (($device['delay_mode'] ?? null) === 'RANGE'
                        && isset($device['delay_min_ms'], $device['delay_max_ms'])
                        && (int) $device['delay_max_ms'] < (int) $device['delay_min_ms']) {
                        $validator->errors()->add(
                            "devices.{$index}.delay_max_ms",
                            'The maximum interval must be at least the minimum.',
                        );
                    }

                    // Concurrency above one is a documented opt-in that must be
                    // acknowledged, because it means two messages can be on the wire
                    // to the same device at once.
                    if ((int) ($device['concurrency'] ?? 1) > 1
                        && ! $this->boolean('concurrency_acknowledged')) {
                        $validator->errors()->add(
                            'concurrency_acknowledged',
                            'Concurrency above 1 requires concurrency_acknowledged: true.',
                        );
                    }

                    $deviceId = $device['device_id'] ?? null;

                    if (is_string($deviceId)) {
                        if (isset($seen[$deviceId])) {
                            $validator->errors()->add(
                                "devices.{$index}.device_id",
                                'The same device appears more than once.',
                            );
                        }

                        $seen[$deviceId] = true;
                    }
                }
            },
        ];
    }
}
