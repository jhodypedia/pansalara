<?php

namespace Tests\Unit;

use App\Support\InternalSigner;
use PHPUnit\Framework\TestCase;

class InternalSignerTest extends TestCase
{
    private const KEYS = ['test-key' => 'test-secret'];

    /**
     * @return array<string, string>
     */
    private function signedHeaders(
        string $method = 'POST',
        string $path = '/internal/v1/messages',
        string $body = '{"a":1}',
        ?int $timestampMs = null,
        string $keyId = 'test-key',
        string $secret = 'test-secret',
    ): array {
        $timestampMs ??= (int) floor(microtime(true) * 1000);
        $signature = InternalSigner::sign($secret, $keyId, $timestampMs, $method, $path, $body);

        return [
            'x-internal-key-id' => $keyId,
            'x-internal-timestamp' => (string) $timestampMs,
            'x-internal-signature' => $signature,
        ];
    }

    public function test_verifies_a_correctly_signed_request(): void
    {
        $result = InternalSigner::verify(
            $this->signedHeaders(),
            'POST',
            '/internal/v1/messages',
            '{"a":1}',
            self::KEYS,
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('test-key', $result['key_id']);
    }

    public function test_rejects_missing_headers(): void
    {
        $result = InternalSigner::verify([], 'POST', '/x', '', self::KEYS);

        $this->assertFalse($result['ok']);
        $this->assertSame('missing_headers', $result['code']);
    }

    public function test_rejects_an_unknown_key(): void
    {
        $result = InternalSigner::verify(
            $this->signedHeaders(keyId: 'other-key'),
            'POST',
            '/internal/v1/messages',
            '{"a":1}',
            self::KEYS,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('unknown_key', $result['code']);
    }

    public function test_rejects_a_tampered_body(): void
    {
        $result = InternalSigner::verify(
            $this->signedHeaders(),
            'POST',
            '/internal/v1/messages',
            '{"a":2}',
            self::KEYS,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('bad_signature', $result['code']);
    }

    public function test_rejects_a_tampered_path(): void
    {
        $result = InternalSigner::verify(
            $this->signedHeaders(),
            'POST',
            '/internal/v1/campaigns',
            '{"a":1}',
            self::KEYS,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('bad_signature', $result['code']);
    }

    public function test_rejects_a_stale_timestamp(): void
    {
        $stale = (int) floor(microtime(true) * 1000) - 600000;

        $result = InternalSigner::verify(
            $this->signedHeaders(timestampMs: $stale),
            'POST',
            '/internal/v1/messages',
            '{"a":1}',
            self::KEYS,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('expired', $result['code']);
    }

    public function test_accepts_a_timestamp_inside_the_window_in_either_direction(): void
    {
        $now = (int) floor(microtime(true) * 1000);

        foreach ([-60000, 60000] as $offset) {
            $result = InternalSigner::verify(
                $this->signedHeaders(timestampMs: $now + $offset),
                'POST',
                '/internal/v1/messages',
                '{"a":1}',
                self::KEYS,
                nowMs: $now,
            );

            $this->assertTrue($result['ok'], "offset {$offset} should be accepted");
        }
    }

    public function test_rejects_a_malformed_timestamp(): void
    {
        $result = InternalSigner::verify(
            [
                'x-internal-key-id' => 'test-key',
                'x-internal-timestamp' => 'not-a-number',
                'x-internal-signature' => 'deadbeef',
            ],
            'POST',
            '/x',
            '',
            self::KEYS,
        );

        $this->assertFalse($result['ok']);
        $this->assertSame('malformed_timestamp', $result['code']);
    }

    public function test_builds_headers_that_verify(): void
    {
        $headers = InternalSigner::headers(
            'test-key',
            'test-secret',
            'POST',
            '/internal/v1/messages',
            '{"a":1}',
            'req_1',
            'cor_1',
        );

        $lowercased = array_change_key_case($headers, CASE_LOWER);

        $result = InternalSigner::verify($lowercased, 'POST', '/internal/v1/messages', '{"a":1}', self::KEYS);

        $this->assertTrue($result['ok']);
        $this->assertArrayHasKey('x-request-id', $lowercased);
        $this->assertArrayHasKey('x-correlation-id', $lowercased);
    }

    public function test_supports_key_rotation(): void
    {
        $keys = ['test-key' => 'test-secret', 'new-key' => 'new-secret'];

        $result = InternalSigner::verify(
            $this->signedHeaders(),
            'POST',
            '/internal/v1/messages',
            '{"a":1}',
            $keys,
        );

        $this->assertTrue($result['ok']);
    }
}
