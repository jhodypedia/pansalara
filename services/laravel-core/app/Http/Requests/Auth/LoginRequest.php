<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Sign-in input.
 *
 * Deliberately minimal validation: a strict password rule here would leak the
 * policy to an attacker probing the form, and would reject a legacy password that
 * predates a policy change. Only presence and type are enforced; the service does
 * the actual check.
 */
final class LoginRequest extends FormRequest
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
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string'],
        ];
    }
}
