/**
 * Per-device ownership lease.
 *
 * Two engine workers must never open a socket on the same auth state: the
 * documentation says nothing about concurrent sockets on one auth state being
 * safe, and the limitation is recorded as L2.5. The platform therefore makes it
 * structurally impossible with a Redis lease.
 *
 * Semantics:
 *  - `acquire` returns a token only when the device is unowned or the previous
 *    owner's lease has expired.
 *  - `renew` extends an owned lease; a lost lease makes the owner stop.
 *  - `release` drops the lease early (clean disconnect).
 *
 * A lease that has expired is treated as vacated. That is the right failure
 * mode: a crashed worker must not lock a device out forever, and the cost of
 * being wrong is a brief window in which two workers could both try to open —
 * which the adapter then treats as an error state, never as a silent takeover.
 */

import { randomUUID } from 'node:crypto';

export interface DeviceLease {
  /** Opaque owner token; compare before trusting any lease result. */
  readonly token: string;
  /** The key this lease belongs to. */
  readonly key: string;
  /** When the lease stops being valid, epoch milliseconds. */
  readonly expiresAt: number;
}

export interface LeaseStore {
  /** Returns true when the caller now owns the key. */
  acquire(key: string, token: string, ttlMs: number): Promise<boolean>;
  /** Returns true when the caller still owns the key and the TTL was extended. */
  renew(key: string, token: string, ttlMs: number): Promise<boolean>;
  /** Returns true when the caller owned the key and it was dropped. */
  release(key: string, token: string): Promise<boolean>;
  /** Current owner token, for diagnostics; null when unowned. */
  owner(key: string): Promise<string | null>;
}

/**
 * Single-process store.
 *
 * Used by the test suite and by a deployment that runs exactly one engine
 * replica. It is honest about what it is: it protects against concurrent
 * connections *within* a process, not across processes.
 */
export class MemoryLeaseStore implements LeaseStore {
  private leases = new Map<string, { token: string; expiresAt: number }>();
  private now: () => number;

  constructor(now: () => number = Date.now) {
    this.now = now;
  }

  async acquire(key: string, token: string, ttlMs: number): Promise<boolean> {
    const existing = this.leases.get(key);
    if (existing && existing.expiresAt > this.now() && existing.token !== token) {
      return false;
    }
    this.leases.set(key, { token, expiresAt: this.now() + ttlMs });
    return true;
  }

  async renew(key: string, token: string, ttlMs: number): Promise<boolean> {
    const existing = this.leases.get(key);
    if (!existing || existing.token !== token || existing.expiresAt <= this.now()) {
      return false;
    }
    existing.expiresAt = this.now() + ttlMs;
    return true;
  }

  async release(key: string, token: string): Promise<boolean> {
    const existing = this.leases.get(key);
    if (!existing || existing.token !== token) {
      return false;
    }
    this.leases.delete(key);
    return true;
  }

  async owner(key: string): Promise<string | null> {
    const existing = this.leases.get(key);
    if (!existing || existing.expiresAt <= this.now()) {
      return null;
    }
    return existing.token;
  }
}

/** The subset of a node-redis client this module needs. */
export interface RedisLike {
  set(
    key: string,
    value: string,
    options: { PX: number; NX?: boolean; XX?: boolean },
  ): Promise<string | null>;
  eval(
    script: string,
    options: { keys: string[]; arguments: string[] },
  ): Promise<unknown>;
  get(key: string): Promise<string | null>;
}

/**
 * Redis-backed store, correct across processes.
 *
 * `SET NX PX` is the atomic acquire. Renew and release are compare-and-delete
 * scripts, because a plain `DEL` could drop a lease that another worker has
 * already re-acquired after ours expired.
 */
export class RedisLeaseStore implements LeaseStore {
  private client: RedisLike;
  private prefix: string;

  constructor(client: RedisLike, prefix = 'engine:device:') {
    this.client = client;
    this.prefix = prefix;
  }

  private key(name: string): string {
    return `${this.prefix}${name}`;
  }

