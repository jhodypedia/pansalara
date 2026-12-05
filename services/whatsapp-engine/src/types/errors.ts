/**
 * Engine error taxonomy.
 *
 * Each class maps to one HTTP status and one stable `error` code in the engine's
 * response envelope, so a caller can branch on the code rather than parsing
 * prose. Nothing here is a WhatsApp limitation — those stay
 * `UnsupportedCapabilityError`, whose message names the doc entry that
 * establishes the gap.
 */

export class DeviceNotConnectedError extends Error {
  readonly deviceId: string;
  readonly status: string;

  constructor(deviceId: string, status: string) {
    super(
      `Device ${deviceId} is not connected (status: ${status}). A send requires the documented "open" connection state.`,
    );
    this.name = 'DeviceNotConnectedError';
    this.deviceId = deviceId;
    this.status = status;
  }
}

export class DeviceNotPairedError extends Error {
  readonly deviceId: string;

  constructor(deviceId: string) {
    super(
      `Device ${deviceId} has no open session. Call connect before requesting a pairing code.`,
    );
    this.name = 'DeviceNotPairedError';
    this.deviceId = deviceId;
  }
}

/** Raised when the deployment forbids real sockets (`ENGINE_LIVE_CONNECTIONS=false`). */
export class LiveConnectionsDisabledError extends Error {
  constructor() {
    super(
      'Real WhatsApp connections are disabled in this deployment (ENGINE_LIVE_CONNECTIONS=false). The engine will not open a socket.',
    );
    this.name = 'LiveConnectionsDisabledError';
  }
}

export class DeviceLimitError extends Error {
  readonly limit: number;

  constructor(limit: number) {
    super(`This engine already owns ${limit} device sessions, its configured maximum.`);
    this.name = 'DeviceLimitError';
    this.limit = limit;
  }
}

/** A second pairing request while one is pending (documented `409`, API ref §4.1). */
export class PairingConflictError extends Error {
  readonly secondsLeft: number | null;

  constructor(secondsLeft: number | null) {
    super(
      `A pairing code is already pending${secondsLeft === null ? '' : `, ${secondsLeft}s left`}. Cancel it before requesting another.`,
    );
    this.name = 'PairingConflictError';
    this.secondsLeft = secondsLeft;
  }
}

/** Too many pairing attempts (documented `rate-overlimit`, API ref §4.1). */
export class PairingRateLimitedError extends Error {
  constructor(detail: string) {
    super(`Pairing is rate limited by WhatsApp: ${detail}. Retrying immediately makes it worse.`);
    this.name = 'PairingRateLimitedError';
  }
}

/** Phone-number linking is not enabled for this account (documented `not-allowed`). */
export class PairingNotAllowedError extends Error {
  constructor(detail: string) {
    super(
      `Phone-number linking is not enabled for this account (${detail}). Use WhatsApp > Linked Devices > Link with phone number.`,
    );
    this.name = 'PairingNotAllowedError';
  }
}

/** A documented send call rejected the message. The original code is preserved. */
export class SendRejectedError extends Error {
  readonly rejectionCode: string;

  constructor(rejectionCode: string, detail: string) {
    super(`The send was rejected by the documented call (${rejectionCode}): ${detail}`);
    this.name = 'SendRejectedError';
    this.rejectionCode = rejectionCode;
  }
}

/** The engine is shutting down and is not accepting new work. */
export class EngineShuttingDownError extends Error {
  constructor() {
    super('The engine is shutting down; no new commands are accepted.');
    this.name = 'EngineShuttingDownError';
  }
}
