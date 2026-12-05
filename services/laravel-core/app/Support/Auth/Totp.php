<?php

namespace App\Support\Auth;

/**
 * RFC 6238 TOTP and RFC 4226 HOTP.
 *
 * Implemented directly rather than pulled from a package so the exact algorithm,
 * window, and drift handling are visible and testable against the published test
 * vectors (RFC 4226 Appendix D, RFC 6238 Appendix B). This is the one piece of
 * auth code where "the library probably does it right" is not good enough: a
 * wrong truncation silently accepts wrong codes.
 *
 * Parameters are the interoperable defaults every authenticator app assumes:
 * SHA-1, 6 digits, 30-second step. Changing them would make the QR code unusable
 * with Google Authenticator, Authy, 1Password, etc.
 */
final class Totp
{
    public const DIGITS = 6;

    public const PERIOD = 30;

    public const ALGORITHM = 'sha1';

    /** 160 bits — the RFC 4226 recommendation for a SHA-1 HMAC key. */
    public const SECRET_BYTES = 20;

    /**
     * Accept the previous and next step as well as the current one.
     *
     * One step of drift is normal (a phone clock a few seconds off); more than
     * that widens the replay window for no real benefit.
     */
    public const DEFAULT_WINDOW = 1;

    /**
     * Generates a new Base32 secret.
     *
     * Base32 (RFC 4648, no padding) is what the `otpauth://` URI carries, so it is
     * what gets stored.
     */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(self::SECRET_BYTES));
    }

    /**
     * The `otpauth://totp/...` URI an authenticator app scans.
     *
     * `issuer` and `account` are both included (the label carries `issuer:account`)
     * because authenticators vary in which field they display, and a user with two
     * accounts in one app needs to tell them apart.
     */
    public static function provisioningUri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        $params = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => strtoupper(self::ALGORITHM),
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);

        return "otpauth://totp/{$label}?{$params}";
    }

    /**
     * The code for a given counter (HOTP). Exposed for the RFC test vectors.
     */
    public static function hotp(string $secret, int $counter, int $digits = self::DIGITS): string
    {
        $key = self::base32Decode($secret);

        // 8-byte big-endian counter.
        $binary = pack('N2', intdiv($counter, 0x100000000), $counter % 0x100000000);

        $hash = hash_hmac(self::ALGORITHM, $binary, $key, true);

        // Dynamic truncation (RFC 4226 §5.3): the low nibble of the last byte
        // selects the 4-byte window to read.
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The code for a point in time.
     */
    public static function at(string $secret, ?int $timestamp = null, int $digits = self::DIGITS): string
    {
        $counter = intdiv($timestamp ?? time(), self::PERIOD);

        return self::hotp($secret, $counter, $digits);
    }

    /**
     * Verifies a submitted code.
     *
     * Uses `hash_equals` so an attacker cannot learn how many leading digits were
     * right from timing. Returns the matched counter (or null) so the caller can
     * persist it and refuse a replay of the same code — TOTP alone is not
     * single-use, and accepting the same code twice within its window is a real
     * bypass after an over-the-shoulder capture.
     */
    public static function verify(
        string $secret,
        string $code,
        ?int $timestamp = null,
        int $window = self::DEFAULT_WINDOW,
    ): ?int {
        $code = trim($code);

        if (! preg_match('/^\d{'.self::DIGITS.'}$/', $code)) {
            return null;
        }

        $now = $timestamp ?? time();
        $current = intdiv($now, self::PERIOD);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $counter = $current + $offset;

            if ($counter < 0) {
                continue;
            }

            if (hash_equals(self::hotp($secret, $counter), $code)) {
                return $counter;
            }
        }

        return null;
    }

    /**
     * RFC 4648 base32 without padding — what authenticator apps accept.
     */
    public static function base32Encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($data) as $char) {
            $buffer = ($buffer << 8) | ord($char);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $out .= $alphabet[($buffer >> $bits) & 0x1F];
            }
        }

        if ($bits > 0) {
            $out .= $alphabet[($buffer << (5 - $bits)) & 0x1F];
        }

        return $out;
    }

    /**
     * Decodes base32, tolerating lowercase, spaces, and padding.
     *
     * Users paste secrets from emails and password managers, so whitespace and
     * case differences are normal input, not errors.
     */
    public static function base32Decode(string $encoded): string
    {
        $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');

        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $out = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($encoded) as $char) {
            $index = strpos($alphabet, $char);

            if ($index === false) {
                continue;
            }

            $buffer = ($buffer << 5) | $index;
            $bits += 5;

            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }

        return $out;
    }
}