  async acquire(key: string, token: string, ttlMs: number): Promise<boolean> {
    const result = await this.client.set(this.key(key), token, { PX: ttlMs, NX: true });
    return result === 'OK';
  }

  async renew(key: string, token: string, ttlMs: number): Promise<boolean> {
    const result = await this.client.eval(
      `if redis.call('GET', KEYS[1]) == ARGV[1] then
         return redis.call('PEXPIRE', KEYS[1], ARGV[2])
       else
         return 0
       end`,
      { keys: [this.key(key)], arguments: [token, String(ttlMs)] },
    );
    return result === 1 || result === '1';
  }

  async release(key: string, token: string): Promise<boolean> {
    const result = await this.client.eval(
      `if redis.call('GET', KEYS[1]) == ARGV[1] then
         return redis.call('DEL', KEYS[1])
       else
         return 0
       end`,
      { keys: [this.key(key)], arguments: [token] },
    );
    return result === 1 || result === '1';
  }

  async owner(key: string): Promise<string | null> {
    return this.client.get(this.key(key));
  }
}

export interface LeaseOptions {
  /** How long an acquired lease is valid before it must be renewed. */
  ttlMs: number;
  /** How often a held lease is renewed; must be comfortably under ttlMs. */
  renewIntervalMs: number;
}

export const DEFAULT_LEASE_OPTIONS: LeaseOptions = {
  ttlMs: 30_000,
  renewIntervalMs: 10_000,
};

/**
 * Owns one lease for the lifetime of a device session.
 *
 * `start()` acquires and begins renewing. `stop()` releases. A renewal failure
 * invokes the `onLost` callback exactly once: the caller must then treat the
 * device as no longer owned, drain, and stop. It never silently continues.
 */
export class DeviceLeaseHandle {
  private store: LeaseStore;
  private key: string;
  private token: string;
  private options: LeaseOptions;
  private timer: NodeJS.Timeout | null = null;
  private lost = false;
  private onLost: (() => void) | null = null;

  constructor(store: LeaseStore, deviceId: string, options: LeaseOptions = DEFAULT_LEASE_OPTIONS) {
    this.store = store;
    this.key = `device:${deviceId}`;
    this.token = randomUUID();
    this.options = options;
  }

  get leaseToken(): string {
    return this.token;
  }

  get isLost(): boolean {
    return this.lost;
  }

  /** Throws when another owner holds the device. */
  async start(onLost?: () => void): Promise<void> {
    this.onLost = onLost ?? null;

    const acquired = await this.store.acquire(this.key, this.token, this.options.ttlMs);
    if (!acquired) {
      const owner = await this.store.owner(this.key);
      throw new DeviceLeaseConflictError(this.key, owner);
    }

    this.timer = setInterval(() => {
      void this.renewOnce();
    }, this.options.renewIntervalMs);
    // Renewal must not keep the process alive on its own.
    this.timer.unref?.();
  }

  private async renewOnce(): Promise<void> {
    if (this.lost) return;

    try {
      const renewed = await this.store.renew(this.key, this.token, this.options.ttlMs);
      if (!renewed) {
        this.markLost();
      }
    } catch {
      // A transient Redis error is not proof of loss: the lease is still valid
      // until its TTL expires, so the next tick gets another chance.
    }
  }

  private markLost(): void {
    if (this.lost) return;
    this.lost = true;
    if (this.timer) {
      clearInterval(this.timer);
      this.timer = null;
    }
    this.onLost?.();
  }

  async stop(): Promise<void> {
    if (this.timer) {
      clearInterval(this.timer);
      this.timer = null;
    }
    if (!this.lost) {
      await this.store.release(this.key, this.token);
    }
  }
}

export class DeviceLeaseConflictError extends Error {
  readonly key: string;
  readonly currentOwner: string | null;

  constructor(key: string, currentOwner: string | null) {
    super(
      `Device ${key} is owned by another engine worker (${
        currentOwner ? currentOwner.slice(0, 8) : 'unknown'
      }). Refusing to open a second socket on the same auth state.`,
    );
    this.name = 'DeviceLeaseConflictError';
    this.key = key;
    this.currentOwner = currentOwner;
  }
}
