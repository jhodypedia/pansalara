/**
 * Bounded outgoing-message journal.
 *
 * `getMessage` exists so the socket can answer a resend request from the peer
 * (API ref §2.1: "without it, a recipient asking for a message to be resent
 * gets nothing"). The documented in-memory store (`makeInMemoryStore`) grows
 * without bound and is explicitly not used (L8.7), so the engine keeps its own
 * journal with a hard cap.
 *
 * The journal stores what the socket already returned, verbatim, keyed by
 * message id. It is a cache of our own sends, not a message store: nothing here
 * is persisted, nothing is exposed over HTTP, and it is lost on restart — which
 * is exactly the documented trade-off of a bounded in-process cache.
 */

import type { WaMessageKey } from '../types/wa-driver.js';

export interface JournalEntry {
  key: WaMessageKey;
  message: Record<string, unknown>;
}

export class MessageJournal {
  private entries = new Map<string, JournalEntry>();
  private readonly capacity: number;

  constructor(capacity = 512) {
    this.capacity = Math.max(1, capacity);
  }

  private id(key: WaMessageKey): string {
    return `${key.remoteJid}|${key.fromMe ? '1' : '0'}|${key.id}`;
  }

  record(key: WaMessageKey, message: Record<string, unknown> | null | undefined): void {
    if (!message) return;

    const id = this.id(key);
    // Delete first so a re-record moves the entry to the newest position:
    // Map preserves insertion order, so eviction below is least-recently-added.
    this.entries.delete(id);
    this.entries.set(id, { key, message });

    while (this.entries.size > this.capacity) {
      const oldest = this.entries.keys().next();
      if (oldest.done) break;
      this.entries.delete(oldest.value);
    }
  }

  lookup(key: WaMessageKey): Record<string, unknown> | undefined {
    return this.entries.get(this.id(key))?.message;
  }

  get size(): number {
    return this.entries.size;
  }

  clear(): void {
    this.entries.clear();
  }
}
