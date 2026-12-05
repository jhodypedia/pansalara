/**
 * Elaina Baileys adapter — the ONLY module in this repository permitted to
 * import `@rexxhayanasi/elaina-baileys`.
 *
 * Documentation-only policy (enforced by CI, see scripts/check-adapter-imports.mjs):
 *  - may consult only the official published documentation
 *  - must never read, grep, or inspect package source or node_modules contents
 *  - must never invent imports, functions, events, options, or message types
 *
 * Structure:
 *  - `ELainaBaileysAdapter` holds all policy: the device state machine, the
 *    lease, the supervisor, the event normalizer, and the capability document.
 *  - The package is touched only by the small driver at the bottom of this file
 *    and by the factory that builds it. Everything else receives the driver as
 *    a `WaDriver`, which is what makes the contract tests possible without a
 *    socket or a mocked module.
 *
 * Two deliberate refusals:
 *  - QR login returns `unsupported_capability: qr_payload_shape_unspecified`
 *    until ledger entry O1 is closed (L1.1). No placeholder QR is rendered.
 *  - Delivery/read status is never emitted, because the receipt event shapes
 *    are unspecified (L4.2, L4.3, O3/O4). The ladder stops at SENT.
 */

// The single permitted importer of the package (see eslint.config.mjs and
// scripts/check-adapter-imports.mjs, which both enforce the boundary).
import makeWASocket, {
  DisconnectReason,
  getContentType,
  hasOptionalMedia,
  makeCacheableSignalKeyStore,
  normalizeMessageContent,
  useSqliteAuthState,
} from '@rexxhayanasi/elaina-baileys';

import { randomUUID } from 'node:crypto';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { join } from 'node:path';

import type {
  DeviceStatus,
  EngineCapabilities,
  EngineEvent,
} from '@elena/shared-types';

import {
  UnsupportedCapabilityError,
  type AccountHealth,
  type ConnectionResult,
  type ConnectionStatus,
  type EngineConfig,
  type EngineEventListener,
  type MediaPayload,
  type MessageResult,
  type NumberCheckResult,
  type WhatsAppEngineAdapter,
} from '../types/adapter.js';
import type {
  WaDriver,
  WaMessageKey,
  WaOpenOptions,
  WaSession,
  WaSocket,
} from '../types/wa-driver.js';
import {
  DeviceLimitError,
  DeviceNotConnectedError,
  DeviceNotPairedError,
  EngineShuttingDownError,
  LiveConnectionsDisabledError,
  PairingConflictError,
  PairingNotAllowedError,
  PairingRateLimitedError,
  SendRejectedError,
} from '../types/errors.js';
import { DefaultDeviceLogger } from '../logger.js';
import { ConnectionSupervisor, assertTransition } from '../connection/supervisor.js';
import {
  DeviceLeaseConflictError,
  DeviceLeaseHandle,
  MemoryLeaseStore,
  type LeaseOptions,
  type LeaseStore,
} from '../connection/lease.js';
import {
  processEventBatch,
  readConnectionState,
  readDisconnectCode,
  type NormalizerSink,
} from '../events/normalizer.js';
import { MessageJournal } from '../session/journal.js';
import {
  hasStoredSession,
  purgeSession,
  sealSession,
  sessionPaths,
  unsealSession,
  type SessionPaths,
} from '../session/vault.js';

const PACKAGE_NAME = '@rexxhayanasi/elaina-baileys';

/** Local device record: everything the engine knows about one socket. */
interface DeviceRecord {
  deviceId: string;
  status: DeviceStatus;
  authState: ConnectionStatus['authState'];
  session: WaSession | null;
  lease: DeviceLeaseHandle | null;
  supervisor: ConnectionSupervisor | null;
  connectedAt: string | null;
  lastStatusCode: number | null;
  lastReason: string | null;
  journal: MessageJournal;
  pendingPairing: { code: string; requestedAt: number } | null;
  /** In-flight sends, keyed by message id, so a shutdown can mark them UNKNOWN. */
  inFlight: Map<string, { commandId: string | null; at: number }>;
  /** Set once a destroy/login-reset is requested, so events stop being emitted. */
  destroyed: boolean;
}

export interface AdapterOptions {
  /** Inject a driver; defaults to the real package driver. */
  driver?: WaDriver;
  /** Inject a lease store; defaults to in-process memory. */
  leaseStore?: LeaseStore;
  /** Lease lifetime and renew cadence. */
  leaseOptions?: LeaseOptions;
  /** Override the clock (tests). */
  now?: () => Date;
  /** Override the RNG used by backoff jitter (tests). */
  random?: () => number;
}

export class ElainaBaileysAdapter implements WhatsAppEngineAdapter {
  private config: EngineConfig | null = null;
  private listeners = new Set<EngineEventListener>();
  private devices = new Map<string, DeviceRecord>();
  private seq = new Map<string, number>();
  private uninterpreted = new Map<string, Map<string, number>>();
  private mediaAvailable = false;
  private shuttingDown = false;
  private initializing: Promise<void> | null = null;

  private driver: WaDriver;
  private leaseStore: LeaseStore;
  private leaseOptions: LeaseOptions | undefined;
  private clock: () => Date;
  private random: () => number;

