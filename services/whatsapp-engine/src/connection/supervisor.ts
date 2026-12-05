/**
 * Connection supervisor.
 *
 * The package does not reconnect on its own: the documented example calls
 * `startSock()` again from the `connection.update` handler (API ref §5, L2.2).
 * Reconnection is therefore this module's job, and the policy is deliberately
 * conservative:
 *
 *  - exponential backoff with full jitter, so a WhatsApp-side outage does not
 *    become a synchronised reconnect storm from every device at once
 *  - a maximum number of consecutive failures, after which the device enters
 *    `ERROR` and needs operator action instead of retrying forever
 *  - a circuit breaker: once open, no reconnect is attempted until a cooldown
 *    elapses, so a permanently broken session does not spin
 *
 * The state machine is the shared contract in `@elena/shared-types`; every
 * transition is validated against `DEVICE_STATUS_TRANSITIONS` so an illegal
 * edge is a programming error, not a silently accepted state.
 */

import {
  DEVICE_STATUS_TRANSITIONS,
  type DeviceStatus,
} from '@elena/shared-types';

export interface BackoffPolicy {
  /** Delay before the first retry. */
  baseDelayMs: number;
  /** Ceiling for a single delay. */
  maxDelayMs: number;
  /** Multiplier applied per consecutive failure. */
  factor: number;
  /** Consecutive failures before the circuit opens. */
  maxConsecutiveFailures: number;
  /** How long the circuit stays open before one probe attempt is allowed. */
  circuitCooldownMs: number;
}

export const DEFAULT_BACKOFF: BackoffPolicy = {
  baseDelayMs: 1_000,
  maxDelayMs: 60_000,
  factor: 2,
  maxConsecutiveFailures: 8,
  circuitCooldownMs: 5 * 60_000,
};

/**
 * The delay before attempt number `attempt` (1-based).
 *
 * Full jitter: a uniform sample in `[0, exponential]`. With many devices this
 * spreads reconnects over the whole window instead of bunching them at the
 * delay boundary.
 */
export function backoffDelay(
  attempt: number,
  policy: BackoffPolicy = DEFAULT_BACKOFF,
  random: () => number = Math.random,
): number {
  const exponent = Math.max(0, attempt - 1);
  const raw = policy.baseDelayMs * Math.pow(policy.factor, exponent);
  const capped = Math.min(raw, policy.maxDelayMs);
  return Math.floor(random() * capped);
}

/** Raised when a transition is not in the shared state machine. */
export class IllegalTransitionError extends Error {
  constructor(from: DeviceStatus, to: DeviceStatus) {
    super(`Illegal device transition ${from} -> ${to}`);
    this.name = 'IllegalTransitionError';
  }
}

export function canTransition(from: DeviceStatus, to: DeviceStatus): boolean {
  if (from === to) return true;
  return DEVICE_STATUS_TRANSITIONS[from].includes(to);
}

export function assertTransition(from: DeviceStatus, to: DeviceStatus): void {
  if (!canTransition(from, to)) {
    throw new IllegalTransitionError(from, to);
  }
}

/** What the supervisor asks the adapter to do; injected so it stays testable. */
export interface SupervisorHooks {
  /** Open the socket for this device. Must be idempotent-safe: never two sockets. */
  open: () => Promise<void>;
  /** Stop the socket without unlinking (documented `end()`). */
  close: () => Promise<void>;
  /** The current status, as the adapter last observed it. */
  status: () => DeviceStatus;
  /** Record a transition (the adapter owns the persisted status). */
  transition: (to: DeviceStatus, detail?: { statusCode?: number | null; reason?: string | null }) => void;
  /** A structured log sink. */
  log: (level: 'info' | 'warn' | 'error', message: string, fields?: Record<string, unknown>) => void;
}

export interface SupervisorSnapshot {
  status: DeviceStatus;
  consecutiveFailures: number;
  circuitOpen: boolean;
  nextAttemptAt: number | null;
}

/**
 * Owns the reconnect loop for one device.
 *
 * `onClosed` is called by the adapter when it observes the documented
 * `connection === 'close'`; the supervisor decides whether that is a retry, a
 * logout, or a hard stop, and never guesses at a status code's meaning beyond
 * the one code the documentation names.
 */
export class ConnectionSupervisor {
  private hooks: SupervisorHooks;
  private policy: BackoffPolicy;
  private loggedOutCode: number | undefined;
  private random: () => number;

