import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { resolveConfig } from '../src/config.js';
import { createLogger } from '../src/logger.js';
import { createAdapter } from '../src/adapters/elaina-baileys.adapter.js';
import { buildServer } from '../src/server.js';
import { UnsupportedCapabilityError } from '../src/types/adapter.js';
import { FakeDriver } from './support/fake-driver.js';
import { signInternalRequest, INTERNAL_HEADERS } from '../src/auth/internal.js';

const SECRET = 'test-secret';
const KEY_ID = 'test';

let dataDir: string;
let app: Awaited<ReturnType<typeof buildServer>>;
let baseUrl: string;

async function signedFetch(
  path: string,
  init: { method?: string; body?: unknown } = {},
): Promise<Response> {
  const method = init.method ?? 'GET';
  const body = init.body === undefined ? '' : JSON.stringify(init.body);
  const timestampMs = Date.now();
  const signature = signInternalRequest(SECRET, {
    keyId: KEY_ID,
    timestampMs,
    method,
    path,
    body,
  });

  return fetch(`${baseUrl}${path}`, {
    method,
    headers: {
      'content-type': 'application/json',
      [INTERNAL_HEADERS.keyId]: KEY_ID,
      [INTERNAL_HEADERS.timestamp]: String(timestampMs),
      [INTERNAL_HEADERS.signature]: signature,
      [INTERNAL_HEADERS.requestId]: 'req_test',
      [INTERNAL_HEADERS.correlationId]: 'cor_test',
    },
    ...(body ? { body } : {}),
  });
}

beforeEach(async () => {
  dataDir = await mkdtemp(join(tmpdir(), 'elena-engine-'));

  const config = resolveConfig({
    NODE_ENV: 'test',
    ENGINE_DATA_DIR: dataDir,
    ENGINE_LOG_LEVEL: 'silent',
    ENGINE_INTERNAL_KEY_ID: KEY_ID,
    ENGINE_INTERNAL_KEY_SECRET: SECRET,
  });

  const logger = createLogger(config);
  // The HTTP tests exercise the *transport*: signature verification, validation,
  // and error mapping. The adapter is initialized with a fake driver so no real
  // socket is possible, and the behaviour under test is the route's, not the
  // package's.
  const adapter = createAdapter({ driver: new FakeDriver({ media: true }) });
  await adapter.initialize({
    dataDir: config.dataDir,
    sessionKey: config.sessionKey,
    maxDevices: config.maxDevices,
    logLevel: config.logLevel,
    liveConnections: config.liveConnections,
  });

  app = await buildServer({ config, logger, adapter });
  await app.listen({ host: '127.0.0.1', port: 0 });

  const address = app.server.address();
  if (!address || typeof address === 'string') throw new Error('expected a TCP address');
  baseUrl = `http://127.0.0.1:${address.port}`;
});

afterEach(async () => {
  await app.close();
  await rm(dataDir, { recursive: true, force: true });
});

describe('engine probes', () => {
  it('serves liveness without authentication', async () => {
    const response = await fetch(`${baseUrl}/healthz`);
    expect(response.status).toBe(200);

    const body = (await response.json()) as { status: string; service: string };
    expect(body.status).toBe('ok');
    expect(body.service).toBe('whatsapp-engine');
  });

  it('reports readiness from real filesystem probes', async () => {
    const response = await fetch(`${baseUrl}/readyz`);
    expect(response.status).toBe(200);

    const body = (await response.json()) as { ready: boolean; checks: Array<{ name: string; ok: boolean }> };
    expect(body.ready).toBe(true);
    expect(body.checks.map((check) => check.name).sort()).toEqual(['data_dir', 'session_key']);
    expect(body.checks.every((check) => check.ok)).toBe(true);
  });

  it('publishes a capability document that claims nothing undocumented', async () => {
    const response = await fetch(`${baseUrl}/version`);
    expect(response.status).toBe(200);

    const body = (await response.json()) as {
      capabilities: {
        media: boolean;
        qrLogin: boolean;
        pairingCodeLogin: boolean;
        deliveryReceipts: boolean;
        readReceipts: boolean;
        supportedSendTypes: string[];
        unsupportedSendTypes: string[];
        deferredSendTypes: string[];
      };
    };

    // Documented and implemented.
    expect(body.capabilities.pairingCodeLogin).toBe(true);
    expect(body.capabilities.supportedSendTypes.sort()).toEqual(
      ['document', 'image', 'location', 'text', 'video'].sort(),
    );

    // Blocked by a documented gap, so they must stay false: QR (O1), delivery
    // and read receipts (O3/O4).
    expect(body.capabilities.qrLogin).toBe(false);
    expect(body.capabilities.deliveryReceipts).toBe(false);
    expect(body.capabilities.readReceipts).toBe(false);

    // A type the engine refuses is never advertised as supported, and the
    // document distinguishes "no documented shape" from "documented but
    // withheld" (L3.2 vs L3.3).
    for (const type of ['sticker', 'contact', 'reaction']) {
      expect(body.capabilities.supportedSendTypes).not.toContain(type);
      expect(body.capabilities.unsupportedSendTypes).toContain(type);
    }
    for (const type of ['poll', 'album', 'audio', 'interactive']) {
      expect(body.capabilities.supportedSendTypes).not.toContain(type);
      expect(body.capabilities.deferredSendTypes).toContain(type);
    }
  });
});

