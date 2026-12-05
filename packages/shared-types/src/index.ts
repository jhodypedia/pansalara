/**
 * Canonical shared contracts for the Elena platform.
 *
 * This package is the single source of truth for cross-service types:
 *  - internal HTTP contracts (Laravel <-> Rust <-> Node)
 *  - event envelope consumed by realtime clients and webhook workers
 *  - device state machine values
 *  - message/campaign status vocabulary
 *
 * SECURITY: nothing here may contain credentials, session material, or PII
 * beyond what a caller already owns.
 */

export const SCHEMA_VERSION = '1.0.0' as const;

/* -------------------------------------------------------------------------- */
/* Device connection state machine                                            */
/* -------------------------------------------------------------------------- */

export const DEVICE_STATUSES = [
  'CREATED',
  'INITIALIZING',
  'WAITING_FOR_QR',
  'WAITING_FOR_PAIRING',
  'CONNECTED',
  'DISCONNECTED',
  'RECONNECTING',
  'AUTHENTICATION_FAILED',
  'LOGGED_OUT',
  'ERROR',
] as const;

export type DeviceStatus = (typeof DEVICE_STATUSES)[number];

/**
 * No transition here is derived from anything except a documented engine signal.
 * CONNECTED may only be entered from the documented `connection.update` value `open`.
 */
export const DEVICE_STATUS_TRANSITIONS: Readonly<Record<DeviceStatus, readonly DeviceStatus[]>> = {
  CREATED: ['INITIALIZING', 'ERROR'],
  INITIALIZING: ['WAITING_FOR_QR', 'WAITING_FOR_PAIRING', 'CONNECTED', 'AUTHENTICATION_FAILED', 'ERROR'],
  WAITING_FOR_QR: ['CONNECTED', 'DISCONNECTED', 'AUTHENTICATION_FAILED', 'ERROR'],
  WAITING_FOR_PAIRING: ['CONNECTED', 'DISCONNECTED', 'AUTHENTICATION_FAILED', 'ERROR'],
  CONNECTED: ['DISCONNECTED', 'LOGGED_OUT', 'ERROR'],
  DISCONNECTED: ['RECONNECTING', 'INITIALIZING', 'LOGGED_OUT', 'ERROR'],
  RECONNECTING: ['CONNECTED', 'DISCONNECTED', 'AUTHENTICATION_FAILED', 'LOGGED_OUT', 'ERROR'],
  AUTHENTICATION_FAILED: ['INITIALIZING', 'ERROR'],
  LOGGED_OUT: ['INITIALIZING'],
  ERROR: ['INITIALIZING', 'DISCONNECTED'],
};

export type DeviceAuthState = 'NONE' | 'PENDING' | 'AUTHENTICATED' | 'EXPIRED' | 'REVOKED';

/* -------------------------------------------------------------------------- */
/* Message / recipient status vocabulary                                      */
/* -------------------------------------------------------------------------- */

export const MESSAGE_STATUSES = [
  'QUEUED',
  'PROCESSING',
  'SENT',
  'DELIVERED',
  'READ',
  'FAILED',
  'SKIPPED',
  'CANCELLED',
  'UNKNOWN',
] as const;

export type MessageStatus = (typeof MESSAGE_STATUSES)[number];

export const RECIPIENT_STATUSES = [
  'QUEUED',
  'PROCESSING',
  'RETRY_READY',
  'SENT',
  'DELIVERED',
  'READ',
  'FAILED',
  'SKIPPED',
  'CANCELLED',
  'UNKNOWN',
] as const;

export type RecipientStatus = (typeof RECIPIENT_STATUSES)[number];

/** Failure classes drive retry policy. Ambiguity is never retried automatically. */
export const FAILURE_CLASSES = [
  'PRE_TRANSMISSION',
  'TRANSMISSION_REJECTED',
  'TRANSMISSION_FAILED',
  'AMBIGUOUS',
  'PERMANENT',
] as const;

export type FailureClass = (typeof FAILURE_CLASSES)[number];

export const RETRYABLE_FAILURE_CLASSES: readonly FailureClass[] = [
  'PRE_TRANSMISSION',
  'TRANSMISSION_REJECTED',
  'TRANSMISSION_FAILED',
];

/* -------------------------------------------------------------------------- */
/* Campaign lifecycle                                                         */
/* -------------------------------------------------------------------------- */

export const CAMPAIGN_STATUSES = [
  'DRAFT',
  'SCHEDULED',
  'PREPARING',
  'QUEUED',
  'RUNNING',
  'PAUSING',
  'PAUSED',
  'COMPLETED',
  'CANCELLED',
  'FAILED',
] as const;

export type CampaignStatus = (typeof CAMPAIGN_STATUSES)[number];

export const CAMPAIGN_RUN_STATUSES = [
  'PREPARING',
  'QUEUED',
  'RUNNING',
  'PAUSING',
  'PAUSED',
  'COMPLETED',
  'CANCELLED',
  'FAILED',
] as const;

