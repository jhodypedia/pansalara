/**
 * WhatsApp Engine adapter contract.
 *
 * IMPORTANT — this file defines the *internal* application interface only.
 *
 * It deliberately contains NO import of `@rexxhayanasi/elaina-baileys`.
 * The only module permitted to import the package is:
 *
 *   src/adapters/elaina-baileys.adapter.ts
 *
 * Every capability declared here maps to a documented operation recorded in
 * docs/BAILEYS_API_REFERENCE.md, or must return an explicit unsupported-capability
 * error. Nothing is guessed and nothing is invented.
 */

import type {
  DeviceStatus,
  EngineCapabilities,
  EngineEvent,
  MediaRef,
  SupportedSendType,
  UnsupportedSendType,
} from '@elena/shared-types';

/** Configuration handed to the adapter once per process. */
export interface EngineConfig {
  /** Absolute directory where per-device auth state is stored (encrypted at rest). */
  dataDir: string;
  /** Encryption key material for the at-rest session store. Never logged. */
  sessionKey: string;
  /** Maximum simultaneous device sockets this process will own. */
  maxDevices: number;
  /** pino level. */
  logLevel: 'fatal' | 'error' | 'warn' | 'info' | 'debug' | 'trace' | 'silent';
  /** True when the deployment allows real sockets (disabled in tests/CI). */
  liveConnections: boolean;
}

export interface ConnectionResult {
  deviceId: string;
  status: DeviceStatus;
  /** Present when the flow produced a pairing code. */
  pairingCode?: string;
  /** Present when the flow produced a QR payload (only after it is verified). */
  qrPayload?: string;
  /** Seconds until the artifact expires, when the engine knows. */
  expiresInSeconds?: number;
}

export interface ConnectionStatus {
  deviceId: string;
  status: DeviceStatus;
  authState: 'NONE' | 'PENDING' | 'AUTHENTICATED' | 'EXPIRED' | 'REVOKED';
  connectedAt: string | null;
  lastStatusCode: number | null;
  lastReason: string | null;
}

export interface MessageResult {
  deviceId: string;
  /** The provider-side message id when the documented call returned one. */
  engineMessageId: string;
  /** Always SENT here: resolve of the documented send call is the only evidence. */
  status: 'SENT';
  sentAt: string;
}

export interface MediaPayload {
  ref: MediaRef;
  /** Local path materialized by the engine. Passed through to the documented send call. */
  path: string;
  caption?: string;
  fileName?: string;
}

export interface NumberCheckResult {
  input: string;
  jid: string | null;
  exists: boolean | null;
  /** Never assume registration: `unverified` when the call could not establish it. */
  state: 'registered' | 'not_registered' | 'unverified';
}

export interface AccountHealth {
  capStatus: 'NONE' | 'FIRST_WARNING' | 'SECOND_WARNING' | 'CAPPED' | null;
  capped: boolean;
  warned: boolean;
  totalQuota: number | null;
  usedQuota: number | null;
  remaining: number | null;
  cycleStartsAt: string | null;
  cycleEndsAt: string | null;
  reachoutLocked: boolean;
  reachoutEndsAt: string | null;
  enforcementType: string | null;
}

/**
 * Raised when a capability is not established by official documentation.
 * The message carries the limitation reference so the caller can surface it.
 */
export class UnsupportedCapabilityError extends Error {
  readonly capability: string;
  readonly limitationRef: string;

  constructor(capability: string, limitationRef: string, detail?: string) {
    super(
      detail ??
        `Capability "${capability}" is not established by the official documentation (see ${limitationRef}).`,
    );
    this.name = 'UnsupportedCapabilityError';
    this.capability = capability;
    this.limitationRef = limitationRef;
  }
}

export type EngineEventListener = (event: EngineEvent) => void;

/**
 * The internal WhatsApp engine contract.
 *
 * Every method maps to a documented operation. A method whose backing capability
 * is undocumented throws `UnsupportedCapabilityError` instead of pretending.
 */
export interface WhatsAppEngineAdapter {
  initialize(config: EngineConfig): Promise<void>;
  capabilities(): EngineCapabilities;

  connect(deviceId: string, options?: { method?: 'pairing_code' | 'qr'; phone?: string }): Promise<ConnectionResult>;
  disconnect(deviceId: string): Promise<void>;
  destroy(deviceId: string): Promise<void>;
  getConnectionStatus(deviceId: string): Promise<ConnectionStatus>;

  requestPairingCode(deviceId: string, phone: string): Promise<{ code: string; expiresInSeconds: number }>;

  sendText(deviceId: string, recipient: string, text: string): Promise<MessageResult>;
  sendMedia(deviceId: string, recipient: string, media: MediaPayload): Promise<MessageResult>;
  sendLocation(
    deviceId: string,
    recipient: string,
    location: { latitude: number; longitude: number; name?: string; address?: string },
  ): Promise<MessageResult>;

  checkNumbers(deviceId: string, numbers: string[]): Promise<NumberCheckResult[]>;
  getAccountHealth(deviceId: string): Promise<AccountHealth>;

  onEvent(listener: EngineEventListener): () => void;
  shutdown(): Promise<void>;

  /**
   * Optional diagnostics, deliberately outside the send path.
   *
   * Exposed by the concrete adapter for the engine's status endpoint so an
   * operator can see what the observation ledger is collecting (which events
   * were seen but could not be interpreted because their shapes are
   * undocumented) without that counting as a capability.
   */
  diagnostics?(deviceId: string): Promise<{
    observationCounts: Record<string, number>;
    hasStoredSession: boolean;
  }>;
}

/** Convenience: the send-type partitions the composer must respect. */
export const CAPABILITY_MATRIX: {
  supported: readonly SupportedSendType[];
  unsupported: readonly UnsupportedSendType[];
} = {
  supported: ['text', 'image', 'video', 'document', 'location'],
  unsupported: ['sticker', 'audio', 'contact', 'reaction', 'view_once_text', 'poll', 'album', 'interactive'],
};