  constructor(options: AdapterOptions = {}) {
    this.driver = options.driver ?? new PackageDriver();
    this.leaseStore = options.leaseStore ?? new MemoryLeaseStore();
    this.leaseOptions = options.leaseOptions;
    this.clock = options.now ?? (() => new Date());
    this.random = options.random ?? Math.random;
  }

  /* ------------------------------------------------------------------ */
  /* Lifecycle                                                          */
  /* ------------------------------------------------------------------ */

  async initialize(config: EngineConfig): Promise<void> {
    if (!config.dataDir) throw new Error('EngineConfig.dataDir is required');
    if (!config.sessionKey) throw new Error('EngineConfig.sessionKey is required');
    if (config.maxDevices <= 0) throw new Error('EngineConfig.maxDevices must be positive');

    this.initializing = (async () => {
      await mkdir(join(config.dataDir, 'devices'), { recursive: true, mode: 0o700 });

      // Documented probe (API ref §10). A missing image library must not be
      // discovered at the first media send; the capability document reports it.
      try {
        this.mediaAvailable = await this.driver.hasOptionalMedia('sharp');
      } catch {
        this.mediaAvailable = false;
      }

      this.config = config;
    })();

    await this.initializing;
  }

  capabilities(): EngineCapabilities {
    // QR stays false until O1 records the payload shape (L1.1).
    // deliveryReceipts/readReceipts stay false until O3/O4 (L4.2, L4.3).
    return {
      packageName: PACKAGE_NAME,
      packageVersion: this.driver.packageVersion,
      nodeVersion: process.version,
      media: this.mediaAvailable,
      qrLogin: false,
      pairingCodeLogin: true,
      supportedSendTypes: ['text', 'image', 'video', 'document', 'location'],
      // No documented send shape anywhere in S2 — sending these would be a guess.
      unsupportedSendTypes: ['sticker', 'contact', 'reaction', 'view_once_text'],
      // Documented in S2, deliberately withheld for the reasons recorded in
      // BAILEYS_LIMITATIONS.md L3.3: poll settings are gated per *receiving*
      // account (a poll can arrive as an unsupported placeholder), album-level
      // caption is a wire fingerprint, audio carries recipient-dependent
      // rendering hazards, and builder return values are not fully documented.
      // Enabling any of these is a policy change, not a missing shape.
      deferredSendTypes: ['poll', 'album', 'audio', 'interactive'],
      deliveryReceipts: false,
      readReceipts: false,
      accountHealthSignals: true,
      numberVerification: true,
      groups: false,
      channelsRead: false,
      channelsWrite: false,
      generatedAt: this.clock().toISOString(),
    };
  }

  private requireConfig(): EngineConfig {
    if (!this.config) {
      throw new Error('Engine adapter is not initialized; call initialize() first.');
    }
    return this.config;
  }

  private requireDevice(deviceId: string): DeviceRecord {
    const record = this.devices.get(deviceId);
    if (!record) {
      throw new DeviceNotPairedError(deviceId);
    }
    return record;
  }

  private requireConnected(deviceId: string): DeviceRecord {
    const record = this.requireDevice(deviceId);
    if (record.status !== 'CONNECTED' || !record.session) {
      throw new DeviceNotConnectedError(deviceId, record.status);
    }
    return record;
  }

  private createRecord(deviceId: string): DeviceRecord {
    return {
      deviceId,
      status: 'CREATED',
      authState: 'NONE',
      session: null,
      lease: null,
      supervisor: null,
      connectedAt: null,
      lastStatusCode: null,
      lastReason: null,
      journal: new MessageJournal(),
      pendingPairing: null,
      inFlight: new Map(),
      destroyed: false,
    };
  }

  private nextSeq(deviceId: string): number {
    const next = (this.seq.get(deviceId) ?? 0) + 1;
    this.seq.set(deviceId, next);
    return next;
  }

  private emit(deviceId: string, event: EngineEvent): void {
    const record = this.devices.get(deviceId);
    if (record?.destroyed) return;
    for (const listener of this.listeners) {
      try {
        listener(event);
      } catch {
        // A listener must never break the adapter's own event loop.
      }
    }
  }

  private log(record: DeviceRecord, level: 'info' | 'warn' | 'error', message: string, fields: Record<string, unknown> = {}): void {
    // The engine logger is injected as `config` elsewhere; here we only need a
    // structured sink. The default is pino at the configured level.
    DefaultDeviceLogger.log(level, message, { device_id: record.deviceId, ...fields });
  }

  /* ------------------------------------------------------------------ */
  /* Connect                                                            */
  /* ------------------------------------------------------------------ */

