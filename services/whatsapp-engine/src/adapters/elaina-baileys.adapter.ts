/**
 * Elaina Baileys adapter — the ONLY module in this repository permitted to import
 * `@rexxhayanasi/elaina-baileys`.
 *
 * Documentation-only policy (enforced by CI, see scripts/check-adapter-imports.mjs):
 *  - may consult only the official published documentation
 *  - must never read, grep, or inspect package source or node_modules contents
 *  - must never invent imports, functions, events, options, or message types
 *
 * PHASE 1 STATUS: interface established, implementation deliberately absent.
 * Every method returns `UnsupportedCapabilityError` naming the exact limitation.
 * Phase 2 replaces these bodies with documented calls, one capability at a time,
 * and each is enabled only after its entry in docs/BAILEYS_API_REFERENCE.md is
 * verified. There is no placeholder that pretends to work.
 */

import type {
  EngineCapabilities,
  EngineEvent,
} from '@elena/shared-types';
import {
  UnsupportedCapabilityError,
  type AccountHealth,
  type ConnectionResult,
  type ConnectionStatus,
  type EngineConfig,
  type EngineEventListener,
  type MediaPayload,
  type MessageResult,
  type NumberCheckResult,
  type WhatsAppEngineAdapter,
} from '../types/adapter.js';

const PACKAGE_NAME = '@rexxhayanasi/elaina-baileys';

/** The pinned package version. Kept here so the capability document is truthful. */
const PACKAGE_VERSION = '1.4.7';

export class ElainaBaileysAdapter implements WhatsAppEngineAdapter {
  private config: EngineConfig | null = null;
  private listeners = new Set<EngineEventListener>();

  async initialize(config: EngineConfig): Promise<void> {
    // Phase 1: validate configuration only. No socket, no package import.
    if (!config.dataDir) {
      throw new Error('EngineConfig.dataDir is required');
    }
    if (!config.sessionKey) {
      throw new Error('EngineConfig.sessionKey is required');
    }
    this.config = config;
  }

  capabilities(): EngineCapabilities {
    return {
      packageName: PACKAGE_NAME,
      packageVersion: PACKAGE_VERSION,
      nodeVersion: process.version,
      // Every capability below is false/unavailable until Phase 2 implements and
      // verifies it against the official documentation.
      media: false,
      qrLogin: false,
      pairingCodeLogin: false,
      supportedSendTypes: [],
      unsupportedSendTypes: [
        'sticker',
        'audio',
        'contact',
        'reaction',
        'view_once_text',
        'poll',
        'album',
        'interactive',
      ],
      deliveryReceipts: false,
      readReceipts: false,
      accountHealthSignals: false,
      numberVerification: false,
      groups: false,
      channelsRead: false,
      channelsWrite: false,
      generatedAt: new Date().toISOString(),
    };
  }

  async connect(
    _deviceId: string,
    _options?: { method?: 'pairing_code' | 'qr'; phone?: string },
  ): Promise<ConnectionResult> {
    throw new UnsupportedCapabilityError(
      'connect',
      'docs/BAILEYS_API_REFERENCE.md §5 (implemented in Phase 2)',
    );
  }

  async disconnect(_deviceId: string): Promise<void> {
    throw new UnsupportedCapabilityError(
      'disconnect',
      'docs/BAILEYS_API_REFERENCE.md §2.3 (implemented in Phase 2)',
    );
  }

  async destroy(_deviceId: string): Promise<void> {
    throw new UnsupportedCapabilityError(
      'destroy',
      'docs/BAILEYS_API_REFERENCE.md §2.3 (implemented in Phase 2)',
    );
  }

  async getConnectionStatus(_deviceId: string): Promise<ConnectionStatus> {
    throw new UnsupportedCapabilityError(
      'getConnectionStatus',
      'docs/BAILEYS_API_REFERENCE.md §5 (implemented in Phase 2)',
    );
  }

  async requestPairingCode(
    _deviceId: string,
    _phone: string,
  ): Promise<{ code: string; expiresInSeconds: number }> {
    throw new UnsupportedCapabilityError(
      'pairing_code_login',
      'docs/BAILEYS_API_REFERENCE.md §4.1 (implemented in Phase 2)',
    );
  }

  async sendText(_deviceId: string, _recipient: string, _text: string): Promise<MessageResult> {
    throw new UnsupportedCapabilityError(
      'send_text',
      'docs/BAILEYS_API_REFERENCE.md §6.1 (implemented in Phase 2)',
    );
  }

  async sendMedia(_deviceId: string, _recipient: string, _media: MediaPayload): Promise<MessageResult> {
    throw new UnsupportedCapabilityError(
      'send_media',
      'docs/BAILEYS_API_REFERENCE.md §6.1 (implemented in Phase 2)',
    );
  }

  async sendLocation(
    _deviceId: string,
    _recipient: string,
    _location: { latitude: number; longitude: number; name?: string; address?: string },
  ): Promise<MessageResult> {
    throw new UnsupportedCapabilityError(
      'send_location',
      'docs/BAILEYS_API_REFERENCE.md §6.1 (implemented in Phase 2)',
    );
  }

  async checkNumbers(_deviceId: string, _numbers: string[]): Promise<NumberCheckResult[]> {
    throw new UnsupportedCapabilityError(
      'number_verification',
      'docs/BAILEYS_API_REFERENCE.md §7.4 (implemented in Phase 2)',
    );
  }

  async getAccountHealth(_deviceId: string): Promise<AccountHealth> {
    throw new UnsupportedCapabilityError(
      'account_health_signals',
      'docs/BAILEYS_API_REFERENCE.md §9 (implemented in Phase 2)',
    );
  }

  onEvent(listener: EngineEventListener): () => void {
    this.listeners.add(listener);
    return () => {
      this.listeners.delete(listener);
    };
  }

  /** Internal helper reserved for Phase 2; unused in Phase 1. */
  protected emit(event: EngineEvent): void {
    for (const listener of this.listeners) {
      listener(event);
    }
  }

  async shutdown(): Promise<void> {
    this.listeners.clear();
    this.config = null;
  }
}

/** Factory used by the composition root; a single adapter instance per process. */
export function createAdapter(): WhatsAppEngineAdapter {
  return new ElainaBaileysAdapter();
}
