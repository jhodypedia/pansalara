/**
 * Low-level WhatsApp driver contract.
 *
 * This file is pure types: it names the *documented* surface of
 * `@rexxhayanasi/elaina-baileys` without importing it. The concrete
 * implementation lives in `src/adapters/elaina-baileys.adapter.ts`, the single
 * module permitted to import the package (enforced by
 * `scripts/check-adapter-imports.mjs`).
 *
 * Why a driver at all: the adapter contract tests must exercise the adapter's
 * own logic (state machine, error mapping, event normalization) without opening
 * a real WhatsApp socket. Injecting a driver is how that is done — the package
 * is never mocked at module level, and the tests never reach into it.
 *
 * Every member below corresponds to a documented operation in
 * `docs/BAILEYS_API_REFERENCE.md`; the section is cited on each one. Nothing
 * here is invented, and anything not documented is absent on purpose.
 */

/** A message key, as documented for `WebMessageInfo.key` (API ref §6.1). */
export interface WaMessageKey {
  remoteJid: string;
  remoteJidAlt?: string | null;
  participant?: string | null;
  participantAlt?: string | null;
  fromMe: boolean;
  id: string;
}

/** The subset of `WebMessageInfo` the engine reads (API ref §6.1, §7.1). */
export interface WaMessageInfo {
  key: WaMessageKey;
  message?: Record<string, unknown> | null;
  messageTimestamp?: number | null;
}

/**
 * The documented socket surface (API ref §2.1–§2.3, §6.1, §7.4, §7.5, §9).
 *
 * Deliberately narrow: only the operations the platform actually uses appear.
 * A member that is not here is not used anywhere in the engine.
 */
export interface WaSocket {
  /** `sock.user.id` — the account's own JID (API ref §2.3). */
  readonly user: { id: string } | null;

  /** `sock.ev` — the documented event emitter (API ref §2.2). */
  readonly ev: WaEventEmitter;

  /** `sendMessage(jid, content, options?) => WebMessageInfo` (API ref §6.1). */
  sendMessage(
    jid: string,
    content: Record<string, unknown>,
    options?: Record<string, unknown>,
  ): Promise<WaMessageInfo>;

  /** `requestPairingCode(phone, customCode?) => Promise<string>` (API ref §4.1). */
  requestPairingCode(phone: string, customCode?: string): Promise<string>;

  /** `cancelPairingCode() => boolean` (API ref §4.1). */
  cancelPairingCode(): boolean;

  /** `end()` — stops the socket without unlinking (API ref §2.3). */
  end(error?: Error): void;

  /** `logout()` — unlinks the device on WhatsApp's side (API ref §2.3). */
  logout(): Promise<void>;

  /** `onWhatsApp(...numbers) => [{jid, exists}]` (API ref §7.4). */
  onWhatsApp(
    ...numbers: string[]
  ): Promise<Array<{ jid: string; exists: boolean }>>;

  /** New-chat thread quota (API ref §9). */
  fetchNewChatMessageCap(): Promise<WaNewChatMessageCap>;

  /** Reachout timelock (API ref §9). */
  fetchAccountReachoutTimelock(): Promise<WaReachoutTimelock>;
}

/** Documented `connection.update` payload (API ref §5, §4.2, §9). */
export interface WaConnectionUpdate {
  connection?: unknown;
  lastDisconnect?: unknown;
  reachoutTimeLock?: unknown;
}

export interface WaEventEmitter {
  /** The one mandatory direct subscription (API ref §2.2). */
  on(event: 'creds.update', handler: () => void | Promise<void>): void;
  /** One object per flush instead of one callback per event (API ref §2.2). */
  process(handler: (events: Record<string, unknown>) => void | Promise<void>): void;
}

/**
 * Documented `fetchNewChatMessageCap()` result (API ref §9).
 *
 * `cycleStart`/`cycleEnd` are unix seconds; `remaining` is `undefined` when the
 * server omits either quota field.
 */
export interface WaNewChatMessageCap {
  status: 'NONE' | 'FIRST_WARNING' | 'SECOND_WARNING' | 'CAPPED';
  capped: boolean;
  warned: boolean;
  totalQuota: number | null;
  usedQuota: number | null;
  remaining?: number | null;
  cycleStart?: number | null;
  cycleEnd?: number | null;
  serverTime?: number | null;
  enforcementType?: string | null;
}

/** Documented `fetchAccountReachoutTimelock()` result (API ref §9). */
export interface WaReachoutTimelock {
  isActive: boolean;
  timeEnforcementEnds?: Date | null;
  enforcementType?: string | null;
}

/** Everything the driver opens for one device. */
export interface WaSession {
  socket: WaSocket;
  /** The documented `saveCreds` that must be wired to `creds.update`. */
  saveCreds: () => Promise<void>;
  /** `state.creds.registered` — documented gate before requesting a pairing code (API ref §4.1). */
  isRegistered: () => boolean;
  /** Releases only connections the store opened itself (documented). */
  closeStore: () => Promise<void>;
  /** Deletes the stored auth (documented for the SQLite store, API ref §3). */
  clearAuth: () => Promise<void>;
}

export interface WaOpenOptions {
  /** Absolute path of the per-device SQLite auth database. */
  dbPath: string;
  /** pino-compatible logger, already redacted by the engine. */
  logger: unknown;
  /** Supplies old messages so the socket can answer resend requests (API ref §2.1). */
  getMessage: (key: WaMessageKey) => Promise<Record<string, unknown> | undefined>;
  /** Bounded, documented option overrides (API ref §2.1 "Platform usage"). */
  socketOptions: Record<string, unknown>;
}

/**
 * The package boundary, as the adapter sees it.
 *
 * An implementation of this interface is the *only* thing that touches
 * `@rexxhayanasi/elaina-baileys`. Tests supply a fake implementation that
 * records calls and emits scripted events.
 */
export interface WaDriver {
  /** The pinned package version, read from the installed package metadata. */
  readonly packageVersion: string;

  /** `hasOptionalMedia(name)` (API ref §10, L6.1). */
  hasOptionalMedia(name: 'sharp' | 'fluent-ffmpeg'): Promise<boolean>;

  /** Opens a SQLite-backed auth store and a socket for one device. */
  open(options: WaOpenOptions): Promise<WaSession>;

  /** `normalizeMessageContent(message, depth?)` (API ref §7.2, L3.4). */
  normalizeMessageContent(message: Record<string, unknown> | null | undefined): unknown;

  /** `getContentType(content)` (API ref §7.2). */
  getContentType(content: unknown): string | undefined;

  /** `DisconnectReason.loggedOut` — the only named enum member (API ref §4.3). */
  readonly loggedOutStatusCode: number | undefined;
}