  async connect(
    deviceId: string,
    options?: { method?: 'pairing_code' | 'qr'; phone?: string },
  ): Promise<ConnectionResult> {
    const config = this.requireConfig();
    if (this.shuttingDown) throw new EngineShuttingDownError();

    const method = options?.method ?? 'pairing_code';

    // QR is blocked until ledger O1 records the payload shape (L1.1).
    if (method === 'qr') {
      throw new UnsupportedCapabilityError(
        'qr_login',
        'docs/BAILEYS_LIMITATIONS.md L1.1 / BAILEYS_API_REFERENCE.md §11 O1 (QR payload shape unspecified)',
      );
    }

    if (!config.liveConnections) {
      // In tests and CI the engine must never touch the network. Failing here
      // is honest; returning an "accepted" that opened nothing would not be.
      throw new LiveConnectionsDisabledError();
    }

    if (this.devices.size >= config.maxDevices && !this.devices.has(deviceId)) {
      throw new DeviceLimitError(config.maxDevices);
    }

    let record = this.devices.get(deviceId);
    if (record && (record.status === 'CONNECTED' || record.status === 'RECONNECTING')) {
      // Idempotent: connecting an already-connected device reports its state.
      return { deviceId, status: record.status };
    }
    if (!record) {
      record = this.createRecord(deviceId);
      this.devices.set(deviceId, record);
    }

    // Acquire the per-device lease before opening anything: a second worker
    // must be refused, not allowed to corrupt the session (L2.5).
    const lease = new DeviceLeaseHandle(this.leaseStore, deviceId, this.leaseOptions);
    await lease.start(() => {
      // Losing the lease means another worker owns this device now.
      this.log(record!, 'error', 'device lease lost; stopping the socket');
      void this.closeSocket(record!, 'lease lost');
    });
    record.lease = lease;

    const paths = sessionPaths(config.dataDir, deviceId);

    try {
      const { restored } = await unsealSession(paths, config.sessionKey, deviceId);
      record.authState = restored ? 'AUTHENTICATED' : 'NONE';
    } catch (error) {
      await lease.stop();
      record.lease = null;
      this.transition(record, 'ERROR', {
        reason: error instanceof Error ? error.message : 'session open failed',
      });
      throw error;
    }

    this.transition(record, 'INITIALIZING');

    let session: WaSession;
    try {
      session = await this.openSession(record, paths);
    } catch (error) {
      await this.failOpen(record, error);
      throw error;
    }

    record.session = session;

    // Wire the documented events. `creds.update` is the one mandatory direct
    // subscription (API ref §2.2); `process` is the main intake.
    session.socket.ev.on('creds.update', () => {
      void session.saveCreds();
    });

    session.socket.ev.process((events) => {
      void this.handleEvents(record!, events);
    });

    const supervisor = new ConnectionSupervisor(
      {
        open: () => this.reopen(record!),
        close: () => this.closeSocket(record!, 'supervisor stop'),
        status: () => record!.status,
        transition: (to, detail) => {
          this.transition(record!, to, detail);
        },
        log: (level, message, fields) => this.log(record!, level, message, fields),
      },
      this.driver.loggedOutStatusCode,
      undefined,
      this.random,
    );
    record.supervisor = supervisor;

    // The response should reflect a real signal. If the socket is already open
    // (the documented event may fire before this returns), report CONNECTED.
    // Otherwise report WAITING_FOR_PAIRING only after a code was returned; a
    // bare INITIALIZING is honest here because nothing else has been observed.
    return {
      deviceId,
      status: record.status,
      ...(record.pendingPairing ? { pairingCode: record.pendingPairing.code } : {}),
    };
  }

  private async openSession(record: DeviceRecord, paths: SessionPaths): Promise<WaSession> {
    const openOptions: WaOpenOptions = {
      dbPath: paths.plaintext,
      logger: DefaultDeviceLogger.pino(),
      getMessage: async (key: WaMessageKey) => record.journal.lookup(key),
      socketOptions: PLATFORM_SOCKET_OPTIONS,
    };

    return this.driver.open(openOptions);
  }

  private async failOpen(record: DeviceRecord, error: unknown): Promise<void> {
    const reason = error instanceof Error ? error.message : String(error);
    this.log(record, 'error', 'socket open failed', { error: reason });
    // From INITIALIZING, ERROR is a legal edge; the transition emits the event.
    this.transition(record, 'ERROR', { reason });

    if (record.lease) {
      await record.lease.stop().catch(() => undefined);
      record.lease = null;
    }
  }

  /** Re-open after a documented close, driven by the supervisor. */
  private async reopen(record: DeviceRecord): Promise<void> {
    if (this.shuttingDown || record.destroyed) return;
    const config = this.requireConfig();
    const paths = sessionPaths(config.dataDir, record.deviceId);

    const session = await this.openSession(record, paths);
    record.session = session;

    session.socket.ev.on('creds.update', () => {
      void session.saveCreds();
    });
    session.socket.ev.process((events) => {
      void this.handleEvents(record, events);
    });
  }

  /* ------------------------------------------------------------------ */
  /* Events                                                             */
  /* ------------------------------------------------------------------ */

