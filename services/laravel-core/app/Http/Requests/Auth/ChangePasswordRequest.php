<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Password change input.
 *
 * `current_password` is validated by the service rather than a rule, because the
 * column is `password_hash` and the built-in `current_password` rule assumes
 * `password`. The new password is checked against the policy and against the
 * current one (`different`) so a "change" that changes nothing is rejected.
 */
final class ChangePasswordRequest extends FormRequest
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
            'current_password' => ['required', 'string'],
            'password' => [
                'required',
                'string',
                'different:current_password',
                Password::min(12)->mixedCase()->numbers()->uncompromised(3),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.different' => 'The new password must be different from the current one.',
        ];
    }
}
