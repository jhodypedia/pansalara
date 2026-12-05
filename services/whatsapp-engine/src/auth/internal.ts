/**
 * Internal service authentication (HMAC-SHA256).
 *
 * Every call between Laravel, the Rust gateway, and this engine is signed. The
 * canonical string is byte-identical across the three implementations:
 *
 *   `${keyId}.${timestampMs}.${METHOD}.${path}.${sha256Hex(rawBody)}`
 *
 * Headers:
 *   X-Internal-Key-Id     key id (supports rotation)
 *   X-Internal-Timestamp  unix epoch milliseconds, string
 *   X-Internal-Signature  hex HMAC-SHA256
 *
 * Replay window is enforced by the receiver (default 300s). Comparison is
 * constant-time.
 */

import { createHash, createHmac, timingSafeEqual } from 'node:crypto';

export const INTERNAL_HEADERS = {
  keyId: 'x-internal-key-id',
  timestamp: 'x-internal-timestamp',
  signature: 'x-internal-signature',
  requestId: 'x-request-id',
  correlationId: 'x-correlation-id',
} as const;

export const DEFAULT_REPLAY_WINDOW_MS = 300_000;

export function sha256Hex(body: string | Buffer): string {
  return createHash('sha256').update(body).digest('hex');
}

export function canonicalString(input: {
  keyId: string;
  timestampMs: number;
  method: string;
  path: string;
  body: string | Buffer;
}): string {
  return [
    input.keyId,
    String(input.timestampMs),
    input.method.toUpperCase(),
    input.path,
    sha256Hex(input.body),
  ].join('.');
}

export function signInternalRequest(
  secret: string,
  input: { keyId: string; timestampMs: number; method: string; path: string; body: string | Buffer },
): string {
  return createHmac('sha256', secret).update(canonicalString(input)).digest('hex');
}

export interface VerifyOptions {
  /** Map of key id -> secret. More than one entry supports rotation. */
  keys: Record<string, string>;
  replayWindowMs?: number;
  now?: number;
}

export type VerifyResult =
  | { ok: true; keyId: string }
  | { ok: false; code: 'missing_headers' | 'unknown_key' | 'expired' | 'bad_signature'; detail: string };

export function verifyInternalRequest(
  headers: Record<string, string | string[] | undefined>,
  request: { method: string; path: string; body: string | Buffer },
  options: VerifyOptions,
): VerifyResult {
  const read = (name: string): string | null => {
    const raw = headers[name];
    if (Array.isArray(raw)) return raw[0] ?? null;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
  };

  const keyId = read(INTERNAL_HEADERS.keyId);
  const timestamp = read(INTERNAL_HEADERS.timestamp);
  const signature = read(INTERNAL_HEADERS.signature);

  if (!keyId || !timestamp || !signature) {
    return { ok: false, code: 'missing_headers', detail: 'Internal auth headers are incomplete.' };
  }

  const secret = options.keys[keyId];
  if (!secret) {
    return { ok: false, code: 'unknown_key', detail: `Unknown internal key id "${keyId}".` };
  }

  const timestampMs = Number(timestamp);
  if (!Number.isFinite(timestampMs) || timestampMs <= 0) {
    return { ok: false, code: 'expired', detail: 'Internal timestamp is not a number.' };
  }

  const now = options.now ?? Date.now();
  const window = options.replayWindowMs ?? DEFAULT_REPLAY_WINDOW_MS;
  if (Math.abs(now - timestampMs) > window) {
    return { ok: false, code: 'expired', detail: 'Internal request timestamp is outside the replay window.' };
  }

  const expected = signInternalRequest(secret, {
    keyId,
    timestampMs,
    method: request.method,
    path: request.path,
    body: request.body,
  });

  const expectedBuffer = Buffer.from(expected, 'hex');
  const actualBuffer = Buffer.from(signature, 'hex');

  if (expectedBuffer.length !== actualBuffer.length || !timingSafeEqual(expectedBuffer, actualBuffer)) {
    return { ok: false, code: 'bad_signature', detail: 'Internal request signature does not match.' };
  }

  return { ok: true, keyId };
}