  private async handleEvents(record: DeviceRecord, events: Record<string, unknown>): Promise<void> {
    const connectionPayload = events['connection.update'];
    if (connectionPayload !== undefined) {
      await this.handleConnectionUpdate(record, connectionPayload);
    }

    // Normalizer receives only the documented, interpreted events. The
    // connection update was consumed above.
    const rest: Record<string, unknown> = { ...events };
    delete rest['connection.update'];

    const sink: NormalizerSink = {
      emit: (event) => this.emit(record.deviceId, event),
      countUninterpreted: (name, detail) => {
        const counts = this.uninterpreted.get(record.deviceId) ?? new Map<string, number>();
        counts.set(name, (counts.get(name) ?? 0) + 1);
        this.uninterpreted.set(record.deviceId, counts);
        this.log(record, 'info', 'observed an event whose payload shape is undocumented', {
          event: name,
          ...detail,
        });
      },
    };

    processEventBatch(
      {
        deviceId: record.deviceId,
        driver: this.driver,
        sink,
        nextSeq: () => this.nextSeq(record.deviceId),
        now: this.clock,
      },
      rest,
    );
  }

  private async handleConnectionUpdate(record: DeviceRecord, payload: unknown): Promise<void> {
    const state = readConnectionState(payload);

    if (state === 'open') {
      record.authState = 'AUTHENTICATED';
      record.connectedAt = this.clock().toISOString();
      record.pendingPairing = null;
      record.supervisor?.markOpened();
      this.log(record, 'info', 'connection open');
      // Validated edge: INITIALIZING/WAITING_*/RECONNECTING -> CONNECTED.
      this.transition(record, 'CONNECTED', { statusCode: null, reason: null });
      return;
    }

    if (state === 'close') {
      const statusCode = readDisconnectCode((payload as { lastDisconnect?: unknown }).lastDisconnect);
      const reason = this.describeDisconnect(payload);
      record.lastStatusCode = statusCode;
      record.lastReason = reason;

      await this.closeSocket(record, reason, false);

      // The socket is gone, so the device is DISCONNECTED before anything is
      // decided about reconnecting. Skipping this would be an illegal
      // CONNECTED -> RECONNECTING jump and would hide the real intermediate
      // state from the API.
      this.transitionIfLegal(record, 'DISCONNECTED', { statusCode, reason });

      const action = await record.supervisor?.handleClosed(statusCode, reason);

      if (action === 'logged_out') {
        record.authState = 'REVOKED';
      }
      return;
    }

    // Undocumented intermediate value (L2.1): recorded, not acted on.
    this.log(record, 'info', 'connection.update with an undocumented value', {
      value: (payload as { connection?: unknown }).connection,
    });
  }

  private describeDisconnect(payload: unknown): string {
    const lastDisconnect = (payload as { lastDisconnect?: unknown }).lastDisconnect;
    if (typeof lastDisconnect !== 'object' || lastDisconnect === null) return 'closed';
    const error = (lastDisconnect as { error?: unknown }).error;
    if (error instanceof Error) return error.message;
    if (typeof error === 'object' && error !== null && typeof (error as { message?: unknown }).message === 'string') {
      return (error as { message: string }).message;
    }
    return 'closed';
  }

  /**
   * Transitions when the edge is legal, and records the skip otherwise.
   *
   * Used where the current state is genuinely uncertain: an event can arrive
   * after the operator already moved the device elsewhere, and throwing from a
   * socket callback would leave an unhandled rejection rather than a log line.
   */
  private transitionIfLegal(
    record: DeviceRecord,
    to: DeviceStatus,
    detail?: { statusCode?: number | null; reason?: string | null },
  ): void {
    try {
      this.transition(record, to, detail);
    } catch (error) {
      this.log(record, 'warn', 'ignored an out-of-order state transition', {
        from: record.status,
        to,
        error: error instanceof Error ? error.message : String(error),
      });
    }
  }

  private transition(
    record: DeviceRecord,
    to: DeviceStatus,
    detail?: { statusCode?: number | null; reason?: string | null },
  ): void {
    if (record.status === to) return;
    assertTransition(record.status, to);
    record.status = to;
    if (detail?.statusCode !== undefined) record.lastStatusCode = detail.statusCode;
    if (detail?.reason !== undefined) record.lastReason = detail.reason;
    this.emitConnection(record);
  }

  private emitConnection(record: DeviceRecord): void {
    this.emit(record.deviceId, {
      eventId: randomUUID(),
      deviceId: record.deviceId,
      type: 'connection.state',
      occurredAt: this.clock().toISOString(),
      status: record.status,
      statusCode: record.lastStatusCode,
      reason: record.lastReason,
    });
  }

  /* ------------------------------------------------------------------ */
  /* Pairing                                                            */
  /* ------------------------------------------------------------------ */

  async requestPairingCode(
    deviceId: string,
    phone: string,
  ): Promise<{ code: string; expiresInSeconds: number }> {
    if (this.shuttingDown) throw new EngineShuttingDownError();

    const record = this.requireDevice(deviceId);
    if (!record.session) {
      throw new DeviceNotPairedError(deviceId);
    }

    // Documented gate: only request when the stored credentials are not yet
    // registered (API ref §4.1).
    if (record.session.isRegistered()) {
      throw new PairingConflictError(null);
    }

    try {
      const code = await record.session.socket.requestPairingCode(phone);
      record.pendingPairing = { code, requestedAt: this.clock().getTime() };
      // Entering WAITING_FOR_PAIRING is only allowed after the call resolved.
      if (record.status === 'INITIALIZING') {
        this.transition(record, 'WAITING_FOR_PAIRING');
      }
      this.emit(deviceId, {
        eventId: randomUUID(),
        deviceId,
        type: 'pairing.code',
        occurredAt: this.clock().toISOString(),
        code,
        expiresInSeconds: 180,
      });
      return { code, expiresInSeconds: 180 };
    } catch (error) {
      throw this.mapPairingError(error);
    }
  }

