/**
 * Event normalizer.
 *
 * Maps documented socket events onto the engine's closed event vocabulary
 * (`ENGINE_EVENT_TYPES` in `@elena/shared-types`). Two rules govern everything
 * here:
 *
 *  1. **Only documented payloads are read.** `messages.upsert` has a documented
 *     shape (API ref §7.1) and is fully mapped. `message-receipt.update` and
 *     `messages.update` are documented as existing but their *field shapes* are
 *     not (L4.2, L4.3, ledger O3/O4), so they produce no status event at all
 *     until an observation closes the entry. They are counted and logged, never
 *     interpreted.
 *  2. **Content is always normalized first.** `message.conversation` is
 *     `undefined` for 31 wrapper types, so it is never read directly (L3.4).
 *     The outer wrapper key is preserved for diagnostics.
 */

import type {
  EngineEvent,
  MessageReceivedEvent,
} from '@elena/shared-types';
import { randomUUID } from 'node:crypto';

import type { WaDriver, WaMessageInfo } from '../types/wa-driver.js';

/** Events the engine deliberately observes but cannot yet interpret. */
export const UNINTERPRETED_EVENTS = [
  'messages.update',
  'message-receipt.update',
  'messages.reaction',
  'messages.delete',
  'messages.media-update',
] as const;

export type UninterpretedEvent = (typeof UNINTERPRETED_EVENTS)[number];

export interface NormalizerSink {
  /** Emit one normalized event. */
  emit: (event: EngineEvent) => void;
  /** Count an event that was observed but cannot be interpreted yet. */
  countUninterpreted: (event: UninterpretedEvent, detail: Record<string, unknown>) => void;
}

export interface NormalizerContext {
  deviceId: string;
  driver: WaDriver;
  sink: NormalizerSink;
  /** Monotonic sequence for the device, shared with the outbound batch. */
  nextSeq: () => number;
  now: () => Date;
}

/**
 * Extracts text and caption from an already-normalized message content.
 *
 * Mirrors the documented reading order (API ref §7.2) exactly. `conversation`
 * is read only *after* normalization, which is the whole point.
 */
export function extractText(content: unknown): { text: string | null; caption: string | null } {
  if (typeof content !== 'object' || content === null) {
    return { text: null, caption: null };
  }

  const record = content as Record<string, unknown>;
  const conversation = typeof record['conversation'] === 'string' ? record['conversation'] : null;

  const extended = record['extendedTextMessage'] as { text?: unknown } | undefined;
  const extendedText = typeof extended?.text === 'string' ? extended.text : null;

  const image = record['imageMessage'] as { caption?: unknown } | undefined;
  const video = record['videoMessage'] as { caption?: unknown } | undefined;
  const document = record['documentMessage'] as { caption?: unknown } | undefined;

  const caption =
    (typeof image?.caption === 'string' ? image.caption : null) ??
    (typeof video?.caption === 'string' ? video.caption : null) ??
    (typeof document?.caption === 'string' ? document.caption : null);

  return {
    text: conversation ?? extendedText,
    caption,
  };
}

/** The wrapper key at the top of `message`, before normalization. */
export function outerWrapperType(message: Record<string, unknown> | null | undefined): string | null {
  if (!message) return null;
  const keys = Object.keys(message);
  return keys.length > 0 ? (keys[0] ?? null) : null;
}

/**
 * Normalizes one `messages.upsert` entry into a `message.received` event.
 *
 * Returns null for entries that carry no message body (documented: `message`
 * may be absent for protocol/placeholder entries) — those are counted, not
 * fabricated into empty events.
 */
