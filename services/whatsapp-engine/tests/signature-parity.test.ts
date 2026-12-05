/**
 * Cross-language signature parity.
 *
 * The vector is asserted identically by the Rust (`crates/shared/tests/vector_test.rs`)
 * and PHP (`tests/Unit/SignatureParityTest.php`) suites. Three independent
 * implementations of the canonical string must agree byte for byte, or internal
 * calls between services would fail in production and nowhere else.
 */

import { describe, expect, it } from 'vitest';
import { canonicalString, signInternalRequest } from '../src/auth/internal.js';

const KEY_ID = 'parity-key';
const SECRET = 'parity-secret';
const TIMESTAMP_MS = 1_800_000_000_000;
const METHOD = 'POST';
const PATH = '/internal/v1/messages';
const BODY = '{"id":"01J000000000000000000000","tenant_id":"t1"}';

const EXPECTED_CANONICAL =
  'parity-key.1800000000000.POST./internal/v1/messages.ba8eac30039adeef11c2e273603d7b1ff4243dc7329a3d412b21f10ab4a32567';
const EXPECTED_SIGNATURE = 'd464cdec55c0e3ca462adc795a76a871d7c07103c1b44b934cb1206cf9a0a3b5';

describe('cross-language signature vector', () => {
  it('builds the exact canonical string', () => {
    expect(canonicalString({ keyId: KEY_ID, timestampMs: TIMESTAMP_MS, method: METHOD, path: PATH, body: BODY }))
      .toBe(EXPECTED_CANONICAL);
  });

  it('produces the exact HMAC signature', () => {
    expect(signInternalRequest(SECRET, {
      keyId: KEY_ID,
      timestampMs: TIMESTAMP_MS,
      method: METHOD,
      path: PATH,
      body: BODY,
    })).toBe(EXPECTED_SIGNATURE);
  });

  it('treats a lowercase method identically', () => {
    expect(signInternalRequest(SECRET, {
      keyId: KEY_ID,
      timestampMs: TIMESTAMP_MS,
      method: 'post',
      path: PATH,
      body: BODY,
    })).toBe(EXPECTED_SIGNATURE);
  });
});