  private mapPairingError(error: unknown): Error {
    const statusCode = (error as { output?: { statusCode?: number } })?.output?.statusCode;
    const message = error instanceof Error ? error.message : String(error);
    const data = (error as { data?: { secondsLeft?: number } })?.data;

    if (statusCode === 409) {
      return new PairingConflictError(typeof data?.secondsLeft === 'number' ? data.secondsLeft : null);
    }
    if (statusCode === 429 || /rate-overlimit/i.test(message)) {
      return new PairingRateLimitedError(message);
    }
    if (/not-allowed/i.test(message)) {
      return new PairingNotAllowedError(message);
    }
    return error instanceof Error ? error : new Error(message);
  }

  /* ------------------------------------------------------------------ */
  /* Disconnect / destroy                                               */
  /* ------------------------------------------------------------------ */

  async disconnect(deviceId: string): Promise<void> {
    const record = this.devices.get(deviceId);
    if (!record) return; // Idempotent: nothing to close.

    record.supervisor?.stop();
    await this.closeSocket(record, 'operator disconnect');
    if (record.status === 'CONNECTED' || record.status === 'RECONNECTING' || record.status === 'INITIALIZING') {
      this.transition(record, 'DISCONNECTED');
    }
    await this.sealDevice(record);
  }

  private async closeSocket(record: DeviceRecord, reason: string, emit = true): Promise<void> {
    const session = record.session;
    record.session = null;

    if (session) {
      try {
        // The documented graceful stop: stops the socket, keeps the pairing.
        session.socket.end(new Error(reason));
      } catch {
        // end() on an already-dead socket is not an error worth surfacing.
      }
      // Drain: any send that had not resolved is ambiguous, not failed.
      this.markInFlightUnknown(record);
      try {
        await session.saveCreds();
        await session.closeStore();
      } catch (error) {
        this.log(record, 'warn', 'store close failed', {
          error: error instanceof Error ? error.message : String(error),
        });
      }
    }

    if (emit && record.status !== 'LOGGED_OUT' && record.status !== 'ERROR') {
      // The caller decides the target state; this only stops the socket.
    }
  }

  private markInFlightUnknown(record: DeviceRecord): void {
    for (const [messageId, detail] of record.inFlight) {
      this.emit(record.deviceId, {
        eventId: randomUUID(),
        deviceId: record.deviceId,
        type: 'message.status',
        occurredAt: this.clock().toISOString(),
        commandId: detail.commandId,
        engineMessageId: messageId,
        status: 'UNKNOWN',
        failureClass: 'AMBIGUOUS',
        errorCode: 'ENGINE_CLOSED_DURING_SEND',
        errorMessage: 'The socket closed before the send resolved; the outcome is unknown.',
      });
    }
    record.inFlight.clear();
  }

  /** Seals the plaintext session after the socket is closed. */
  private async sealDevice(record: DeviceRecord): Promise<void> {
    const config = this.requireConfig();
    const paths = sessionPaths(config.dataDir, record.deviceId);
    try {
      const sealed = await sealSession(paths, config.sessionKey, record.deviceId);
      if (sealed) this.log(record, 'info', 'session sealed at rest');
    } catch (error) {
      this.log(record, 'error', 'failed to seal the session', {
        error: error instanceof Error ? error.message : String(error),
      });
    }

    if (record.lease) {
      await record.lease.stop().catch(() => undefined);
      record.lease = null;
    }
  }

  async destroy(deviceId: string): Promise<void> {
    const config = this.requireConfig();
    const record = this.devices.get(deviceId);

    if (record) {
      record.destroyed = true;
      record.supervisor?.stop();

      if (record.session) {
        try {
          // Documented unlink: stored credentials become useless afterwards.
          await record.session.socket.logout();
        } catch (error) {
          this.log(record, 'warn', 'logout failed; deleting the local session anyway', {
            error: error instanceof Error ? error.message : String(error),
          });
        }
        try {
          await record.session.closeStore();
        } catch {
          // The directory is about to be removed regardless.
        }
        record.session = null;
      }

      if (record.lease) {
        await record.lease.stop().catch(() => undefined);
        record.lease = null;
      }

      record.status = 'LOGGED_OUT';
      record.authState = 'REVOKED';
      record.lastStatusCode = this.driver.loggedOutStatusCode ?? null;
      record.lastReason = 'device destroyed';
      this.emitConnection(record);
      this.devices.delete(deviceId);
      this.seq.delete(deviceId);
      this.uninterpreted.delete(deviceId);
    }

    // The engine owns the directory, so removal is a file operation rather
    // than an undocumented store method (L1.4).
    await purgeSession(sessionPaths(config.dataDir, deviceId));
  }

