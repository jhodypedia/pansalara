<?php

namespace Tests\Unit;

use App\Support\InternalSigner;
use PHPUnit\Framework\TestCase;

/**
 * Cross-language signature parity.
 *
 * The same vector is asserted by `crates/shared/tests/vector_test.rs` and
 * `services/whatsapp-engine/tests/signature-parity.test.ts`. Three independent
 * implementations must agree byte for byte.
 */
class SignatureParityTest extends TestCase
{
    private const KEY_ID = 'parity-key';

    private const SECRET = 'parity-secret';

    private const TIMESTAMP_MS = 1800000000000;

    private const METHOD = 'POST';

    private const PATH = '/internal/v1/messages';

    private const BODY = '{"id":"01J000000000000000000000","tenant_id":"t1"}';

    private const EXPECTED_CANONICAL = 'parity-key.1800000000000.POST./internal/v1/messages.ba8eac30039adeef11c2e273603d7b1ff4243dc7329a3d412b21f10ab4a32567';

    private const EXPECTED_SIGNATURE = 'd464cdec55c0e3ca462adc795a76a871d7c07103c1b44b934cb1206cf9a0a3b5';

    public function test_canonical_string_matches_the_cross_language_vector(): void
    {
        $canonical = InternalSigner::canonicalString(
            self::KEY_ID,
            self::TIMESTAMP_MS,
            self::METHOD,
            self::PATH,
            self::BODY,
        );

        $this->assertSame(self::EXPECTED_CANONICAL, $canonical);
    }

    public function test_signature_matches_the_cross_language_vector(): void
    {
        $signature = InternalSigner::sign(
            self::SECRET,
            self::KEY_ID,
            self::TIMESTAMP_MS,
            self::METHOD,
            self::PATH,
            self::BODY,
        );

        $this->assertSame(self::EXPECTED_SIGNATURE, $signature);
    }

    public function test_lowercase_method_produces_the_same_signature(): void
    {
        $signature = InternalSigner::sign(
            self::SECRET,
            self::KEY_ID,
            self::TIMESTAMP_MS,
            'post',
            self::PATH,
            self::BODY,
        );

        $this->assertSame(self::EXPECTED_SIGNATURE, $signature);
    }
}