export type CampaignRunStatus = (typeof CAMPAIGN_RUN_STATUSES)[number];

/** Per-lane scheduling state. One lane per (campaign_run, device). */
export const LANE_STATUSES = [
  'QUEUED',
  'RUNNING',
  'PAUSED',
  'PAUSED_DEVICE',
  'PAUSED_ENGINE',
  'PAUSED_ACCOUNT_LIMIT',
  'COMPLETED',
  'CANCELLED',
] as const;

export type LaneStatus = (typeof LANE_STATUSES)[number];

export const DELAY_MODES = ['FIXED', 'RANGE'] as const;
export type DelayMode = (typeof DELAY_MODES)[number];

export const DELAY_UNITS = ['MS', 'S', 'MIN'] as const;
export type DelayUnit = (typeof DELAY_UNITS)[number];

/* -------------------------------------------------------------------------- */
/* Delay configuration (per campaign-device lane)                              */
/* -------------------------------------------------------------------------- */

export interface DelayConfig {
  mode: DelayMode;
  /** Lower bound in milliseconds. For FIXED, equals maxMs. */
  minMs: number;
  /** Upper bound in milliseconds. */
  maxMs: number;
  /** Used when mode === RANGE and no sample can be drawn. */
  defaultMs: number;
  /** Presentation only; storage is always milliseconds. */
  unit: DelayUnit;
}

export const DEFAULT_DELAY_CONFIG: DelayConfig = {
  mode: 'FIXED',
  minMs: 15_000,
  maxMs: 15_000,
  defaultMs: 15_000,
  unit: 'S',
};

/** Absolute floor the UI and API both enforce. */
export const MIN_DELAY_MS = 250;
/** Absolute ceiling to keep estimates sane. */
export const MAX_DELAY_MS = 24 * 60 * 60 * 1000;

/* -------------------------------------------------------------------------- */
/* Internal request envelope                                                  */
/* -------------------------------------------------------------------------- */

export type InternalService = 'laravel' | 'rust-gateway' | 'whatsapp-engine';

export interface InternalRequestContext {
  /** Client-generated id for this HTTP call. */
  requestId: string;
  /** Propagated from the originating user request / campaign run. */
  correlationId: string;
  /** Verified by the receiver from the signed context, never trusted from the body. */
  caller: InternalService;
  tenantId: string | null;
  /** Unix epoch milliseconds when the request was signed. */
  signedAt: number;
}

/* -------------------------------------------------------------------------- */
/* Engine contract (Rust -> Node)                                             */
/* -------------------------------------------------------------------------- */

export const ENGINE_COMMAND_TYPES = [
  'connect',
  'disconnect',
  'destroy',
  'send',
  'request_pairing_code',
  'check_numbers',
  'account_health',
  'mark_read',
  'send_presence',
  'group_metadata',
  'chat_modify',
] as const;

export type EngineCommandType = (typeof ENGINE_COMMAND_TYPES)[number];

/** Content types the adapter can actually send, per the documented surface. */
export const SUPPORTED_SEND_TYPES = [
  'text',
  'image',
  'video',
  'document',
  'location',
] as const;

export type SupportedSendType = (typeof SUPPORTED_SEND_TYPES)[number];

/** Types named by the package but with no documented send shape. */
export const UNSUPPORTED_SEND_TYPES = [
  'sticker',
  'audio',
  'contact',
  'reaction',
  'view_once_text',
  'poll',
  'album',
  'interactive',
] as const;

export type UnsupportedSendType = (typeof UNSUPPORTED_SEND_TYPES)[number];

export interface MediaRef {
  bucket: string;
  key: string;
  mime: string;
  bytes: number;
  sha256: string;
}

export interface SendTextPayload {
  type: 'text';
  text: string;
}

export interface SendMediaPayload {
  type: 'image' | 'video' | 'document';
  /** Local path handed to the engine; the engine passes a path, never a buffer. */
  path: string;
  mime: string;
  caption?: string;
  fileName?: string;
}

export interface SendLocationPayload {
  type: 'location';
  latitude: number;
  longitude: number;
  name?: string;
  address?: string;
}

export type SendPayload = SendTextPayload | SendMediaPayload | SendLocationPayload;

export interface SendCommand {
  commandId: string;
  deviceId: string;
  tenantId: string;
  campaignId: string | null;
  recipientId: string | null;
  attempt: number;
  to: string;
  payload: SendPayload;
  mediaRef: MediaRef | null;
  requestId: string;
  correlationId: string;
  deadlineMs: number;
}

export interface SendAccepted {
  commandId: string;
  engineMessageId: string;
  accepted: true;
}

/* -------------------------------------------------------------------------- */
/* Capability document reported by the engine                                 */
/* -------------------------------------------------------------------------- */

