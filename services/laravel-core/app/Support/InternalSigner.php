<?php

namespace App\Support;

/**
 * Internal HMAC-SHA256 request signing.
 *
 * Byte-identical to the Node and Rust implementations. The canonical string is:
 *
 *   {keyId}.{timestampMs}.{METHOD}.{path}.{sha256hex(rawBody)}
 *
 * Laravel uses this to sign outbound calls to the gateway and the engine, and to
 * verify inbound calls from them.
 */
final class InternalSigner
{
    public const HEADER_KEY_ID = 'X-Internal-Key-Id';

    public const HEADER_TIMESTAMP = 'X-Internal-Timestamp';

    public const HEADER_SIGNATURE = 'X-Internal-Signature';

    public const HEADER_REQUEST_ID = 'X-Request-Id';

    public const HEADER_CORRELATION_ID = 'X-Correlation-Id';

    public static function sha256Hex(string $body): string
    {
        return hash('sha256', $body);
    }

    public static function canonicalString(
        string $keyId,
        int $timestampMs,
        string $method,
        string $path,
        string $body,
    ): string {
        return implode('.', [
            $keyId,
            (string) $timestampMs,
            strtoupper($method),
            $path,
            self::sha256Hex($body),
        ]);
    }

    public static function sign(
        string $secret,
        string $keyId,
        int $timestampMs,
        string $method,
        string $path,
        string $body,
    ): string {
        return hash_hmac(
            'sha256',
            self::canonicalString($keyId, $timestampMs, $method, $path, $body),
            $secret,
        );
    }

    /**
     * Builds the header set for an outbound internal request.
     *
     * @return array<string, string>
     */
    public static function headers(
        string $keyId,
        string $secret,
        string $method,
        string $path,
        string $body,
        ?string $requestId = null,
        ?string $correlationId = null,
    ): array {
        $timestampMs = (int) floor(microtime(true) * 1000);

        $headers = [
            self::HEADER_KEY_ID => $keyId,
            self::HEADER_TIMESTAMP => (string) $timestampMs,
            self::HEADER_SIGNATURE => self::sign($secret, $keyId, $timestampMs, $method, $path, $body),
        ];

        if ($requestId !== null) {
            $headers[self::HEADER_REQUEST_ID] = $requestId;
        }

        if ($correlationId !== null) {
            $headers[self::HEADER_CORRELATION_ID] = $correlationId;
        }

        return $headers;
    }

    /**
     * Verifies an inbound internal request. Comparison is constant time.
     *
     * @param  array<string, string|null>  $headers  lowercased header names
     * @param  array<string, string>  $keys  key id => secret
     * @return array{ok: true, key_id: string}|array{ok: false, code: string, detail: string}
     */
    public static function verify(
        array $headers,
        string $method,
        string $path,
        string $body,
        array $keys,
        int $replayWindowMs = 300000,
        ?int $nowMs = null,
    ): array {
        $keyId = $headers[strtolower(self::HEADER_KEY_ID)] ?? null;
        $timestamp = $headers[strtolower(self::HEADER_TIMESTAMP)] ?? null;
        $signature = $headers[strtolower(self::HEADER_SIGNATURE)] ?? null;

        if ($keyId === null || $timestamp === null || $signature === null) {
            return ['ok' => false, 'code' => 'missing_headers', 'detail' => 'Internal auth headers are incomplete.'];
        }

        $secret = $keys[$keyId] ?? null;
        if ($secret === null) {
            return ['ok' => false, 'code' => 'unknown_key', 'detail' => 'Unknown internal key id.'];
        }

        if (! is_numeric($timestamp)) {
            return ['ok' => false, 'code' => 'malformed_timestamp', 'detail' => 'Internal timestamp is not a number.'];
        }

        $timestampMs = (int) $timestamp;
        $nowMs ??= (int) floor(microtime(true) * 1000);

        if (abs($nowMs - $timestampMs) > $replayWindowMs) {
            return ['ok' => false, 'code' => 'expired', 'detail' => 'Internal request timestamp is outside the replay window.'];
        }

        $expected = self::sign($secret, $keyId, $timestampMs, $method, $path, $body);

        if (! hash_equals($expected, $signature)) {
            return ['ok' => false, 'code' => 'bad_signature', 'detail' => 'Internal request signature does not match.'];
        }

        return ['ok' => true, 'key_id' => $keyId];
    }
}
