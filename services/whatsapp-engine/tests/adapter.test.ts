/**
 * Adapter contract tests.
 *
 * These drive `ElainaBaileysAdapter` through its own interface with a fake
 * `WaDriver`. The package is never mocked and never imported here: the tests
 * assert the adapter's policy (state machine, capability gating, error mapping,
 * normalization, draining), which is the part this repository owns.
 *
 * Anything the *package* does is verified in the authorized manual session
 * described in `docs/BAILEYS_API_REFERENCE.md` §11, not here.
 */

import { mkdtemp, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { ElainaBaileysAdapter, PLATFORM_SOCKET_OPTIONS } from '../src/adapters/elaina-baileys.adapter.js';
import { UnsupportedCapabilityError, type EngineConfig } from '../src/types/adapter.js';
import {
  DeviceNotConnectedError,
  DeviceNotPairedError,
  LiveConnectionsDisabledError,
  PairingConflictError,
  PairingRateLimitedError,
  SendRejectedError,
} from '../src/types/errors.js';
import { DeviceLeaseConflictError, MemoryLeaseStore } from '../src/connection/lease.js';
import {
  sealSession,
  sessionPaths,
  unsealSession,
  deriveDeviceKey,
} from '../src/session/vault.js';
import type { DeviceStatus, EngineEvent } from '@elena/shared-types';
import {
  FakeDriver,
  OPEN_UPDATE,
  closeUpdate,
  settle,
  undocumentedConnection,
  upsertBatch,
} from './support/fake-driver.js';

const SESSION_KEY = 'a'.repeat(64);

let dataDir: string;
let driver: FakeDriver;
let adapter: ElainaBaileysAdapter;
let events: EngineEvent[];

function config(overrides: Partial<EngineConfig> = {}): EngineConfig {
  return {
    dataDir,
    sessionKey: SESSION_KEY,
    maxDevices: 5,
    logLevel: 'silent',
    liveConnections: true,
    ...overrides,
  };
}

async function makeAdapter(options: {
  driver?: FakeDriver;
  leaseStore?: MemoryLeaseStore;
  liveConnections?: boolean;
  maxDevices?: number;
} = {}): Promise<{ adapter: ElainaBaileysAdapter; driver: FakeDriver }> {
  const fake = options.driver ?? new FakeDriver();
  const instance = new ElainaBaileysAdapter({
    driver: fake,
    leaseStore: options.leaseStore ?? new MemoryLeaseStore(),
  });
  await instance.initialize(
    config({
      liveConnections: options.liveConnections ?? true,
      maxDevices: options.maxDevices ?? 5,
    }),
  );
  return { adapter: instance, driver: fake };
}

/** Connects a device and drives it to the documented `open` state. */
async function connectAndOpen(deviceId = 'dev_1'): Promise<void> {
  await adapter.connect(deviceId, { method: 'pairing_code' });
  await driver.lastSocket.emit(OPEN_UPDATE);
  await settle();
}

async function statusOf(deviceId = 'dev_1'): Promise<DeviceStatus> {
  return (await adapter.getConnectionStatus(deviceId)).status;
}

beforeEach(async () => {
  dataDir = await mkdtemp(join(tmpdir(), 'elena-adapter-'));
  const built = await makeAdapter();
  adapter = built.adapter;
  driver = built.driver;
  events = [];
  adapter.onEvent((event) => events.push(event));
});

afterEach(async () => {
  await adapter.shutdown().catch(() => undefined);
  await rm(dataDir, { recursive: true, force: true });
});

/* -------------------------------------------------------------------------- */
/* Capability document                                                        */
/* -------------------------------------------------------------------------- */

describe('capability document', () => {
  it('advertises only documented capabilities', () => {
    const capabilities = adapter.capabilities();

    expect(capabilities.packageName).toBe('@rexxhayanasi/elaina-baileys');
    expect(capabilities.packageVersion).toBe('1.4.7');
    expect(capabilities.pairingCodeLogin).toBe(true);
    expect(capabilities.numberVerification).toBe(true);
    expect(capabilities.accountHealthSignals).toBe(true);

    // Blocked by documentation gaps, and stated as such.
    expect(capabilities.qrLogin).toBe(false);
    expect(capabilities.deliveryReceipts).toBe(false);
    expect(capabilities.readReceipts).toBe(false);

    expect(capabilities.supportedSendTypes).toEqual(['text', 'image', 'video', 'document', 'location']);
  });

  it('separates "no documented shape" from "documented but withheld"', () => {
    const capabilities = adapter.capabilities();

    // S2 shows no sendMessage payload for these: sending would be a guess.
    expect(capabilities.unsupportedSendTypes.sort()).toEqual(
      ['contact', 'reaction', 'sticker', 'view_once_text'].sort(),
    );

    // S2 *does* document these shapes; they are withheld by policy (L3.3), and
    // the document says so rather than implying the package cannot do it.
    expect(capabilities.deferredSendTypes.sort()).toEqual(
      ['album', 'audio', 'interactive', 'poll'].sort(),
    );

    // A deferred type is never advertised as supported.
    for (const type of capabilities.deferredSendTypes) {
      expect(capabilities.supportedSendTypes).not.toContain(type as never);
    }
  });

  it('reports media availability from the documented probe, not a hardcoded yes', async () => {
    const withoutMedia = await makeAdapter({ driver: new FakeDriver({ media: false }) });
    expect(withoutMedia.adapter.capabilities().media).toBe(false);

    const withMedia = await makeAdapter({ driver: new FakeDriver({ media: true }) });
    expect(withMedia.adapter.capabilities().media).toBe(true);
  });

  it('never advertises a send type it will refuse', () => {
    const capabilities = adapter.capabilities();

    for (const type of [
      ...capabilities.unsupportedSendTypes,
      ...capabilities.deferredSendTypes,
    ]) {
      expect(capabilities.supportedSendTypes).not.toContain(type as never);
    }
  });
});

/* -------------------------------------------------------------------------- */
/* Live-connection gate                                                       */
/* -------------------------------------------------------------------------- */

describe('live connection gate', () => {
  it('refuses to open a socket when live connections are disabled', async () => {
    const disabled = await makeAdapter({ liveConnections: false });

    await expect(disabled.adapter.connect('dev_x')).rejects.toBeInstanceOf(LiveConnectionsDisabledError);
    // Nothing was opened: the refusal happened before the driver was touched.
    expect(disabled.driver.opens).toHaveLength(0);
  });
});

/* -------------------------------------------------------------------------- */
/* QR                                                                         */
/* -------------------------------------------------------------------------- */

describe('QR login', () => {
  it('is refused with the exact ledger entry, and no fake QR is produced', async () => {
    await expect(adapter.connect('dev_1', { method: 'qr' })).rejects.toMatchObject({
      capability: 'qr_login',
    });

    expect(driver.opens).toHaveLength(0);
    expect(events.filter((event) => event.type === 'qr.updated')).toHaveLength(0);
  });

  it('names the observation entry that must close before QR can ship', async () => {
    const error = await adapter
      .connect('dev_1', { method: 'qr' })
      .catch((caught: UnsupportedCapabilityError) => caught);

    expect(error).toBeInstanceOf(UnsupportedCapabilityError);
    expect((error as UnsupportedCapabilityError).limitationRef).toContain('O1');
  });
});

/* -------------------------------------------------------------------------- */
/* Connection lifecycle                                                       */
/* -------------------------------------------------------------------------- */

describe('connection lifecycle', () => {
  it('reports CONNECTED only from the documented open value', async () => {
    await adapter.connect('dev_1');
    expect(await statusOf()).toBe('INITIALIZING');

    await driver.lastSocket.emit(OPEN_UPDATE);
    await settle();
    expect(await statusOf()).toBe('CONNECTED');
  });

  it('records the documented disconnect code and reconnects with backoff', async () => {
    await connectAndOpen();

    await driver.lastSocket.emit(closeUpdate(428, 'connection closed'));
    await settle();

    const status = await adapter.getConnectionStatus('dev_1');
    expect(status.status).toBe('RECONNECTING');
    expect(status.lastStatusCode).toBe(428);
  });

  it('moves to LOGGED_OUT on the one documented status code', async () => {
    await connectAndOpen();

    // 401 is `DisconnectReason.loggedOut` (API ref §4.3).
    await driver.lastSocket.emit(closeUpdate(401, 'logged out'));
    await settle();

    const status = await adapter.getConnectionStatus('dev_1');
    expect(status.status).toBe('LOGGED_OUT');
    expect(status.authState).toBe('REVOKED');
  });

  it('treats every other code generically instead of inventing a meaning', async () => {
    await connectAndOpen();

    // 440 is `connectionReplaced` in the enum, but only `loggedOut` is
    // documented, so the adapter must reconnect rather than assume.
    await driver.lastSocket.emit(closeUpdate(440, 'replaced'));
    await settle();

    expect(await statusOf()).toBe('RECONNECTING');
  });

  it('emits a connection.state event for every transition', async () => {
    await connectAndOpen();

    const states = events
      .filter((event) => event.type === 'connection.state')
      .map((event) => (event as { status: DeviceStatus }).status);

    expect(states).toContain('INITIALIZING');
    expect(states).toContain('CONNECTED');
  });

  it('ignores an undocumented intermediate connection value', async () => {
    await connectAndOpen();
    const before = events.length;

    await driver.lastSocket.emit(undocumentedConnection('connecting'));
    await settle();

    // Recorded as a no-op: no transition, no invented state.
    expect(await statusOf()).toBe('CONNECTED');
    expect(events.length).toBe(before);
  });

  it('opens with the documented option subset and no more', async () => {
    await adapter.connect('dev_1');

    const options = driver.lastSocket.passedOptions.socketOptions;
    expect(options['markOnlineOnConnect']).toBe(false);
    expect(options['syncFullHistory']).toBe(false);
    // The two platform departures from the documented default.
    expect(PLATFORM_SOCKET_OPTIONS['markOnlineOnConnect']).toBe(false);
    expect(PLATFORM_SOCKET_OPTIONS['syncFullHistory']).toBe(false);
  });

  it('wires creds.update to saveCreds, as the documentation requires', async () => {
    await adapter.connect('dev_1');
    const session = driver.lastSession;

    expect(driver.lastSocket.ev.hasCredsHandler).toBe(true);
    await driver.lastSocket.ev.flushCreds();
    expect(session.saveCredsCalls).toBe(1);
  });
});

/* -------------------------------------------------------------------------- */
/* Device lease                                                               */
/* -------------------------------------------------------------------------- */

describe('per-device lease', () => {
  it('refuses a second worker on the same device', async () => {
    const shared = new MemoryLeaseStore();
    const first = await makeAdapter({ leaseStore: shared });
    const second = await makeAdapter({ leaseStore: shared });

    await first.adapter.connect('dev_1');

    await expect(second.adapter.connect('dev_1')).rejects.toBeInstanceOf(DeviceLeaseConflictError);
    // The second worker never opened a socket on the shared auth state.
    expect(second.driver.opens).toHaveLength(0);
  });

  it('releases the lease on disconnect, so another worker may take over', async () => {
    const shared = new MemoryLeaseStore();
    const first = await makeAdapter({ leaseStore: shared });
    const second = await makeAdapter({ leaseStore: shared });

    await first.adapter.connect('dev_1');
    await first.adapter.disconnect('dev_1');

    await expect(second.adapter.connect('dev_1')).resolves.toMatchObject({ deviceId: 'dev_1' });
  });

  it('enforces the configured device limit', async () => {
    const limited = await makeAdapter({ maxDevices: 1 });
    await limited.adapter.connect('dev_1');

    await expect(limited.adapter.connect('dev_2')).rejects.toThrow(/configured maximum/);
  });
});

/* -------------------------------------------------------------------------- */
/* Sends                                                                      */
/* -------------------------------------------------------------------------- */

describe('sending', () => {
  it('refuses a send before the documented open state', async () => {
    await adapter.connect('dev_1');

    await expect(adapter.sendText('dev_1', '15550001111@s.whatsapp.net', 'hi')).rejects.toBeInstanceOf(
      DeviceNotConnectedError,
    );
  });

  it('sends text through the documented content shape and records SENT', async () => {
    await connectAndOpen();

    const result = await adapter.sendText('dev_1', '15550001111@s.whatsapp.net', 'hello');

    expect(driver.lastSocket.sends).toHaveLength(1);
    expect(driver.lastSocket.sends[0]!.content).toEqual({ text: 'hello' });
    expect(result.status).toBe('SENT');
    expect(result.engineMessageId).toBe('MSG_1');
  });

  it('never advances past SENT, because delivery evidence is unspecified', async () => {
    await connectAndOpen();
    await adapter.sendText('dev_1', '15550001111@s.whatsapp.net', 'hello');

    const statuses = events
      .filter((event) => event.type === 'message.status')
      .map((event) => (event as { status: string }).status);

    // No DELIVERED or READ may be emitted from a send resolving.
    expect(statuses).not.toContain('DELIVERED');
    expect(statuses).not.toContain('READ');
  });

  it('maps a documented image send to a local path, never a buffer', async () => {
    await connectAndOpen();

    await adapter.sendMedia('dev_1', '15550001111@s.whatsapp.net', {
      ref: { bucket: 'b', key: 'k', mime: 'image/jpeg', bytes: 10, sha256: 'x' },
      path: '/tmp/elena/x.jpg',
      caption: 'look',
    });

    const content = driver.lastSocket.sends[0]!.content;
    expect(content).toEqual({ image: { url: '/tmp/elena/x.jpg' }, caption: 'look' });
  });

  it('shapes a document send with fileName and mimetype', async () => {
    await connectAndOpen();

    await adapter.sendMedia('dev_1', '15550001111@s.whatsapp.net', {
      ref: { bucket: 'b', key: 'k', mime: 'application/pdf', bytes: 10, sha256: 'x' },
      path: '/tmp/elena/x.pdf',
      fileName: 'invoice.pdf',
    });

    expect(driver.lastSocket.sends[0]!.content).toEqual({
      document: { url: '/tmp/elena/x.pdf' },
      fileName: 'invoice.pdf',
      mimetype: 'application/pdf',
    });
  });

  it('refuses a media send when no image library is installed', async () => {
    const noMedia = await makeAdapter({ driver: new FakeDriver({ media: false }) });
    await noMedia.adapter.connect('dev_1');
    await noMedia.driver.lastSocket.emit(OPEN_UPDATE);
    await settle();

    await expect(
      noMedia.adapter.sendMedia('dev_1', '15550001111@s.whatsapp.net', {
        ref: { bucket: 'b', key: 'k', mime: 'image/jpeg', bytes: 1, sha256: 'x' },
        path: '/tmp/x.jpg',
      }),
    ).rejects.toMatchObject({ limitationRef: expect.stringContaining('L6.1') });
  });

  it('maps a location send to the documented degreesLatitude/degreesLongitude shape', async () => {
    await connectAndOpen();

    await adapter.sendLocation('dev_1', '15550001111@s.whatsapp.net', {
      latitude: -6.2,
      longitude: 106.8,
      name: 'Jakarta',
    });

    expect(driver.lastSocket.sends[0]!.content).toEqual({
      location: { degreesLatitude: -6.2, degreesLongitude: 106.8, name: 'Jakarta' },
    });
  });

  it('records FAILED with the documented reason when the send is rejected', async () => {
    const failing = await makeAdapter({
      driver: new FakeDriver({
        failSend: Object.assign(new Error('not allowed'), {
          output: { statusCode: 403 },
        }),
      }),
    });
    await failing.adapter.connect('dev_1');
    await failing.driver.lastSocket.emit(OPEN_UPDATE);
    await settle();

    const caught = await failing.adapter
      .sendText('dev_1', '15550001111@s.whatsapp.net', 'hi')
      .catch((error: unknown) => error);

    expect(caught).toBeInstanceOf(SendRejectedError);
    expect((caught as SendRejectedError).rejectionCode).toBe('403');
  });

  it('marks an in-flight send UNKNOWN when the socket closes, never retrying it', async () => {
    await connectAndOpen();

    // A send that never resolves: the socket goes away mid-call.
    driver.lastSocket.sendMessage = () => new Promise(() => undefined);
    const pending = adapter.sendText('dev_1', '15550001111@s.whatsapp.net', 'hi');

    await adapter.disconnect('dev_1');
    await settle();

    const unknown = events.find(
      (event) => event.type === 'message.status' && (event as { status: string }).status === 'UNKNOWN',
    );
    expect(unknown).toBeDefined();
    expect((unknown as { failureClass: string }).failureClass).toBe('AMBIGUOUS');

    // The promise is abandoned, not retried: no second send was recorded.
    void pending.catch(() => undefined);
    expect(driver.lastSocket.sends).toHaveLength(0);
  });

  it('keeps sent messages available for documented resend requests', async () => {
    await connectAndOpen();

    await adapter.sendText('dev_1', '15550001111@s.whatsapp.net', 'hello');

    // The documented getMessage hook is wired to the bounded journal.
    const getMessage = driver.lastSocket.passedOptions.getMessage;
    const found = await getMessage({
      remoteJid: '15550001111@s.whatsapp.net',
      fromMe: true,
      id: 'MSG_1',
    });

    expect(found).toEqual({ text: 'hello' });
  });
});

/* -------------------------------------------------------------------------- */
/* Pairing                                                                    */
/* -------------------------------------------------------------------------- */

describe('pairing', () => {
  it('requests a code only after the socket exists', async () => {
    await expect(adapter.requestPairingCode('dev_1', '6281234567890')).rejects.toBeInstanceOf(
      DeviceNotPairedError,
    );
  });

  it('returns the code and enters WAITING_FOR_PAIRING only after it resolved', async () => {
    await adapter.connect('dev_1');

    const result = await adapter.requestPairingCode('dev_1', '6281234567890');

    expect(result.code).toBe('ABCD1234');
    expect(result.expiresInSeconds).toBe(180);
    expect(await statusOf()).toBe('WAITING_FOR_PAIRING');
    expect(driver.lastSocket.pairingRequests).toEqual(['6281234567890']);
  });

  it('emits a pairing.code event so the UI can render it', async () => {
    await adapter.connect('dev_1');
    await adapter.requestPairingCode('dev_1', '6281234567890');

    const pairingEvent = events.find((event) => event.type === 'pairing.code');
    expect(pairingEvent).toBeDefined();
    expect((pairingEvent as { code: string }).code).toBe('ABCD1234');
  });

  it('maps the documented 409 to a pending-conflict error with the remaining seconds', async () => {
    const conflicting = await makeAdapter({
      driver: new FakeDriver({
        failPairing: Object.assign(new Error('pending'), {
          output: { statusCode: 409 },
          data: { secondsLeft: 120 },
        }),
      }),
    });
    await conflicting.adapter.connect('dev_1');

    const caught = await conflicting.adapter
      .requestPairingCode('dev_1', '6281234567890')
      .catch((error: unknown) => error);

    expect(caught).toBeInstanceOf(PairingConflictError);
    expect((caught as PairingConflictError).secondsLeft).toBe(120);
  });

  it('maps rate-overlimit to a rate-limited error rather than retrying', async () => {
    const limited = await makeAdapter({
      driver: new FakeDriver({
        failPairing: Object.assign(new Error('rate-overlimit'), { data: 429 }),
      }),
    });
    await limited.adapter.connect('dev_1');

    await expect(
      limited.adapter.requestPairingCode('dev_1', '6281234567890'),
    ).rejects.toBeInstanceOf(PairingRateLimitedError);
  });

  it('refuses a second code when the stored credentials are already registered', async () => {
    const registered = await makeAdapter({ driver: new FakeDriver({ registered: true }) });
    await registered.adapter.connect('dev_1');

    await expect(
      registered.adapter.requestPairingCode('dev_1', '6281234567890'),
    ).rejects.toBeInstanceOf(PairingConflictError);
  });
});

/* -------------------------------------------------------------------------- */
/* Inbound messages                                                           */
/* -------------------------------------------------------------------------- */

describe('inbound messages', () => {
  it('normalizes before reading, so a wrapped message still yields its text', async () => {
    await connectAndOpen();

    // Wrapped exactly as the documentation describes: `conversation` is one
    // level down and undefined at the top.
    await driver.lastSocket.emit(
      upsertBatch([
        {
          key: { remoteJid: '15550001111@s.whatsapp.net', fromMe: false, id: 'IN_1' },
          message: {
            ephemeralMessage: {
              message: { extendedTextMessage: { text: 'inside a wrapper' } },
            },
          },
          messageTimestamp: 1_800_000_000,
        },
      ]),
    );
    await settle();

    const received = events.find((event) => event.type === 'message.received');
    expect(received).toBeDefined();

    const payload = received as {
      text: string | null;
      wrapperType: string | null;
      contentType: string;
      engineMessageId: string;
    };
    expect(payload.text).toBe('inside a wrapper');
    // The outer wrapper is preserved for diagnostics.
    expect(payload.wrapperType).toBe('ephemeralMessage');
    expect(payload.engineMessageId).toBe('IN_1');
  });

  it('reads a plain conversation message', async () => {
    await connectAndOpen();

    await driver.lastSocket.emit(
      upsertBatch([
        {
          key: { remoteJid: '15550001111@s.whatsapp.net', fromMe: false, id: 'IN_2' },
          message: { conversation: 'plain text' },
          messageTimestamp: 1_800_000_001,
        },
      ]),
    );
    await settle();

    const received = events.find((event) => event.type === 'message.received') as {
      text: string | null;
    };
    expect(received.text).toBe('plain text');
  });

  it('ignores history-sync appends, which are not live messages', async () => {
    await connectAndOpen();

    await driver.lastSocket.emit(
      upsertBatch(
        [
          {
            key: { remoteJid: '15550001111@s.whatsapp.net', fromMe: false, id: 'OLD_1' },
            message: { conversation: 'old' },
          },
        ],
        'append',
      ),
    );
    await settle();

    expect(events.filter((event) => event.type === 'message.received')).toHaveLength(0);
  });

  it('counts receipt events instead of inventing a delivery status', async () => {
    await connectAndOpen();

    await driver.lastSocket.emit({
      'message-receipt.update': [{ key: { id: 'MSG_1' }, receipt: { readTimestamp: 1 } }],
    });
    await settle();

    // No status event is produced: the shape is undocumented (O3).
    expect(events.filter((event) => event.type === 'message.status')).toHaveLength(0);

    const diagnostics = await adapter.diagnostics('dev_1');
    expect(diagnostics.observationCounts['message-receipt.update']).toBe(1);
  });

  it('counts messages.update without interpreting its status field', async () => {
    await connectAndOpen();

    await driver.lastSocket.emit({
      'messages.update': [{ key: { id: 'MSG_1' }, update: { status: 3 } }],
    });
    await settle();

    expect(events.filter((event) => event.type === 'message.status')).toHaveLength(0);
    const diagnostics = await adapter.diagnostics('dev_1');
    expect(diagnostics.observationCounts['messages.update']).toBe(1);
  });
});

/* -------------------------------------------------------------------------- */
/* Verification and health                                                    */
/* -------------------------------------------------------------------------- */

describe('number verification', () => {
  it('reports registered and not-registered from the documented call', async () => {
    const checking = await makeAdapter({
      driver: new FakeDriver({
        whatsAppResults: {
          '628111': { jid: '628111@s.whatsapp.net', exists: true },
          '628222': { jid: '628222@s.whatsapp.net', exists: false },
        },
      }),
    });
    await checking.adapter.connect('dev_1');
    await checking.driver.lastSocket.emit(OPEN_UPDATE);
    await settle();

    const results = await checking.adapter.checkNumbers('dev_1', ['628111', '628222']);

    expect(results[0]?.state).toBe('registered');
    expect(results[1]?.state).toBe('not_registered');
  });

  it('reports unverified when the number is absent from the response', async () => {
    const checking = await makeAdapter({ driver: new FakeDriver({ whatsAppResults: {} }) });
    await checking.adapter.connect('dev_1');
    await checking.driver.lastSocket.emit(OPEN_UPDATE);
    await settle();

    const [result] = await checking.adapter.checkNumbers('dev_1', ['628999']);
    // Absence is not evidence of absence: never `not_registered`.
    expect(result?.state).toBe('unverified');
    expect(result?.exists).toBeNull();
  });

  it('reports unverified, not not_registered, when the call fails', async () => {
    const checking = await makeAdapter({
      driver: new FakeDriver({ failCheck: new Error('network') }),
    });
    await checking.adapter.connect('dev_1');
    await checking.driver.lastSocket.emit(OPEN_UPDATE);
    await settle();

    const [result] = await checking.adapter.checkNumbers('dev_1', ['628111']);
    expect(result?.state).toBe('unverified');
  });

  it('refuses a batch over the platform cap instead of hammering the API', async () => {
    await connectAndOpen();
    const tooMany = Array.from({ length: 51 }, (_, index) => `628${index}`);

    await expect(adapter.checkNumbers('dev_1', tooMany)).rejects.toMatchObject({
      limitationRef: expect.stringContaining('L5.3'),
    });
  });
});

describe('account health', () => {
  it('maps both documented health calls, including unix-second cycles', async () => {
    await connectAndOpen();

    const health = await adapter.getAccountHealth('dev_1');

    expect(health.capStatus).toBe('NONE');
    expect(health.capped).toBe(false);
    expect(health.totalQuota).toBe(1000);
    expect(health.usedQuota).toBe(25);
    expect(health.remaining).toBe(975);
    // 1_800_000_000 unix seconds is 2027-01-15T08:00:00Z.
    expect(health.cycleStartsAt).toBe(new Date(1_800_000_000 * 1000).toISOString());
    expect(health.reachoutLocked).toBe(false);
  });

  it('refuses to guess a healthy state when both calls fail', async () => {
    await connectAndOpen();

    const socket = driver.lastSocket;
    socket.fetchNewChatMessageCap = async () => {
      throw new Error('mex failed');
    };
    socket.fetchAccountReachoutTimelock = async () => {
      throw new Error('mex failed');
    };

    await expect(adapter.getAccountHealth('dev_1')).rejects.toBeInstanceOf(UnsupportedCapabilityError);
  });
});

/* -------------------------------------------------------------------------- */
/* Destroy                                                                    */
/* -------------------------------------------------------------------------- */

describe('destroy', () => {
  it('logs out, then removes the engine-owned session directory', async () => {
    await connectAndOpen();

    const paths = sessionPaths(dataDir, 'dev_1');
    await writeFile(paths.plaintext, 'fake session bytes');
    expect((await readdir(dataDir)).includes('devices')).toBe(true);

    await adapter.destroy('dev_1');

    expect(driver.lastSocket.logoutCalls).toBe(1);
    // The directory is gone: the credential no longer exists on disk.
    await expect(readdir(paths.directory)).rejects.toThrow();
  });

  it('reports LOGGED_OUT and makes the device unknown again', async () => {
    await connectAndOpen();
    await adapter.destroy('dev_1');

    const status = await adapter.getConnectionStatus('dev_1');
    expect(status.status).toBe('CREATED');
    expect(status.authState).toBe('NONE');
  });
});

/* -------------------------------------------------------------------------- */
/* Session vault                                                              */
/* -------------------------------------------------------------------------- */

describe('session vault', () => {
  it('seals the session so no plaintext credential is left behind', async () => {
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'sensitive auth state');

    const sealed = await sealSession(paths, SESSION_KEY, 'dev_1');
    expect(sealed).toBe(true);

    const files = await readdir(paths.directory);
    expect(files).toContain('session.db.enc');
    expect(files).not.toContain('session.db');

    // The sealed file must not contain the plaintext bytes.
    const blob = await readFile(paths.sealed);
    expect(blob.includes(Buffer.from('sensitive auth state'))).toBe(false);
  });

  it('restores a sealed session byte-for-byte', async () => {
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'credential payload');

    await sealSession(paths, SESSION_KEY, 'dev_1');
    const { restored } = await unsealSession(paths, SESSION_KEY, 'dev_1');

    expect(restored).toBe(true);
    expect(await readFile(paths.plaintext, 'utf8')).toBe('credential payload');
  });

  it('refuses to open a sealed session under the wrong key instead of starting fresh', async () => {
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'credential payload');
    await sealSession(paths, SESSION_KEY, 'dev_1');

    await expect(unsealSession(paths, 'b'.repeat(64), 'dev_1')).rejects.toThrow(/authentication/i);
  });

  it('derives an independent key per device', () => {
    const a = deriveDeviceKey(SESSION_KEY, 'dev_1');
    const b = deriveDeviceKey(SESSION_KEY, 'dev_2');
    expect(a.equals(b)).toBe(false);
    expect(a).toHaveLength(32);
  });

  it('rejects a device id that could escape the data directory', () => {
    expect(() => sessionPaths(dataDir, '../../etc/passwd')).toThrow(/unsafe device id/i);
    expect(() => sessionPaths(dataDir, 'dev/1')).toThrow(/unsafe device id/i);
  });

  it('refuses to seal without a key rather than leaving plaintext behind', async () => {
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'credential payload');

    await expect(sealSession(paths, '', 'dev_1')).rejects.toThrow(/plaintext/i);
  });

  it('seals the SQLite WAL and SHM sidecars too, not just the database', async () => {
    // Observed directly: the documented store leaves session.db, session.db-wal
    // and session.db-shm on disk. The WAL holds the most recent credential
    // writes, so sealing only the database would leave them in plaintext.
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'database bytes');
    await writeFile(`${paths.plaintext}-wal`, 'uncommitted credential bytes');
    await writeFile(`${paths.plaintext}-shm`, 'shared memory header');

    expect(await sealSession(paths, SESSION_KEY, 'dev_1')).toBe(true);

    const files = await readdir(paths.directory);
    for (const name of ['session.db', 'session.db-wal', 'session.db-shm']) {
      expect(files).not.toContain(name);
    }

    // No plaintext survives anywhere in the archive.
    const blob = await readFile(paths.sealed);
    expect(blob.includes(Buffer.from('uncommitted credential bytes'))).toBe(false);
  });

  it('restores every artefact, including the WAL, byte-for-byte', async () => {
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'database bytes');
    await writeFile(`${paths.plaintext}-wal`, 'wal bytes');

    await sealSession(paths, SESSION_KEY, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');

    expect(await readFile(paths.plaintext, 'utf8')).toBe('database bytes');
    expect(await readFile(`${paths.plaintext}-wal`, 'utf8')).toBe('wal bytes');
  });

  it('rejects a tampered archive instead of restoring part of it', async () => {
    const paths = sessionPaths(dataDir, 'dev_1');
    await unsealSession(paths, SESSION_KEY, 'dev_1');
    await writeFile(paths.plaintext, 'database bytes');
    await sealSession(paths, SESSION_KEY, 'dev_1');

    // Flip one byte of the ciphertext: GCM must reject the whole archive.
    const blob = await readFile(paths.sealed);
    blob[blob.length - 1] = (blob[blob.length - 1]! ^ 0xff) & 0xff;
    await writeFile(paths.sealed, blob);

    await expect(unsealSession(paths, SESSION_KEY, 'dev_1')).rejects.toThrow(/authentication/i);
    // Nothing was partially written.
    const files = await readdir(paths.directory);
    expect(files).toContain('session.db.enc');
  });
});