export interface EngineCapabilities {
  packageName: string;
  packageVersion: string;
  nodeVersion: string;
  /** Whether an optional image library is present (media sends require it). */
  media: boolean;
  /** QR login is blocked until the payload shape is verified. */
  qrLogin: boolean;
  pairingCodeLogin: boolean;
  supportedSendTypes: SupportedSendType[];
  unsupportedSendTypes: UnsupportedSendType[];
  /** Delivery/read receipt mapping verified? Drives `delivered_supported`. */
  deliveryReceipts: boolean;
  readReceipts: boolean;
  accountHealthSignals: boolean;
  numberVerification: boolean;
  groups: boolean;
  channelsRead: boolean;
  channelsWrite: boolean;
  generatedAt: string;
}

/* -------------------------------------------------------------------------- */
/* Engine -> Rust events                                                      */
/* -------------------------------------------------------------------------- */

export const ENGINE_EVENT_TYPES = [
  'connection.state',
  'qr.updated',
  'pairing.code',
  'message.received',
  'message.status',
  'message.deleted',
  'message.reaction',
  'account.limit',
  'engine.error',
] as const;

export type EngineEventType = (typeof ENGINE_EVENT_TYPES)[number];

export interface EngineEventBase {
  eventId: string;
  deviceId: string;
  type: EngineEventType;
  /** ISO-8601 UTC. */
  occurredAt: string;
}

export interface ConnectionStateEvent extends EngineEventBase {
  type: 'connection.state';
  status: DeviceStatus;
  /** Documented disconnect code, when the engine could read one. */
  statusCode: number | null;
  reason: string | null;
}

export interface QrUpdatedEvent extends EngineEventBase {
  type: 'qr.updated';
  /** Null until the QR payload shape is verified (limitations L1.1). */
  payload: string | null;
  expiresInSeconds: number | null;
}

export interface PairingCodeEvent extends EngineEventBase {
  type: 'pairing.code';
  code: string;
  expiresInSeconds: number;
}

export interface MessageReceivedEvent extends EngineEventBase {
  type: 'message.received';
  remoteJid: string;
  remoteJidAlt: string | null;
  participant: string | null;
  participantAlt: string | null;
  fromMe: boolean;
  engineMessageId: string;
  /** Normalized content type (wrapper already unwrapped). */
  contentType: string;
  /** Outer wrapper key, kept for diagnostics. */
  wrapperType: string | null;
  text: string | null;
  caption: string | null;
  messageTimestamp: number;
  rawRef: string | null;
}

export interface MessageStatusEvent extends EngineEventBase {
  type: 'message.status';
  commandId: string | null;
  engineMessageId: string;
  status: 'SENT' | 'DELIVERED' | 'READ' | 'FAILED' | 'UNKNOWN';
  failureClass: FailureClass | null;
  errorCode: string | null;
  errorMessage: string | null;
}

export interface AccountLimitEvent extends EngineEventBase {
  type: 'account.limit';
  /** Documented new-chat thread cap status. */
  capStatus: 'NONE' | 'FIRST_WARNING' | 'SECOND_WARNING' | 'CAPPED' | null;
  capped: boolean;
  warned: boolean;
  remaining: number | null;
  cycleEndsAt: string | null;
  reachoutLocked: boolean;
  reachoutEndsAt: string | null;
  enforcementType: string | null;
}

export interface EngineErrorEvent extends EngineEventBase {
  type: 'engine.error';
  code: string;
  message: string;
  retryable: boolean;
}

export type EngineEvent =
  | ConnectionStateEvent
  | QrUpdatedEvent
  | PairingCodeEvent
  | MessageReceivedEvent
  | MessageStatusEvent
  | AccountLimitEvent
  | EngineErrorEvent;

export interface EngineEventBatch {
  deviceId: string;
  /** Per-device monotonic counter; the receiver rejects replays. */
  eventSeq: number;
  events: EngineEvent[];
}

/* -------------------------------------------------------------------------- */
/* Realtime event envelope (Laravel -> browser)                               */
/* -------------------------------------------------------------------------- */

export interface RealtimeEnvelope<T = unknown> {
  eventId: string;
  eventType: string;
  eventVersion: number;
  tenantId: string;
  /** Per-channel monotonic sequence for gap detection. */
  seq: number;
  occurredAt: string;
  payload: T;
}

/* -------------------------------------------------------------------------- */
/* Error codes                                                                */
/* -------------------------------------------------------------------------- */

export const ERROR_CODES = [
  'VALIDATION_ERROR',
  'UNAUTHENTICATED',
  'FORBIDDEN',
  'NOT_FOUND',
  'RATE_LIMITED',
  'QUOTA_EXCEEDED',
  'IDEMPOTENCY_CONFLICT',
  'UNSUPPORTED_CAPABILITY',
  'DEVICE_NOT_CONNECTED',
  'DEPENDENCY_UNAVAILABLE',
  'INTERNAL_ERROR',
] as const;

export type ErrorCode = (typeof ERROR_CODES)[number];

export interface UnsupportedCapabilityError {
  error: 'unsupported_capability';
  capability: string;
  /** Official source id that establishes the gap (see docs/BAILEYS_LIMITATIONS.md). */
  limitationRef: string;
  message: string;
}
