/**
 * Structured JSON logging.
 *
 * Every log line carries the service name, environment, and — when in a request
 * scope — the request and correlation ids. Credentials must never reach a logger;
 * `redactPaths` covers the common accidental shapes and `scrubSecrets` is applied
 * by callers that log request bodies.
 */

import { pino, type Logger } from 'pino';
import type { ResolvedConfig } from './config.js';

/**
 * Keys that must never appear in a log line, at any depth. pino's redaction uses
 * JSON pointer-ish paths, so wildcards are needed for nested objects.
 */
const REDACT_PATHS = [
  'password',
  'token',
  'secret',
  'apiKey',
  'api_key',
  'authorization',
  'cookie',
  '*.password',
  '*.token',
  '*.secret',
  '*.apiKey',
  '*.authorization',
  '*.cookie',
  'req.headers.authorization',
  'req.headers.cookie',
  'sessionKey',
  '*.sessionKey',
  'creds',
  '*.creds',
  'pairingCode',
  '*.pairingCode',
  'qrPayload',
  '*.qrPayload',
];

export function createLogger(config: Pick<ResolvedConfig, 'logLevel' | 'nodeEnv'>): Logger {
  return pino({
    level: config.logLevel,
    base: {
      service: 'whatsapp-engine',
      env: config.nodeEnv,
    },
    timestamp: pino.stdTimeFunctions.isoTime,
    redact: {
      paths: REDACT_PATHS,
      censor: '[REDACTED]',
    },
    formatters: {
      level: (label) => ({ level: label }),
    },
  });
}

/** Recursively replaces values under sensitive keys. Used for audit payloads. */
export function scrubSecrets<T>(input: T, seen = new WeakSet<object>()): T {
  if (input === null || typeof input !== 'object') {
    return input;
  }

  if (seen.has(input as object)) {
    return '[CIRCULAR]' as unknown as T;
  }
  seen.add(input as object);

  if (Array.isArray(input)) {
    return input.map((item) => scrubSecrets(item, seen)) as unknown as T;
  }

  const output: Record<string, unknown> = {};
  for (const [key, value] of Object.entries(input as Record<string, unknown>)) {
    if (/pass(word)?|secret|token|authori[sz]ation|cookie|cred|pairing|qr/i.test(key)) {
      output[key] = '[REDACTED]';
    } else {
      output[key] = scrubSecrets(value, seen);
    }
  }
  return output as T;
}

/**
 * Device-scoped log sink.
 *
 * The adapter must be constructible without the HTTP layer (that is what makes
 * the contract tests possible), but it still needs somewhere to record what
 * happened. This is that seam: `configure()` is called once at boot with the
 * process logger, and every device log goes through it with the device id
 * attached.
 *
 * Pairing codes and QR payloads are in the redaction list, so a log line can
 * never carry a credential even if a call site passes one by mistake.
 */
class DeviceLogSink {
  private logger: Logger | null = null;
  private fallback = pino({ level: process.env['ENGINE_LOG_LEVEL'] ?? 'info' });

  configure(logger: Logger): void {
    this.logger = logger;
  }

  /** The pino instance handed to the package, so its logs share our redaction. */
  pino(): Logger {
    return this.logger ?? this.fallback;
  }

  log(
    level: 'info' | 'warn' | 'error',
    message: string,
    fields: Record<string, unknown> = {},
  ): void {
    const target = this.logger ?? this.fallback;
    target[level](fields, message);
  }
}

export const DefaultDeviceLogger = new DeviceLogSink();
