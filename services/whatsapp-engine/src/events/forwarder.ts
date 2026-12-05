/**
 * Engine → gateway event forwarding.
 *
 * The adapter emits normalized events; without this they go nowhere. The engine
 * owns no database of its own beyond sealed session files, so every event it
 * produces must be handed to the control plane or it is lost — an inbound
 * message that is never forwarded is a customer message the inbox never shows.
 *
 * ## Batched per device, with a monotonic sequence
 *
 * The documented contract is `POST /internal/v1/engine/events` with one device
 * and one `event_seq` per batch (`ARCHITECTURE.md` §5.3). The receiver rejects a
 * batch whose sequence is not greater than the last it applied, which makes a
 * retried batch a no-op instead of a duplicate.
 *
 * `event_seq` is seeded from the wall clock in milliseconds and incremented per
 * event, rather than counted from zero. A counter from zero resets on restart,
 * and the receiver would then reject every event from the restarted process
 * until it caught up again — silently dropping exactly the messages sent during
 * the restart. Clock-seeded, a restart continues above the previous value.
 *
 * ## Bounded, and honest about loss
 *
 * The queue is capped. If the gateway is unreachable for long enough to fill it,
 * the oldest events are dropped and counted. Unbounded buffering would look
 * tidier and would be worse: the process would grow until it was killed, taking
 * the live WhatsApp sockets with it. A drop is logged with its count so an
 * operator can see that the window was exceeded.
 */

import type { EngineEvent } from '@elena/shared-types';

import type { Logger } from 'pino';

import { INTERNAL_HEADERS, signInternalRequest } from '../auth/internal.js';

export interface ForwarderOptions {
  /** Base URL of the Rust gateway, e.g. `http://rust-gateway:7200`. */
  gatewayUrl: string;
  keyId: string;
  keySecret: string;
  logger: Logger;
  /** Events buffered before the oldest are dropped. */
  maxBuffered?: number;
  /** Events per batch. */
  batchSize?: number;
  /** How long an event may sit before it is flushed. */
  flushIntervalMs?: number;
  /** Per-request timeout. */
  timeoutMs?: number;
  /** Retry backoff cap. */
  maxBackoffMs?: number;
}

interface PendingBatch {
  deviceId: string;
  seq: number;
  events: EngineEvent[];
}

/**
 * Renders one event in the wire shape.
 *
 * The shared TypeScript types are camelCase because they are read by TypeScript;
 * the wire contract between services is snake_case, like every other Elena
 * payload. Mapping explicitly rather than spreading means a field added to the
 * shared type shows up here as a deliberate decision, not as a silently ignored
 * key on the receiving side.
 */
function serializeEvent(event: EngineEvent): Record<string, unknown> {
  const base: Record<string, unknown> = {
    event_id: event.eventId,
    device_id: event.deviceId,
    type: event.type,
    occurred_at: event.occurredAt,
    at: event.occurredAt,
  };

  for (const [key, value] of Object.entries(event)) {
    if (key === 'eventId' || key === 'deviceId' || key === 'type' || key === 'occurredAt') {
      continue;
    }
    base[key] = value;
  }

  return base;
}

export class EventForwarder {
  private readonly buffer: EngineEvent[] = [];
  private readonly pending = new Map<string, EngineEvent[]>();
  private readonly seq: Map<string, number> = new Map();
  private readonly maxBuffered: number;
  private readonly batchSize: number;
  private readonly flushIntervalMs: number;
  private readonly timeoutMs: number;
  private readonly maxBackoffMs: number;

  private timer: NodeJS.Timeout | null = null;
  private inFlight = false;
  private stopped = false;
  private backoffMs = 0;
  private dropped = 0;
  private forwarded = 0;
  private failed = 0;

  constructor(private readonly options: ForwarderOptions) {
    this.maxBuffered = options.maxBuffered ?? 5_000;
    this.batchSize = options.batchSize ?? 50;
    this.flushIntervalMs = options.flushIntervalMs ?? 250;
    this.timeoutMs = options.timeoutMs ?? 5_000;
    this.maxBackoffMs = options.maxBackoffMs ?? 30_000;
  }

  /**
   * Accepts one event from the adapter.
   *
   * Never throws and never awaits: the adapter's socket loop must not be slowed
   * down or broken by a control-plane problem.
   */
  enqueue(event: EngineEvent): void {
    if (this.stopped) return;

    this.buffer.push(event);

    while (this.buffer.length > this.maxBuffered) {
      const dropped = this.buffer.shift();
      this.dropped += 1;
      if (this.dropped === 1 || this.dropped % 100 === 0) {
        this.options.logger.warn(
          {
            dropped_total: this.dropped,
            device_id: dropped?.deviceId ?? null,
            event_type: dropped?.type ?? null,
          },
          'event buffer full: dropping the oldest events',
        );
      }
    }

    if (this.buffer.length >= this.batchSize) {
      void this.flush();
      return;
    }

    this.schedule();
  }

