<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Generates the prefixed public ids customers see (`ten_01J…`, `dev_01J…`).
 *
 * The suffix is a UUIDv7 with the dashes removed and base32-encoded, which keeps
 * the time-ordering of v7 (so ids sort by creation) while staying short and
 * URL-safe. The internal UUID primary key never leaves the platform, so a
 * customer cannot use a public id to probe the internal identifier space.
 *
 * A public id is *display and reference only*: it is never accepted as a lookup
 * key on its own. Every endpoint that takes a public id resolves it inside the
 * caller's tenant scope, so guessing one yields a 404, not another tenant's row.
 */
final class PublicId
{
    /** Crockford base32 — no I, L, O, U, so ids cannot spell words or be misread. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generate(string $type): string
    {
        $prefix = config("elena.public_id_prefix.{$type}");

        if (! is_string($prefix) || $prefix === '') {
            throw new \InvalidArgumentException("No public id prefix configured for [{$type}].");
        }

        return $prefix.self::encode((string) Str::uuid7());
    }

    /**
     * Encodes a UUID string as Crockford base32 (26 chars, time-ordered).
     *
     * The dashes are stripped and the 128 bits are emitted in 5-bit groups from
     * the most significant end, which preserves lexicographic ordering for the
     * timestamp portion — the whole reason for using v7 rather than v4.
     */
    public static function encode(string $uuid): string
    {
        $hex = str_replace('-', '', $uuid);

        if (strlen($hex) !== 32 || ! ctype_xdigit($hex)) {
            throw new \InvalidArgumentException('Expected a 128-bit UUID.');
        }

        $bits = '';
        foreach (str_split($hex) as $nibble) {
            $bits .= str_pad(decbin((int) hexdec($nibble)), 4, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            // The final group is padded with zeros; that is intentional and
            // keeps the output a fixed 26 characters.
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= self::ALPHABET[bindec($chunk)];
        }

        return $out;
    }
}
