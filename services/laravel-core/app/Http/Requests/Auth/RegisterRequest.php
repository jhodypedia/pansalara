<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Registration input.
 *
 * The password rule is the platform's policy: 12 characters minimum, mixed case,
 * at least one digit, and checked against a breach list. Length dominates every
 * other factor, so the floor is higher than the common 8.
 */
final class RegisterRequest extends FormRequest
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
            'name' => ['required', 'string', 'min:2', 'max:120'],
            // `email:rfc` and not `email:rfc,dns`. The `dns` flag makes every
            // registration depend on a live DNS MX lookup: a resolver blip turns
            // sign-up into a 422 for a perfectly valid address, and it blocks
            // registration for a domain that has not published MX yet. Syntax is
            // what belongs at this boundary; deliverability is proven by the
            // verification email, not by a synchronous lookup.
            //
            // Uniqueness is enforced by the citext column as well — the rule gives
            // a clean message, the constraint is the guarantee.
            'email' => ['required', 'string', 'email:rfc', 'max:254', 'unique:users,email'],
            'password' => [
                'required',
                'string',
                Password::min(12)->mixedCase()->numbers()->uncompromised(3),
            ],
            'workspace_name' => ['nullable', 'string', 'min:2', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => 'An account with that email address already exists.',
            'password.uncompromised' => 'That password has appeared in a known data breach. Choose a different one.',
        ];
    }
}
