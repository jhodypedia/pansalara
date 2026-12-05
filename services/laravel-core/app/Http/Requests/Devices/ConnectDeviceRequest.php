<?php

namespace App\Http\Requests\Devices;

use Illuminate\Foundation\Http\FormRequest;

final class ConnectDeviceRequest extends FormRequest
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
            // Only `pairing_code` is offered. QR is withheld until observation O1
            // is closed — the ledger has not confirmed that the documented QR
            // event delivers a scannable payload in this package, and shipping a QR
            // button that shows nothing would be worse than not shipping it.
            'method' => ['required', 'string', 'in:pairing_code'],

            // E.164 without the plus, as WhatsApp expects it. Validated here so a
            // typo produces a 422 instead of a pairing code for the wrong person.
            'phone' => ['required_if:method,pairing_code', 'string', 'regex:/^\d{7,15}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'method.in' => 'QR pairing is not available yet; use a pairing code.',
            'phone.regex' => 'Enter the number in international format without a leading + (e.g. 15551234567).',
        ];
    }
}
