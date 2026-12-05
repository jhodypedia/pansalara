<?php

namespace App\Http\Requests\Messages;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A text send.
 *
 * The body is required and bounded. The bound is not arbitrary: WhatsApp itself
 * truncates long text, and a 64 KB body would be accepted here and then silently
 * cut on the recipient's phone. Refusing it up front is the honest behaviour.
 */
final class SendTextRequest extends FormRequest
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
            // A device public id (`dev_…`). Resolved inside the tenant scope, so an
            // id from another workspace is a 404 before this rule even matters.
            'device_id' => ['required', 'string', 'max:64'],
            'to' => ['required', 'string', 'max:32'],

            // 65 536 characters is WhatsApp's documented text ceiling. Enforcing it
            // here means the caller gets a 422 instead of a truncated message.
            'text' => ['required', 'string', 'min:1', 'max:65536'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'text.max' => 'WhatsApp limits a text message to 65,536 characters.',
        ];
    }
}