/* -------------------------------------------------------------------------- */
/* Shutdown                                                                   */
/* -------------------------------------------------------------------------- */

describe('shutdown', () => {
  it('stops supervisors, drains sockets, and seals every device', async () => {
    await connectAndOpen('dev_1');
    await connectAndOpen('dev_2');

    // The real documented store writes its database on open; the fake creates
    // no files, so the artifact that gets sealed is created here.
    for (const deviceId of ['dev_1', 'dev_2']) {
      await writeFile(sessionPaths(dataDir, deviceId).plaintext, `session for ${deviceId}`);
    }

    await adapter.shutdown();

    for (const session of driver.sessions) {
      expect(session.socket.endedWith).toBeInstanceOf(Error);
      expect(session.closeCalls).toBe(1);
    }

    // Both sessions were sealed on the way out.
    for (const deviceId of ['dev_1', 'dev_2']) {
      const paths = sessionPaths(dataDir, deviceId);
      const files = await readdir(paths.directory).catch(() => [] as string[]);
      expect(files).toContain('session.db.enc');
    }
  });

  it('refuses new work after shutdown began', async () => {
    await adapter.shutdown();

    await expect(
      adapter.sendText('dev_1', '15550001111@s.whatsapp.net', 'hi'),
    ).rejects.toThrow();
  });
});

