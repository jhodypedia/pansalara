<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A TOTP or recovery code during login.
 *
 * The route is protected by Sanctum with the `two-factor-challenge` ability, so
 * only the short-lived token issued between password and code can reach it.
 */
final class TwoFactorChallengeRequest extends FormRequest
{
    public function authorize(): bool
    {
        // The ability check is enforced by the route middleware, not here: a
        // request that reached this class already passed it.
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Either 6 digits or a `XXXXX-XXXXX` recovery code. Shape only; the
            // service decides validity.
            'code' => ['required', 'string', 'max:20'],
        ];
    }
}
