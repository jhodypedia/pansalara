/**
 * A fake WhatsApp driver.
 *
 * This is the seam the adapter tests use. It is **not** a mock of the package:
 * there is no `vi.mock('@rexxhayanasi/elaina-baileys')` anywhere in this suite,
 * because mocking the module would mean the tests encode assumptions about
 * package internals — precisely what the documentation-only policy forbids.
 *
 * Instead the fake implements `WaDriver`, the interface the adapter is written
 * against. It records every call and lets a test emit scripted events, which is
 * exactly the behaviour the adapter is responsible for interpreting.
 */

import type {
  WaDriver,
  WaMessageInfo,
  WaMessageKey,
  WaOpenOptions,
  WaSession,
  WaSocket,
} from '../../src/types/wa-driver.js';

export interface RecordedSend {
  jid: string;
  content: Record<string, unknown>;
  options?: Record<string, unknown>;
}

export interface FakeDriverOptions {
  /** Package version the fake reports. */
  packageVersion?: string;
  /** Whether `hasOptionalMedia('sharp')` returns true. */
  media?: boolean;
  /** Value reported for `DisconnectReason.loggedOut`. */
  loggedOutStatusCode?: number;
  /** When true, `open()` rejects with this error. */
  failOpen?: Error;
  /** Overrides the message returned by `sendMessage`. */
  sendResult?: (jid: string, content: Record<string, unknown>) => Partial<WaMessageInfo>;
  /** When set, `sendMessage` rejects with this error. */
  failSend?: Error;
  /** When true, `requestPairingCode` rejects with this error. */
  failPairing?: Error;
  /** Whether `state.creds.registered` reports true. */
  registered?: boolean;
  /** Result of `onWhatsApp`, keyed by the number as given. */
  whatsAppResults?: Record<string, { jid: string; exists: boolean }>;
  /** When set, `onWhatsApp` rejects. */
  failCheck?: Error;
}

export class FakeDriver implements WaDriver {
  readonly packageVersion: string;
  readonly loggedOutStatusCode: number | undefined;

  private options: FakeDriverOptions;

  /** Every `open()` call, in order. */
  opens: WaOpenOptions[] = [];
  /** Sockets handed out, newest last. */
  sockets: FakeSocket[] = [];
  /** Sessions handed out, newest last. */
  sessions: FakeSession[] = [];
  /** Every `getContentType` call, so tests can assert normalization happened. */
  normalizeCalls = 0;

  constructor(options: FakeDriverOptions = {}) {
    this.options = options;
    this.packageVersion = options.packageVersion ?? '1.4.7';
    this.loggedOutStatusCode = options.loggedOutStatusCode ?? 401;
  }

  async hasOptionalMedia(name: 'sharp' | 'fluent-ffmpeg'): Promise<boolean> {
    return name === 'sharp' ? (this.options.media ?? true) : false;
  }

  async open(options: WaOpenOptions): Promise<WaSession> {
    this.opens.push(options);
    if (this.options.failOpen) {
      throw this.options.failOpen;
    }

    const session = new FakeSession(
      this.options,
      options,
      () => this.normalizeCalls++,
    );
    this.sessions.push(session);
    this.sockets.push(session.socket);
    return session;
  }

  normalizeMessageContent(message: Record<string, unknown> | null | undefined): unknown {
    // Simulates the documented unwrapping: a single-wrapper message is
    // unwrapped one level, which is enough to prove the adapter normalized
    // before reading (`conversation` lives inside the wrapper).
    if (!message) return message;
    const keys = Object.keys(message);
    if (keys.length === 1) {
      const inner = message[keys[0]!] as { message?: unknown } | undefined;
      if (inner && typeof inner === 'object' && 'message' in inner) {
        return inner.message;
      }
    }
    return message;
  }

  getContentType(content: unknown): string | undefined {
    if (typeof content !== 'object' || content === null) return undefined;
    const keys = Object.keys(content as Record<string, unknown>);
    return keys[0];
  }

  /** The most recently opened socket. Throws when nothing was opened. */
  get lastSocket(): FakeSocket {
    const socket = this.sockets.at(-1);
    if (!socket) throw new Error('FakeDriver: no socket was opened');
    return socket;
  }

  get lastSession(): FakeSession {
    const session = this.sessions.at(-1);
    if (!session) throw new Error('FakeDriver: no session was opened');
    return session;
  }
}

export class FakeSession implements WaSession {
  readonly socket: FakeSocket;
  saveCredsCalls = 0;
  closeCalls = 0;
  clearAuthCalls = 0;
  private registered: boolean;

  constructor(options: FakeDriverOptions, openOptions: WaOpenOptions, onNormalize: () => void) {
    this.socket = new FakeSocket(options, openOptions, onNormalize);
    this.registered = options.registered ?? false;
  }

  saveCreds = async (): Promise<void> => {
    this.saveCredsCalls += 1;
  };

  isRegistered = (): boolean => this.registered;

  closeStore = async (): Promise<void> => {
    this.closeCalls += 1;
  };

  clearAuth = async (): Promise<void> => {
    this.clearAuthCalls += 1;
  };
}

export class FakeSocket implements WaSocket {
  user: { id: string } | null = { id: '15550000000@s.whatsapp.net' };
  readonly ev: FakeEventEmitter;

