<?php

namespace App\Http\Requests\Devices;

use Illuminate\Foundation\Http\FormRequest;

final class StoreDeviceRequest extends FormRequest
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
        return [
            // Bounded rather than merely `string`: a 10 KB device name would break
            // every list view that renders it, and the bound is what turns that
            // into a 422 instead of a layout bug.
            'name' => ['required', 'string', 'min:2', 'max:80'],

            // A rate floor exists for a reason: below roughly 1s between messages,
            // WhatsApp's own abuse detection starts treating a number as a bot, and
            // the cost of being wrong is the customer's phone number. 250ms is the
            // lowest value `packages/shared-types` permits anywhere in the system,
            // so the API cannot be more permissive than the scheduler.
            'default_delay_ms' => ['sometimes', 'integer', 'min:250', 'max:86400000'],

            'daily_quota' => ['sometimes', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'default_delay_ms.min' => 'A delay below 250ms will get the number rate-limited or banned.',
        ];
    }
}
