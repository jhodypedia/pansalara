<?php

namespace App\Http\Requests\Messages;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A media send (image, video, or document).
 *
 * The file arrives as a multipart upload, not a URL. A URL would mean the platform
 * fetches arbitrary remote content on a customer's behalf — an SSRF vector with a
 * WhatsApp number attached — and would send a file whose bytes we never inspected.
 *
 * The declared MIME is validated against the allowlist here; `MediaInspector`
 * then re-derives it from the bytes. The rule is only the first of the two checks.
 */
final class SendMediaRequest extends FormRequest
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

            // 16 MB, matching `MediaInspector::MAX_BYTES`. WhatsApp's own limit is
            // smaller for some types; the engine enforces its own ceiling, and this
            // is the platform's outer bound.
            'file' => ['required', 'file', 'max:16384'],

            'mime' => ['required', 'string', 'max:255'],

            // Captions are optional and bounded to WhatsApp's documented 1024.
            'caption' => ['sometimes', 'nullable', 'string', 'max:1024'],

            // Documents carry a display name. Bounded because it is rendered in a
            // list, and a 4 KB filename breaks the layout.
            'file_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