export function normalizeInbound(
  context: NormalizerContext,
  info: WaMessageInfo,
): MessageReceivedEvent | null {
  if (!info.message) {
    context.sink.countUninterpreted('messages.media-update', {
      reason: 'upsert entry without a message body',
      id: info.key.id,
    });
    return null;
  }

  const wrapper = outerWrapperType(info.message);
  const content = context.driver.normalizeMessageContent(info.message);
  const contentType = context.driver.getContentType(content) ?? 'unknown';
  const { text, caption } = extractText(content);

  return {
    eventId: randomUUID(),
    deviceId: context.deviceId,
    type: 'message.received',
    occurredAt: context.now().toISOString(),
    remoteJid: info.key.remoteJid,
    remoteJidAlt: info.key.remoteJidAlt ?? null,
    participant: info.key.participant ?? null,
    participantAlt: info.key.participantAlt ?? null,
    fromMe: info.key.fromMe,
    engineMessageId: info.key.id,
    contentType,
    wrapperType: wrapper,
    text,
    caption,
    messageTimestamp: typeof info.messageTimestamp === 'number' ? info.messageTimestamp : 0,
    rawRef: null,
  };
}

/**
 * Handles one flushed event batch from `sock.ev.process`.
 *
 * Only keys with a documented payload are interpreted. Everything else in the
 * closed "observed but not interpreted" set is counted; truly unknown keys are
 * logged at debug and dropped — the engine's vocabulary is closed, so an
 * unknown event can never leak out as an engine event.
 */
export function processEventBatch(
  context: NormalizerContext,
  events: Record<string, unknown>,
): void {
  for (const [name, payload] of Object.entries(events)) {
    if (payload === undefined || payload === null) continue;

    switch (name) {
      case 'messages.upsert': {
        // Documented shape: { messages: [WebMessageInfo], type: 'notify' | 'append' }
        const batch = payload as { messages?: WaMessageInfo[]; type?: string };
        const type = batch.type;
        if (!Array.isArray(batch.messages)) {
          context.sink.countUninterpreted('messages.update', {
            reason: 'messages.upsert without a messages array',
          });
          continue;
        }
        // 'append' is history sync, not a live message (API ref §7.1).
        if (type !== 'notify') {
          context.sink.countUninterpreted('messages.media-update', {
            reason: `messages.upsert type=${String(type)} is not a live message`,
            count: batch.messages.length,
          });
          continue;
        }
        for (const info of batch.messages) {
          const event = normalizeInbound(context, info);
          if (event) context.sink.emit(event);
        }
        break;
      }

      // Observed, documented as existing, shape undocumented (L4.2/L4.3/O3/O4).
      // Counted so the observation ledger has data; never interpreted into a
      // status, because guessing DELIVERED from an unknown shape is exactly the
      // failure the platform forbids.
      case 'messages.update':
      case 'message-receipt.update':
      case 'messages.reaction':
      case 'messages.delete':
      case 'messages.media-update':
        context.sink.countUninterpreted(name, {
          keys: typeof payload === 'object' && payload !== null ? Object.keys(payload as object) : [],
        });
        break;

      default:
        // Everything else (chats, contacts, presence, groups, newsletters,
        // calls, mex.notification) is outside the engine's vocabulary today.
        context.sink.countUninterpreted('messages.media-update', { ignored: name });
        break;
    }
  }
}

/**
 * Extracts the documented disconnect code from `lastDisconnect`.
 *
 * Path is `lastDisconnect.error.output.statusCode` (API ref §5). Anything else
 * is `null`, and `null` is treated as "reconnectable, code unknown" — the
 * adapter never invents a meaning for an unnamed code (L1.3).
 */
export function readDisconnectCode(lastDisconnect: unknown): number | null {
  if (typeof lastDisconnect !== 'object' || lastDisconnect === null) return null;
  const error = (lastDisconnect as { error?: unknown }).error;
  if (typeof error !== 'object' || error === null) return null;
  const output = (error as { output?: unknown }).output;
  if (typeof output !== 'object' || output === null) return null;
  const statusCode = (output as { statusCode?: unknown }).statusCode;
  return typeof statusCode === 'number' ? statusCode : null;
}

/** Reads `connection` from a `connection.update` payload. */
export function readConnectionState(payload: unknown): 'open' | 'close' | 'other' {
  if (typeof payload !== 'object' || payload === null) return 'other';
  const connection = (payload as { connection?: unknown }).connection;
  if (connection === 'open') return 'open';
  if (connection === 'close') return 'close';
  // Any other value is undocumented (L2.1): reported as `other`, never mapped
  // to a status the state machine would act on.
  return 'other';
}