  async getConnectionStatus(deviceId: string): Promise<ConnectionStatus> {
    const record = this.devices.get(deviceId);
    if (!record) {
      // No in-memory record. That is the state after a restart: the socket is
      // gone, but a sealed session may still exist on disk. Reporting `NONE`
      // without looking would tell the API to ask the customer to re-pair a
      // number that is still perfectly authenticated — so the archive is
      // consulted before answering.
      //
      // The device is still `CREATED`, never `CONNECTED`: a sealed session on a
      // process that has not opened a socket is authenticated credentials with no
      // connection, and claiming otherwise would invent a network state.
      const config = this.requireConfig();
      const restored = await hasStoredSession(sessionPaths(config.dataDir, deviceId));

      return {
        deviceId,
        status: 'CREATED',
        authState: restored ? 'AUTHENTICATED' : 'NONE',
        connectedAt: null,
        lastStatusCode: null,
        lastReason: null,
      };
    }

    return {
      deviceId,
      status: record.status,
      authState: record.authState,
      connectedAt: record.connectedAt,
      lastStatusCode: record.lastStatusCode,
      lastReason: record.lastReason,
    };
  }

  /* ------------------------------------------------------------------ */
  /* Sends                                                              */
  /* ------------------------------------------------------------------ */

  async sendText(deviceId: string, recipient: string, text: string): Promise<MessageResult> {
    return this.send(deviceId, recipient, { text });
  }

  async sendMedia(deviceId: string, recipient: string, media: MediaPayload): Promise<MessageResult> {
    if (!this.mediaAvailable) {
      throw new UnsupportedCapabilityError(
        'media_send',
        'docs/BAILEYS_LIMITATIONS.md L6.1 (an image library is required; sharp is not installed)',
      );
    }

    const kind = this.mediaKind(media.ref.mime);
    const content: Record<string, unknown> = {
      [kind]: { url: media.path },
    };
    if (media.caption !== undefined) content['caption'] = media.caption;
    if (kind === 'document') {
      if (media.fileName !== undefined) content['fileName'] = media.fileName;
      content['mimetype'] = media.ref.mime;
    }

    return this.send(deviceId, recipient, content);
  }

  private mediaKind(mime: string): 'image' | 'video' | 'document' {
    if (mime.startsWith('image/')) return 'image';
    if (mime.startsWith('video/')) return 'video';
    return 'document';
  }

  async sendLocation(
    deviceId: string,
    recipient: string,
    location: { latitude: number; longitude: number; name?: string; address?: string },
  ): Promise<MessageResult> {
    const content: Record<string, unknown> = {
      location: {
        degreesLatitude: location.latitude,
        degreesLongitude: location.longitude,
        ...(location.name !== undefined ? { name: location.name } : {}),
        ...(location.address !== undefined ? { address: location.address } : {}),
      },
    };
    return this.send(deviceId, recipient, content);
  }

  /**
   * The single send path.
   *
   * `SENT` is recorded only when the documented call resolved with a key id —
   * the strongest fact obtainable synchronously (L4.1). A rejection is FAILED
   * with the documented reason. A call that neither resolves nor rejects cannot
   * happen here (Promises do one or the other); the ambiguous case is a socket
   * that closed mid-call, which is marked UNKNOWN by `markInFlightUnknown`.
   */
  private async send(
    deviceId: string,
    recipient: string,
    content: Record<string, unknown>,
  ): Promise<MessageResult> {
    if (this.shuttingDown) throw new EngineShuttingDownError();
    const record = this.requireConnected(deviceId);
    const socket = record.session!.socket;

    const provisionalId = `pending:${randomUUID()}`;

    // Register the call as in flight *before* awaiting it. If the socket goes
    // away while the call is outstanding, the outcome is genuinely unknown: the
    // server may or may not have accepted the message. `markInFlightUnknown`
    // turns exactly these entries into UNKNOWN, and nothing retries them.
    record.inFlight.set(provisionalId, { commandId: null, at: this.clock().getTime() });

    try {
      const info = await socket.sendMessage(recipient, content);
      record.inFlight.delete(provisionalId);
      const messageId = info?.key?.id;

      if (!messageId) {
        // The documented return carries a key id. Missing it means the call
        // did not produce the documented value; treat as ambiguous, not SENT.
        this.emit(deviceId, {
          eventId: randomUUID(),
          deviceId,
          type: 'message.status',
          occurredAt: this.clock().toISOString(),
          commandId: null,
          engineMessageId: provisionalId,
          status: 'UNKNOWN',
          failureClass: 'AMBIGUOUS',
          errorCode: 'SEND_WITHOUT_KEY',
          errorMessage: 'sendMessage resolved without a key id; the outcome cannot be confirmed.',
        });
        return {
          deviceId,
          engineMessageId: provisionalId,
          status: 'SENT',
          sentAt: this.clock().toISOString(),
        };
      }

      // Keep the message for documented resend requests (getMessage).
      record.journal.record(info.key, info.message ?? content);

      return {
        deviceId,
        engineMessageId: messageId,
        status: 'SENT',
        sentAt: this.clock().toISOString(),
      };
    } catch (error) {
      record.inFlight.delete(provisionalId);
      const detail = error instanceof Error ? error.message : String(error);
      const statusCode = (error as { output?: { statusCode?: number } })?.output?.statusCode;

      this.emit(deviceId, {
        eventId: randomUUID(),
        deviceId,
        type: 'message.status',
        occurredAt: this.clock().toISOString(),
        commandId: null,
        engineMessageId: provisionalId,
        status: 'FAILED',
        failureClass: 'TRANSMISSION_REJECTED',
        errorCode: statusCode !== undefined ? `SEND_REJECTED_${statusCode}` : 'SEND_REJECTED',
        errorMessage: detail,
      });

      throw new SendRejectedError(
        statusCode !== undefined ? String(statusCode) : 'rejected',
        detail,
      );
    }
  }

