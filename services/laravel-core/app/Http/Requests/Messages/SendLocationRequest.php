<?php

namespace App\Http\Requests\Messages;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A location send.
 *
 * Latitude and longitude are bounded to their real ranges. A coordinate outside
 * them would be accepted by the engine's `z.number()` and produce a message that
 * opens to nowhere — or, worse, a pin in the wrong country.
 */
final class SendLocationRequest extends FormRequest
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
            'device_id' => ['required', 'string', 'max:64'],
            'to' => ['required', 'string', 'max:32'],

            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],

            // Both are optional in the documented location content; the engine
            // passes them through when present.
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:512'],
        ];
    }
}