  private consecutiveFailures = 0;
  private timer: NodeJS.Timeout | null = null;
  private circuitOpenUntil: number | null = null;
  private stopped = false;

  constructor(
    hooks: SupervisorHooks,
    loggedOutCode: number | undefined,
    policy: BackoffPolicy = DEFAULT_BACKOFF,
    random: () => number = Math.random,
  ) {
    this.hooks = hooks;
    this.loggedOutCode = loggedOutCode;
    this.policy = policy;
    this.random = random;
  }

  snapshot(now: number = Date.now()): SupervisorSnapshot {
    return {
      status: this.hooks.status(),
      consecutiveFailures: this.consecutiveFailures,
      circuitOpen: this.circuitOpenUntil !== null && this.circuitOpenUntil > now,
      nextAttemptAt: this.circuitOpenUntil,
    };
  }

  /** Called once after a successful `open()`; clears the failure counters. */
  markOpened(): void {
    this.consecutiveFailures = 0;
    this.circuitOpenUntil = null;
  }

  /**
   * Called when the socket reported `connection === 'close'`.
   *
   * Returns the action taken so the caller (and the tests) can assert on it
   * rather than inferring from side effects.
   */
  async handleClosed(
    statusCode: number | null,
    reason: string | null,
  ): Promise<'retry' | 'logged_out' | 'circuit_open' | 'gave_up' | 'stopped'> {
    if (this.stopped) return 'stopped';

    // The only status code the documentation names (API ref §4.3).
    if (this.loggedOutCode !== undefined && statusCode === this.loggedOutCode) {
      this.hooks.log('warn', 'session logged out; reconnect is pointless', {
        status_code: statusCode,
      });
      this.hooks.transition('LOGGED_OUT', { statusCode, reason });
      return 'logged_out';
    }

    this.consecutiveFailures += 1;

    if (this.consecutiveFailures >= this.policy.maxConsecutiveFailures) {
      this.circuitOpenUntil = Date.now() + this.policy.circuitCooldownMs;
      this.hooks.log('error', 'circuit breaker open after repeated failures', {
        consecutive_failures: this.consecutiveFailures,
        status_code: statusCode,
        cooldown_ms: this.policy.circuitCooldownMs,
      });
      this.hooks.transition('ERROR', { statusCode, reason });
      return this.scheduleProbe() ? 'circuit_open' : 'gave_up';
    }

    this.hooks.transition('RECONNECTING', { statusCode, reason });
    const delay = backoffDelay(this.consecutiveFailures, this.policy, this.random);

    this.hooks.log('info', 'scheduling reconnect', {
      attempt: this.consecutiveFailures,
      delay_ms: delay,
      status_code: statusCode,
    });

    this.schedule(delay);
    return 'retry';
  }

  /**
   * After the cooldown, exactly one probe attempt is allowed. If it fails, the
   * circuit opens again. This is what stops a permanently broken device from
   * reconnecting forever without also locking it out permanently.
   */
  private scheduleProbe(): boolean {
    if (this.stopped) return false;
    this.schedule(this.policy.circuitCooldownMs, () => {
      this.consecutiveFailures = 0;
      this.circuitOpenUntil = null;
      this.hooks.log('info', 'circuit cooldown elapsed; probing once');
    });
    return true;
  }

  private schedule(delayMs: number, before?: () => void): void {
    if (this.timer) clearTimeout(this.timer);
    this.timer = setTimeout(() => {
      this.timer = null;
      if (this.stopped) return;
      before?.();
      void this.attempt();
    }, delayMs);
    this.timer.unref?.();
  }

  private async attempt(): Promise<void> {
    if (this.stopped) return;
    try {
      this.hooks.transition('INITIALIZING');
      await this.hooks.open();
    } catch (error) {
      this.hooks.log('error', 'reconnect attempt failed', {
        error: error instanceof Error ? error.message : String(error),
        attempt: this.consecutiveFailures,
      });
      // Reuse the same policy: a failed open is a failed attempt.
      await this.handleClosed(null, error instanceof Error ? error.message : 'open failed');
    }
  }

  /** Stops the loop. Does not close the socket; the adapter drains first. */
  stop(): void {
    this.stopped = true;
    if (this.timer) {
      clearTimeout(this.timer);
      this.timer = null;
    }
  }
}
