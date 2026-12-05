<?php

namespace App\Support\Messaging;

/**
 * The documented message types, split by what the engine can actually do.
 *
 * Three lists, not one, because the three cases need different behaviour and
 * collapsing them would be a lie in one direction or the other:
 *
 *   SUPPORTED   the engine has a documented, implemented send path
 *   DEFERRED    documented for the package but deliberately not enabled here, with
 *               the limitation recorded — a typed error, not a silent no-op
 *   UNSUPPORTED documented to exist but with no verified send shape at all
 *
 * `audio` is in DEFERRED rather than SUPPORTED on purpose: `sendMedia` maps MIME to
 * a wrapper, and the audio wrapper's recipient-dependent behaviour is limitation
 * L3.3. Sending it would mean guessing which shape a given recipient accepts.
 */
final class MessageTypes
{
    /**
     * Types this platform can send today, mapped to the API endpoint that accepts
     * them. The endpoint names are part of the public contract.
     *
     * @var array<string, string>
     */
    public const SUPPORTED = [
        'text' => 'send-text',
        'image' => 'send-image',
        'video' => 'send-video',
        'document' => 'send-document',
        'location' => 'send-location',
    ];

    /**
     * Types the package documents but this platform withholds, each with the
     * limitation reference a client can look up.
     *
     * @var array<string, string>
     */
    public const DEFERRED = [
        'poll' => 'BAILEYS_LIMITATIONS.md L3.3',
        'album' => 'BAILEYS_LIMITATIONS.md L3.3',
        'audio' => 'BAILEYS_LIMITATIONS.md L3.3',
        'interactive' => 'BAILEYS_LIMITATIONS.md L3.3',
    ];

    /**
     * Types with no verified send shape. These are the engine's
     * `unsupportedSendTypes`, kept in sync by `MessageTypeParityTest`.
     *
     * @var array<string, string>
     */
    public const UNSUPPORTED = [
        'sticker' => 'BAILEYS_LIMITATIONS.md L3.2',
        'contact' => 'BAILEYS_LIMITATIONS.md L3.2',
        'reaction' => 'BAILEYS_LIMITATIONS.md L3.2',
        'view_once_text' => 'BAILEYS_LIMITATIONS.md L3.2',
    ];

    /**
     * Media MIME types the platform accepts, with the media kind each maps to.
     *
     * An allowlist, not a denylist: an unrecognised type is refused, because
     * "send whatever the customer uploaded" is how an executable reaches a
     * recipient's phone with our name on it.
     *
     * @var array<string, string>
     */
    public const MEDIA_MIME = [
        'image/jpeg' => 'image',
        'image/png' => 'image',
        'image/webp' => 'image',
        'video/mp4' => 'video',
        'video/3gpp' => 'video',
        'application/pdf' => 'document',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'document',
        'text/plain' => 'document',
        'text/csv' => 'document',
    ];

    public static function endpointFor(string $type): ?string
    {
        return self::SUPPORTED[$type] ?? null;
    }

    /**
     * The refusal for a type the platform cannot send, or null if it can.
     *
     * Returned rather than thrown so the caller decides the envelope; both callers
     * (the API and the campaign composer) need the same answer.
     *
     * @return array{capability: string, limitation_ref: string}|null
     */
    public static function refusalFor(string $type): ?array
    {
        if (isset(self::UNSUPPORTED[$type])) {
            return ['capability' => 'send_'.$type, 'limitation_ref' => self::UNSUPPORTED[$type]];
        }

        if (isset(self::DEFERRED[$type])) {
            return ['capability' => 'send_'.$type, 'limitation_ref' => self::DEFERRED[$type]];
        }

        return null;
    }

    /**
     * Every type the API will refuse, for the capability document.
     *
     * @return array<string, string>
     */
    public static function allRefusals(): array
    {
        return self::UNSUPPORTED + self::DEFERRED;
    }
}
