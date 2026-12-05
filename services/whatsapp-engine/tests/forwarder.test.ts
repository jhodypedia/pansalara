import { createServer, type Server } from 'node:http';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { EventForwarder } from '../src/events/forwarder.js';
import { createLogger } from '../src/logger.js';
import { verifyInternalRequest } from '../src/auth/internal.js';
import type { EngineEvent } from '@elena/shared-types';

const KEY_ID = 'fwd-key';
const SECRET = 'fwd-secret';

const logger = createLogger({ logLevel: 'silent', nodeEnv: 'test' });

interface Received {
  path: string;
  body: {
    device_id: string;
    event_seq: number;
    events: Array<Record<string, unknown>>;
  };
  verified: boolean;
}

let server: Server | null = null;
let received: Received[] = [];
let status = 202;
let baseUrl = '';

async function startGateway(): Promise<void> {
  received = [];

  server = createServer((request, response) => {
    const chunks: Buffer[] = [];
    request.on('data', (chunk: Buffer) => chunks.push(chunk));
    request.on('end', () => {
      const raw = Buffer.concat(chunks).toString('utf8');
      const verification = verifyInternalRequest(
        request.headers as Record<string, string | string[] | undefined>,
        { method: request.method ?? 'POST', path: request.url ?? '/', body: raw },
        { keys: { [KEY_ID]: SECRET } },
      );

      let parsed: Received['body'] = { device_id: '', event_seq: 0, events: [] };
      try {
        parsed = JSON.parse(raw) as Received['body'];
      } catch {
        // Leave the default; the assertions will show the empty batch.
      }

      received.push({ path: request.url ?? '/', body: parsed, verified: verification.ok });

      response.writeHead(status, { 'content-type': 'application/json' });
      response.end(JSON.stringify({ success: true }));
    });
  });

  await new Promise<void>((resolve) => {
    server?.listen(0, '127.0.0.1', () => resolve());
  });

  const address = server?.address();
  if (address === null || address === undefined || typeof address === 'string') {
    throw new Error('the test gateway did not bind a port');
  }

  baseUrl = `http://127.0.0.1:${address.port}`;
}

function statusEvent(deviceId: string, eventId: string): EngineEvent {
  return {
    eventId,
    deviceId,
    type: 'message.status',
    occurredAt: '2026-12-05T10:00:00.000Z',
    commandId: 'cmd-1',
    engineMessageId: 'wamid.1',
    status: 'SENT',
    failureClass: null,
    errorCode: null,
    errorMessage: null,
  } as EngineEvent;
}

function buildForwarder(overrides: Partial<ConstructorParameters<typeof EventForwarder>[0]> = {}) {
  return new EventForwarder({
    gatewayUrl: baseUrl,
    keyId: KEY_ID,
    keySecret: SECRET,
    logger,
    flushIntervalMs: 5,
    maxBackoffMs: 20,
    ...overrides,
  });
}

beforeEach(async () => {
  status = 202;
  await startGateway();
});

afterEach(async () => {
  if (server !== null) {
    await new Promise<void>((resolve) => server?.close(() => resolve()));
    server = null;
  }
});

describe('EventForwarder', () => {
  it('forwards a buffered event as a signed per-device batch', async () => {
    const forwarder = buildForwarder();

    forwarder.enqueue(statusEvent('device-1', 'evt-1'));
    await forwarder.flush();

    expect(received).toHaveLength(1);
    expect(received[0]?.path).toBe('/internal/v1/engine/events');
    expect(received[0]?.verified).toBe(true);
    expect(received[0]?.body.device_id).toBe('device-1');
    expect(received[0]?.body.events).toHaveLength(1);
    expect(received[0]?.body.events[0]?.['event_id']).toBe('evt-1');
    // The batch carries the event's own time under `at` as well, which is the
    // field name the documented batch shape uses.
    expect(received[0]?.body.events[0]?.['at']).toBe('2026-12-05T10:00:00.000Z');
  });

  it('groups events by device and keeps the sequence increasing', async () => {
    const forwarder = buildForwarder();

    forwarder.enqueue(statusEvent('device-a', 'evt-a1'));
    forwarder.enqueue(statusEvent('device-b', 'evt-b1'));
    forwarder.enqueue(statusEvent('device-a', 'evt-a2'));
    await forwarder.flush();

    const byDevice = new Map(received.map((r) => [r.body.device_id, r.body]));
    expect(byDevice.get('device-a')?.events).toHaveLength(2);
    expect(byDevice.get('device-b')?.events).toHaveLength(1);

    // A second flush must carry a strictly higher sequence, or the receiver
    // would treat it as a redelivery and drop it.
    forwarder.enqueue(statusEvent('device-a', 'evt-a3'));
    await forwarder.flush();

    const sequences = received.filter((r) => r.body.device_id === 'device-a').map((r) => r.body.event_seq);
    expect(sequences).toHaveLength(2);
    expect(sequences[1]).toBeGreaterThan(sequences[0] ?? 0);
  });

  it('buffers and retries when the gateway refuses the batch', async () => {
    status = 503;

    const forwarder = buildForwarder();

    forwarder.enqueue(statusEvent('device-1', 'evt-retry'));
    await forwarder.flush();

    // Nothing was accepted, so nothing is lost: the event is still held.
    expect(forwarder.stats().buffered).toBe(1);
    expect(forwarder.stats().failed).toBe(1);

    status = 202;
    await forwarder.flush();

    expect(received.some((r) => r.body.events.some((e) => e['event_id'] === 'evt-retry'))).toBe(true);
    expect(forwarder.stats().buffered).toBe(0);
  });

  it('drops the oldest events when the buffer is full and counts them', async () => {
    // Never flushed, so the buffer can only grow.
    const forwarder = buildForwarder({ maxBuffered: 3 });

    for (let i = 0; i < 6; i++) {
      forwarder.enqueue(statusEvent('device-1', `evt-${i}`));
    }

    const stats = forwarder.stats();
    expect(stats.dropped).toBe(3);
    // The three newest survive: a full buffer is a control-plane problem, and
    // keeping the newest is what lets an operator see the current state.
    expect(stats.buffered).toBe(3);
  });

  it('flushes what it can on stop', async () => {
    const forwarder = buildForwarder();

    forwarder.enqueue(statusEvent('device-1', 'evt-final'));
    await forwarder.stop();

    expect(received).toHaveLength(1);
    expect(received[0]?.body.events[0]?.['event_id']).toBe('evt-final');
  });

  it('does not throw when the gateway is unreachable', async () => {
    const forwarder = buildForwarder({ gatewayUrl: 'http://127.0.0.1:1' });

    // The adapter's socket loop calls this; an exception would break message
    // handling for a control-plane problem.
    expect(() => forwarder.enqueue(statusEvent('device-1', 'evt-offline'))).not.toThrow();
    await forwarder.flush();

    expect(forwarder.stats().failed).toBe(1);
    expect(forwarder.stats().buffered).toBe(1);
  });
});