/* -------------------------------------------------------------------------- */
/* Restart survival                                                           */
/* -------------------------------------------------------------------------- */

describe('restart survival', () => {
  it('restores a sealed session in a fresh adapter instance', async () => {
    // A real engine restart is a new process: the in-memory device map is gone
    // and the only thing that carries over is what `shutdown()` sealed to disk.
    // A test that reused the same adapter would prove nothing, because the
    // record was still in memory the whole time.
    await connectAndOpen('dev_restart');

    // The documented store writes its database on open; the fake creates no
    // files, so stand in for it. This is the plaintext the real package would
    // have written and that shutdown must seal.
    await writeFile(sessionPaths(dataDir, 'dev_restart').plaintext, 'credential payload');

    await adapter.shutdown();

    // Nothing in plaintext survives the shutdown.
    const afterShutdown = await readdir(sessionPaths(dataDir, 'dev_restart').directory);
    expect(afterShutdown).toContain('session.db.enc');
    expect(afterShutdown).not.toContain('session.db');

    // A new instance, as a rebooted process would build.
    const restarted = await makeAdapter();

    const status = await restarted.adapter.getConnectionStatus('dev_restart');

    // Credentials were restored from the sealed archive, so the device knows it
    // is accounts-authenticated — but it is **not** CONNECTED. A restored session
    // on a fresh process has an unopened socket; reporting CONNECTED here would
    // be claiming a network state nobody has established yet.
    expect(status.authState).toBe('AUTHENTICATED');
    expect(status.status).toBe('CREATED');

    // And the adapter itself agrees it holds a stored session.
    expect(await restarted.adapter.hasStoredSession('dev_restart')).toBe(true);

    await restarted.adapter.shutdown();
  });

  it('reports no stored session for a device that never had one', async () => {
    const restarted = await makeAdapter();

    expect(await restarted.adapter.hasStoredSession('dev_never')).toBe(false);
    const status = await restarted.adapter.getConnectionStatus('dev_never');
    expect(status.authState).toBe('NONE');
    expect(status.status).toBe('CREATED');

    await restarted.adapter.shutdown();
  });

  it('cannot restore a session sealed under a different key', async () => {
    await connectAndOpen('dev_key');
    await writeFile(sessionPaths(dataDir, 'dev_key').plaintext, 'credential payload');
    await adapter.shutdown();

    // A process configured with another SESSION_KEY must fail loudly rather than
    // silently start a blank session — the latter would look like a working
    // device that has mysteriously lost its login.
    const wrongKey = new ElainaBaileysAdapter({
      driver: new FakeDriver(),
      leaseStore: new MemoryLeaseStore(),
    });

    await wrongKey.initialize(
      config({
        liveConnections: true,
        maxDevices: 5,
        sessionKey: 'f'.repeat(64),
      }),
    );

    await expect(
      wrongKey.connect('dev_key', { method: 'pairing_code' }),
    ).rejects.toThrow(/authentication/i);

    await wrongKey.shutdown().catch(() => undefined);
  });
});