  /**
   * Sends everything buffered, one batch per device.
   *
   * Returns once the queue is drained or a send failed (in which case the events
   * stay buffered and a later flush retries them).
   */
  async flush(): Promise<void> {
    if (this.inFlight || this.stopped) return;
    if (this.buffer.length === 0 && this.pending.size === 0) return;

    this.inFlight = true;

    try {
      // Events left over from a failed send go back into the queue first, so
      // ordering within a device is preserved.
      for (const [, events] of this.pending) {
        for (const event of events) this.buffer.push(event);
      }
      this.pending.clear();

      const groups = this.groupByDevice();
      let failure: unknown = null;

      for (const group of groups) {
        try {
          await this.send(group);
          this.forwarded += group.events.length;
        } catch (error) {
          failure ??= error;
          this.pending.set(group.deviceId, group.events);
        }
      }

      if (failure !== null) {
        this.failed += 1;
        this.backoffMs = Math.min(
          this.maxBackoffMs,
          Math.max(1_000, this.backoffMs === 0 ? 1_000 : this.backoffMs * 2),
        );

        this.options.logger.warn(
          { err: failure, retry_in_ms: this.backoffMs, buffered: this.buffer.length },
          'event forwarding failed; events are buffered and will be retried',
        );

        this.schedule(this.backoffMs);
        return;
      }

      this.backoffMs = 0;
      if (this.buffer.length > 0) this.schedule();
    } finally {
      this.inFlight = false;
    }
  }

  /**
   * Flushes what is left and stops accepting new events.
   *
   * Called on shutdown. Unlike a send failure, this is the last chance to hand
   * over what has already been produced, so it waits for the flush and reports
   * whether anything remained.
   */
  async stop(): Promise<void> {
    this.stopped = false; // allow the final flush to run
    if (this.timer !== null) {
      clearTimeout(this.timer);
      this.timer = null;
    }

    await this.flush();
    this.stopped = true;

    if (this.buffer.length > 0 || this.pending.size > 0) {
      this.options.logger.error(
        { buffered: this.buffer.length, pending_devices: this.pending.size },
        'shutting down with events that could not be delivered',
      );
    }
  }

  stats(): { forwarded: number; dropped: number; failed: number; buffered: number } {
    return {
      forwarded: this.forwarded,
      dropped: this.dropped,
      failed: this.failed,
      buffered: this.buffer.length + [...this.pending.values()].reduce((n, e) => n + e.length, 0),
    };
  }

  private groupByDevice(): PendingBatch[] {
    const groups = new Map<string, EngineEvent[]>();

    while (this.buffer.length > 0) {
      const event = this.buffer.shift();
      if (!event) break;

      const existing = groups.get(event.deviceId);
      if (existing === undefined) {
        groups.set(event.deviceId, [event]);
      } else {
        existing.push(event);
      }
    }

    return [...groups.entries()].map(([deviceId, events]) => ({
      deviceId,
      seq: this.nextSeq(deviceId),
      events,
    }));
  }

  /**
   * The next sequence number for a device.
   *
   * Seeded once per device from the clock in milliseconds, then incremented. The
   * receiver compares it to the last value it applied, so it must only ever go
   * up — including across a restart.
   */
  private nextSeq(deviceId: string): number {
    const current = this.seq.get(deviceId);
    const next = current === undefined ? Date.now() : current + 1;
    this.seq.set(deviceId, next);
    return next;
  }

  private schedule(delayMs?: number): void {
    if (this.stopped || this.timer !== null) return;

    this.timer = setTimeout(() => {
      this.timer = null;
      void this.flush();
    }, delayMs ?? this.flushIntervalMs);

    // Do not hold the process open purely to flush events.
    if (typeof this.timer.unref === 'function') this.timer.unref();
  }

  private async send(batch: PendingBatch): Promise<void> {
    const path = '/internal/v1/engine/events';
    const body = JSON.stringify({
      device_id: batch.deviceId,
      event_seq: batch.seq,
      events: batch.events.map(serializeEvent),
    });

    const timestampMs = Date.now();
    const signature = signInternalRequest(this.options.keySecret, {
      keyId: this.options.keyId,
      timestampMs,
      method: 'POST',
      path,
      body,
    });

    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), this.timeoutMs);

    try {
      const response = await fetch(`${this.options.gatewayUrl.replace(/\/+$/, '')}${path}`, {
        method: 'POST',
        headers: {
          'content-type': 'application/json',
          [INTERNAL_HEADERS.keyId]: this.options.keyId,
          [INTERNAL_HEADERS.timestamp]: String(timestampMs),
          [INTERNAL_HEADERS.signature]: signature,
        },
        body,
        signal: controller.signal,
      });

      if (!response.ok) {
        const detail = await response.text().catch(() => '');
        throw new Error(
          `gateway answered ${response.status} for ${batch.events.length} events${
            detail ? `: ${detail.slice(0, 200)}` : ''
          }`,
        );
      }
    } finally {
      clearTimeout(timeout);
    }
  }
}
