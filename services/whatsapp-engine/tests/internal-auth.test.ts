import { describe, expect, it } from 'vitest';
import {
  canonicalString,
  signInternalRequest,
  verifyInternalRequest,
  INTERNAL_HEADERS,
} from '../src/auth/internal.js';

const SECRET = 'test-secret-value';
const KEY_ID = 'test-key';
const BODY = JSON.stringify({ hello: 'world' });

function signedHeaders(overrides: Record<string, string | undefined> = {}, timestampMs = Date.now()) {
  const signature = signInternalRequest(SECRET, {
    keyId: KEY_ID,
    timestampMs,
    method: 'POST',
    path: '/engine/v1/devices/dev1/send',
    body: BODY,
  });

  return {
    [INTERNAL_HEADERS.keyId]: KEY_ID,
    [INTERNAL_HEADERS.timestamp]: String(timestampMs),
    [INTERNAL_HEADERS.signature]: signature,
    ...overrides,
  } as Record<string, string | string[] | undefined>;
}

const request = { method: 'POST', path: '/engine/v1/devices/dev1/send', body: BODY };

describe('internal request signing', () => {
  it('builds a deterministic canonical string', () => {
    const first = canonicalString({ keyId: KEY_ID, timestampMs: 1000, method: 'post', path: '/x', body: 'a' });
    const second = canonicalString({ keyId: KEY_ID, timestampMs: 1000, method: 'POST', path: '/x', body: 'a' });
    expect(first).toBe(second);
    expect(first.split('.')).toHaveLength(5);
  });

  it('verifies a correctly signed request', () => {
    const result = verifyInternalRequest(signedHeaders(), request, { keys: { [KEY_ID]: SECRET } });
    expect(result).toEqual({ ok: true, keyId: KEY_ID });
  });

  it('rejects a request with no auth headers', () => {
    const result = verifyInternalRequest({}, request, { keys: { [KEY_ID]: SECRET } });
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.code).toBe('missing_headers');
  });

  it('rejects an unknown key id', () => {
    const result = verifyInternalRequest(signedHeaders(), request, { keys: { other: SECRET } });
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.code).toBe('unknown_key');
  });

  it('rejects a tampered body', () => {
    const result = verifyInternalRequest(signedHeaders(), { ...request, body: '{"hello":"tampered"}' }, {
      keys: { [KEY_ID]: SECRET },
    });
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.code).toBe('bad_signature');
  });

  it('rejects a tampered path', () => {
    const result = verifyInternalRequest(signedHeaders(), { ...request, path: '/engine/v1/other' }, {
      keys: { [KEY_ID]: SECRET },
    });
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.code).toBe('bad_signature');
  });

  it('rejects a request outside the replay window', () => {
    const stale = Date.now() - 10 * 60 * 1000;
    const result = verifyInternalRequest(signedHeaders({}, stale), request, { keys: { [KEY_ID]: SECRET } });
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.code).toBe('expired');
  });

  it('accepts a timestamp inside the replay window regardless of skew direction', () => {
    const future = Date.now() + 30_000;
    const result = verifyInternalRequest(signedHeaders({}, future), request, { keys: { [KEY_ID]: SECRET } });
    expect(result.ok).toBe(true);
  });

  it('rejects a non-numeric timestamp', () => {
    const result = verifyInternalRequest(
      signedHeaders({ [INTERNAL_HEADERS.timestamp]: 'not-a-number' }),
      request,
      { keys: { [KEY_ID]: SECRET } },
    );
    expect(result.ok).toBe(false);
    if (!result.ok) expect(result.code).toBe('expired');
  });

  it('supports key rotation by accepting either configured key', () => {
    const oldHeaders = signedHeaders();
    const result = verifyInternalRequest(oldHeaders, request, {
      keys: { [KEY_ID]: SECRET, 'new-key': 'new-secret' },
    });
    expect(result.ok).toBe(true);
  });
});