describe('engine authentication', () => {
  it('rejects a request with no signature', async () => {
    const response = await fetch(`${baseUrl}/engine/v1/devices/dev1/status`);
    expect(response.status).toBe(401);

    const body = (await response.json()) as { error: string };
    expect(body.error).toBe('unauthenticated');
  });

  it('rejects a request signed with the wrong secret', async () => {
    const path = '/engine/v1/devices/dev1/status';
    const timestampMs = Date.now();
    const signature = signInternalRequest('wrong-secret', {
      keyId: KEY_ID,
      timestampMs,
      method: 'GET',
      path,
      body: '',
    });

    const response = await fetch(`${baseUrl}${path}`, {
      headers: {
        [INTERNAL_HEADERS.keyId]: KEY_ID,
        [INTERNAL_HEADERS.timestamp]: String(timestampMs),
        [INTERNAL_HEADERS.signature]: signature,
      },
    });

    expect(response.status).toBe(401);
  });

  it('rejects an unsigned write even when the payload is valid', async () => {
    const response = await fetch(`${baseUrl}/engine/v1/devices/dev1/send`, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ command_id: 'c1', to: '6281', payload: { type: 'text', text: 'hi' } }),
    });

    expect(response.status).toBe(401);
  });
});

describe('engine contract behaviour', () => {
  it('refuses a send to a device with no open session, with a typed conflict', async () => {
    const response = await signedFetch('/engine/v1/devices/dev1/send', {
      method: 'POST',
      body: { command_id: 'cmd_1', to: '628123456789', payload: { type: 'text', text: 'hello' } },
    });

    // 409, not a 500 and not a fake 202: the documented send call requires an
    // open socket, and this device has none.
    expect(response.status).toBe(409);

    const body = (await response.json()) as { error: string };
    expect(body.error).toBe('device_not_connected');
  });

  it('refuses to open a real socket when live connections are disabled', async () => {
    const response = await signedFetch('/engine/v1/devices/dev1/connect', {
      method: 'POST',
      body: { method: 'pairing_code', phone: '6281234567890' },
    });

    // The test/CI configuration sets ENGINE_LIVE_CONNECTIONS=false. The engine
    // must say so rather than return an "accepted" that opened nothing.
    expect(response.status).toBe(503);
    const body = (await response.json()) as { error: string };
    expect(body.error).toBe('dependency_unavailable');
  });

  it('publishes observation diagnostics for the ledger, without inventing statuses', async () => {
    const response = await signedFetch('/engine/v1/devices/dev1/observations');
    expect(response.status).toBe(200);

    const body = (await response.json()) as {
      device_id: string;
      observationCounts: Record<string, number>;
      hasStoredSession: boolean;
    };
    expect(body.device_id).toBe('dev1');
    expect(body.observationCounts).toEqual({});
    expect(body.hasStoredSession).toBe(false);
  });

  it('returns 400 for a malformed send payload instead of 500', async () => {
    const response = await signedFetch('/engine/v1/devices/dev1/send', {
      method: 'POST',
      body: { command_id: 'cmd_1', to: '628123456789', payload: { type: 'text', text: '' } },
    });

    expect(response.status).toBe(400);
    const body = (await response.json()) as { error: string };
    expect(body.error).toBe('validation_error');
  });

  it('rejects an unknown payload type', async () => {
    const response = await signedFetch('/engine/v1/devices/dev1/send', {
      method: 'POST',
      body: { command_id: 'cmd_1', to: '6281', payload: { type: 'sticker', url: 'x' } },
    });

    expect(response.status).toBe(400);
  });

  it('maps the QR capability gap to an explicit unsupported error', async () => {
    const response = await signedFetch('/engine/v1/devices/dev1/connect', {
      method: 'POST',
      body: { method: 'qr' },
    });

    // QR is blocked until ledger entry O1 records the payload shape. The error
    // names the exact entry so a caller can tell why, and no QR is rendered.
    expect(response.status).toBe(422);
    const body = (await response.json()) as { capability: string; limitation_ref: string };
    expect(body.capability).toBe('qr_login');
    expect(body.limitation_ref).toContain('O1');
  });

  it('404s an unknown route with a JSON error envelope', async () => {
    const response = await signedFetch('/engine/v1/nope');
    expect(response.status).toBe(404);
    const body = (await response.json()) as { error: string };
    expect(body.error).toBe('not_found');
  });
});

describe('adapter error contract', () => {
  it('carries the limitation reference on every unsupported capability', () => {
    const error = new UnsupportedCapabilityError('send_sticker', 'docs/BAILEYS_LIMITATIONS.md L3.2');
    expect(error.capability).toBe('send_sticker');
    expect(error.limitationRef).toBe('docs/BAILEYS_LIMITATIONS.md L3.2');
    expect(error.message).toContain('BAILEYS_LIMITATIONS');
    expect(error.name).toBe('UnsupportedCapabilityError');
  });
});
