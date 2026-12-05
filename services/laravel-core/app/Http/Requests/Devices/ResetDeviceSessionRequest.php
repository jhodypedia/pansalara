<?php

namespace App\Http\Requests\Devices;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The reset request carries an explicit confirmation phrase.
 *
 * A boolean `confirm: true` is too easy to send by accident from a client, and it
 * is not a decision a human can be said to have made. The literal phrase is a
 * deliberate speed bump for the one operation that throws away credentials and
 * forces the customer to re-pair their phone.
 */
final class ResetDeviceSessionRequest extends FormRequest
{
    public const CONFIRMATION = 'RESET SESSION';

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
            'confirm' => ['required', 'string', 'in:'.self::CONFIRMATION],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm.in' => 'Type "RESET SESSION" to confirm. This deletes the stored credentials and requires pairing the phone again.',
        ];
    }
}