  endedWith: Error | undefined;
  logoutCalls = 0;
  pairingRequests: string[] = [];
  sends: RecordedSend[] = [];
  healthCalls = 0;
  reachoutCalls = 0;

  private options: FakeDriverOptions;
  private openOptions: WaOpenOptions;
  private onNormalize: () => void;

  constructor(options: FakeDriverOptions, openOptions: WaOpenOptions, onNormalize: () => void) {
    this.options = options;
    this.openOptions = openOptions;
    this.onNormalize = onNormalize;
    this.ev = new FakeEventEmitter();
  }

  sendMessage = async (
    jid: string,
    content: Record<string, unknown>,
    options?: Record<string, unknown>,
  ): Promise<WaMessageInfo> => {
    this.sends.push({ jid, content, ...(options ? { options } : {}) });
    if (this.options.failSend) throw this.options.failSend;

    const override = this.options.sendResult?.(jid, content) ?? {};
    return {
      key: {
        remoteJid: jid,
        fromMe: true,
        id: `MSG_${this.sends.length}`,
        ...(override.key ?? {}),
      },
      message: content,
      messageTimestamp: Math.floor(Date.now() / 1000),
      ...override,
    };
  };

  requestPairingCode = async (phone: string): Promise<string> => {
    this.pairingRequests.push(phone);
    if (this.options.failPairing) throw this.options.failPairing;
    return 'ABCD1234';
  };

  cancelPairingCode = (): boolean => true;

  end = (error?: Error): void => {
    this.endedWith = error;
  };

  logout = async (): Promise<void> => {
    this.logoutCalls += 1;
  };

  onWhatsApp = async (...numbers: string[]): Promise<Array<{ jid: string; exists: boolean }>> => {
    if (this.options.failCheck) throw this.options.failCheck;
    const results = this.options.whatsAppResults ?? {};
    return numbers
      .map((number) => results[number])
      .filter((entry): entry is { jid: string; exists: boolean } => entry !== undefined);
  };

  fetchNewChatMessageCap = async () => {
    this.healthCalls += 1;
    return {
      status: 'NONE' as const,
      capped: false,
      warned: false,
      totalQuota: 1000,
      usedQuota: 25,
      remaining: 975,
      cycleStart: 1_800_000_000,
      cycleEnd: 1_802_592_000,
    };
  };

  fetchAccountReachoutTimelock = async () => {
    this.reachoutCalls += 1;
    return { isActive: false };
  };

  /** Test hook: emits a scripted event through `ev.process`. */
  async emit(events: Record<string, unknown>): Promise<void> {
    await this.ev.flush(events);
  }

  /** Test hook: the options the adapter handed to the package. */
  get passedOptions(): WaOpenOptions {
    return this.openOptions;
  }

  /** Test hook: marks that normalization was consulted. */
  noteNormalize(): void {
    this.onNormalize();
  }
}

export class FakeEventEmitter {
  private processHandlers: Array<(events: Record<string, unknown>) => void | Promise<void>> = [];
  private credsHandlers: Array<() => void | Promise<void>> = [];

  on(event: 'creds.update', handler: () => void | Promise<void>): void {
    if (event === 'creds.update') this.credsHandlers.push(handler);
  }

  process(handler: (events: Record<string, unknown>) => void | Promise<void>): void {
    this.processHandlers.push(handler);
  }

  async flush(events: Record<string, unknown>): Promise<void> {
    for (const handler of this.processHandlers) {
      await handler(events);
    }
  }

  async flushCreds(): Promise<void> {
    for (const handler of this.credsHandlers) {
      await handler();
    }
  }

  get hasCredsHandler(): boolean {
    return this.credsHandlers.length > 0;
  }

  get processHandlerCount(): number {
    return this.processHandlers.length;
  }
}

/** Flushes pending microtasks so adapter event work settles. */
export async function settle(): Promise<void> {
  await new Promise((resolve) => setImmediate(resolve));
  await new Promise((resolve) => setImmediate(resolve));
}

export const CONNECTED_KEY: WaMessageKey = {
  remoteJid: '15550001111@s.whatsapp.net',
  fromMe: false,
  id: 'IN_1',
};

/**
 * A documented `connection.update` batch for the open state (API ref §5).
 *
 * Wrapped the way `sock.ev.process` hands events over: one object keyed by the
 * event name, not the bare payload.
 */
export const OPEN_UPDATE: Record<string, unknown> = {
  'connection.update': { connection: 'open' },
};

/** A documented close batch carrying a status code (API ref §5). */
export function closeUpdate(statusCode: number | null, message = 'closed'): Record<string, unknown> {
  return {
    'connection.update': {
      connection: 'close',
      lastDisconnect: { error: { message, output: { statusCode } } },
    },
  };
}

/** A `connection.update` batch with an undocumented intermediate value. */
export function undocumentedConnection(value: string): Record<string, unknown> {
  return { 'connection.update': { connection: value } };
}

/** A documented `messages.upsert` notify batch (API ref §7.1). */
export function upsertBatch(
  messages: Array<Record<string, unknown>>,
  type: 'notify' | 'append' = 'notify',
): Record<string, unknown> {
  return { 'messages.upsert': { messages, type } };
}