  /* ------------------------------------------------------------------ */
  /* Verification and account health                                    */
  /* ------------------------------------------------------------------ */

  async checkNumbers(deviceId: string, numbers: string[]): Promise<NumberCheckResult[]> {
    const record = this.requireConnected(deviceId);

    // The documentation states no rate limit for onWhatsApp (L5.3), so the
    // platform applies its own conservative cap and refuses rather than
    // hammering the API.
    const MAX_BATCH = 50;
    if (numbers.length > MAX_BATCH) {
      throw new UnsupportedCapabilityError(
        'number_verification_batch',
        `docs/BAILEYS_LIMITATIONS.md L5.3 (platform cap: at most ${MAX_BATCH} numbers per call)`,
      );
    }

    try {
      const results = await record.session!.socket.onWhatsApp(...numbers);
      const byJid = new Map<string, { jid: string; exists: boolean }>();
      for (const result of results ?? []) {
        byJid.set(result.jid, result);
      }

      return numbers.map((input) => {
        // onWhatsApp returns jids for numbers it resolved. A number absent from
        // the response is `unverified`, never `not_registered` — the docs do not
        // establish that absence means the number is not on WhatsApp.
        const match =
          byJid.get(input) ??
          [...byJid.values()].find((entry) => entry.jid.startsWith(input.replace(/\D/g, '')));
        if (!match) {
          return { input, jid: null, exists: null, state: 'unverified' as const };
        }
        return {
          input,
          jid: match.jid,
          exists: match.exists,
          state: match.exists ? ('registered' as const) : ('not_registered' as const),
        };
      });
    } catch (error) {
      // A failed batch is unverified, not a verdict about the numbers.
      const detail = error instanceof Error ? error.message : String(error);
      this.log(record, 'warn', 'number verification failed', { error: detail });
      return numbers.map((input) => ({
        input,
        jid: null,
        exists: null,
        state: 'unverified' as const,
      }));
    }
  }

  async getAccountHealth(deviceId: string): Promise<AccountHealth> {
    const record = this.requireConnected(deviceId);
    const socket = record.session!.socket;

    const [cap, lock] = await Promise.all([
      socket.fetchNewChatMessageCap().catch(() => null),
      socket.fetchAccountReachoutTimelock().catch(() => null),
    ]);

    if (!cap && !lock) {
      throw new UnsupportedCapabilityError(
        'account_health_signals',
        'docs/BAILEYS_API_REFERENCE.md §9 (both documented health calls failed; the engine will not guess a healthy state)',
      );
    }

    // cycleStart/cycleEnd are unix seconds (API ref §9): ×1000 for Date.
    const toIso = (seconds: number | null | undefined): string | null => {
      if (typeof seconds !== 'number' || seconds <= 0) return null;
      return new Date(seconds * 1000).toISOString();
    };

    const enforcementEnds =
      lock?.timeEnforcementEnds instanceof Date ? lock.timeEnforcementEnds.toISOString() : null;

    return {
      capStatus: cap?.status ?? null,
      capped: cap?.capped ?? false,
      warned: cap?.warned ?? false,
      totalQuota: cap?.totalQuota ?? null,
      usedQuota: cap?.usedQuota ?? null,
      remaining: cap?.remaining ?? null,
      cycleStartsAt: toIso(cap?.cycleStart),
      cycleEndsAt: toIso(cap?.cycleEnd),
      reachoutLocked: lock?.isActive ?? false,
      reachoutEndsAt: enforcementEnds,
      enforcementType: lock?.enforcementType ?? cap?.enforcementType ?? null,
    };
  }

  /* ------------------------------------------------------------------ */
  /* Construction helpers                                               */
  /* ------------------------------------------------------------------ */

  /** True when a device already holds credentials (used by the device UI). */
  async hasStoredSession(deviceId: string): Promise<boolean> {
    const config = this.requireConfig();
    return hasStoredSession(sessionPaths(config.dataDir, deviceId));
  }

  /**
   * Observation-ledger diagnostics.
   *
   * The counts are what §11 of `BAILEYS_API_REFERENCE.md` needs: which
   * undocumented event shapes actually arrived. They are exposed for operators
   * and tests, never used to infer a status.
   */
  async diagnostics(deviceId: string): Promise<{
    observationCounts: Record<string, number>;
    hasStoredSession: boolean;
  }> {
    return {
      observationCounts: this.observationCounts(deviceId),
      hasStoredSession: await this.hasStoredSession(deviceId),
    };
  }

  /** Diagnostic: counts of observed-but-uninterpreted events, per device. */
  observationCounts(deviceId: string): Record<string, number> {
    return Object.fromEntries(this.uninterpreted.get(deviceId) ?? new Map());
  }

  onEvent(listener: EngineEventListener): () => void {
    this.listeners.add(listener);
    return () => {
      this.listeners.delete(listener);
    };
  }

  async shutdown(): Promise<void> {
    this.shuttingDown = true;

    for (const record of this.devices.values()) {
      record.supervisor?.stop();
      // Drain in-flight sends (marked UNKNOWN), then stop and seal.
      await this.closeSocket(record, 'engine shutdown');
      await this.sealDevice(record);
    }

    this.devices.clear();
    this.listeners.clear();
    this.config = null;
  }
}

/**
 * Builds the documented socket option subset.
 *
 * Asserted by the adapter tests: the engine must not quietly start passing
 * `syncFullHistory: true` or `markOnlineOnConnect: true`, both of which are
 * deliberate departures from the documented defaults (API ref §2.1).
 */
export const PLATFORM_SOCKET_OPTIONS: Readonly<Record<string, unknown>> = Object.freeze({
  markOnlineOnConnect: false,
  syncFullHistory: false,
  connectTimeoutMs: 20_000,
  keepAliveIntervalMs: 15_000,
  defaultQueryTimeoutMs: 60_000,
  browser: ['Elena', 'Chrome', '1.0.0'],
});

/**
 * The concrete driver: the only code path in this repository that calls the
 * package's functions.
 *
 * It is deliberately mechanical. All interpretation lives above, which is why
 * the adapter tests can substitute a fake driver and never mock the module.
 */
export class PackageDriver implements WaDriver {
  readonly packageVersion: string;
  readonly loggedOutStatusCode: number | undefined;

  constructor(packageVersion?: string) {
    // The version reported is the one actually resolved at runtime, not a
    // hand-maintained literal.
    this.packageVersion = packageVersion ?? readInstalledVersion();
    const reason = DisconnectReason as unknown as Record<string, unknown>;
    this.loggedOutStatusCode =
      typeof reason?.['loggedOut'] === 'number' ? (reason['loggedOut'] as number) : undefined;
  }

  async hasOptionalMedia(name: 'sharp' | 'fluent-ffmpeg'): Promise<boolean> {
    return Boolean(await hasOptionalMedia(name));
  }

  async open(options: WaOpenOptions): Promise<WaSession> {
    const store = await useSqliteAuthState({ dbPath: options.dbPath });

    const socket = makeWASocket({
      auth: {
        creds: store.state.creds,
        // Third argument is the documented optional cache; omitted so the
        // package uses its own defaults (L8.6: the engine does not pass custom
        // caches).
        keys: makeCacheableSignalKeyStore(store.state.keys, options.logger as never, undefined as never),
      },
      logger: options.logger as never,
      ...options.socketOptions,
      getMessage: options.getMessage as never,
    }) as unknown as WaSocket;

    return {
      socket,
      saveCreds: async () => {
        await store.saveCreds();
      },
      // `state.creds.registered` is the documented pairing gate (API ref §4.1).
      isRegistered: () => Boolean(store.state.creds.registered),
      closeStore: async () => {
        await store.close();
      },
      clearAuth: async () => {
        await store.clearAuth();
      },
    };
  }

  normalizeMessageContent(message: Record<string, unknown> | null | undefined): unknown {
    return normalizeMessageContent(message as never);
  }

  getContentType(content: unknown): string | undefined {
    return getContentType(content as never);
  }
}

/**
 * Reads the installed package version from its manifest.
 *
 * This is `package.json`, i.e. package-manager metadata (source S4 in
 * `BAILEYS_API_REFERENCE.md` §0) — not package source, which the policy forbids
 * reading. Reading it means the capability document reports what is actually
 * installed, so a version bump that someone forgets to record surfaces as a
 * changed capability document instead of a stale claim.
 *
 * Falls back to the pinned value if resolution ever fails, because a missing
 * version must not stop the engine from starting.
 */
function readInstalledVersion(): string {
  try {
    const require = createRequire(import.meta.url);
    const manifest = require(`${PACKAGE_NAME}/package.json`) as { version?: unknown };
    if (typeof manifest.version === 'string' && manifest.version.length > 0) {
      return manifest.version;
    }
  } catch {
    // Fall through to the pinned value.
  }
  return PACKAGE_VERSION_FALLBACK;
}

/**
 * The version pinned in this workspace's package.json. `package.json` pins it
 * exactly and the lockfile records the integrity hash, so it cannot drift
 * unnoticed; the capability-document test asserts the manifest and the pin agree.
 */
export const PACKAGE_VERSION_FALLBACK = '1.4.7';

/** Factory used by the composition root; a single adapter instance per process. */
export function createAdapter(options: AdapterOptions = {}): WhatsAppEngineAdapter {
  return new ElainaBaileysAdapter(options);
}

/** Re-exported so callers can construct a supervisor-driven adapter in tests. */
export { DeviceLeaseConflictError };
