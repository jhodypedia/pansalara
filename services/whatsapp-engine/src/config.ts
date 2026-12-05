/**
 * Engine configuration, resolved once at process start.
 *
 * Every value has an explicit default and is validated here rather than at the
 * point of use, so a misconfigured deployment fails loudly at boot instead of
 * halfway through a campaign.
 */

import { randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { z } from 'zod';

const envSchema = z.object({
  NODE_ENV: z.enum(['development', 'test', 'production']).default('development'),
  ENGINE_HOST: z.string().default('0.0.0.0'),
  ENGINE_PORT: z.coerce.number().int().positive().default(7100),
  ENGINE_LOG_LEVEL: z
    .enum(['fatal', 'error', 'warn', 'info', 'debug', 'trace', 'silent'])
    .default('info'),
  ENGINE_DATA_DIR: z.string().default('/var/lib/elena/engine'),
  /**
   * Hex-encoded key material for at-rest session encryption. Never logged.
   * Required in production; in development a stable key is persisted in the
   * data directory instead (see `resolveSessionKey`).
   */
  ENGINE_SESSION_KEY: z.string().default(''),
  ENGINE_MAX_DEVICES: z.coerce.number().int().positive().default(50),
  /** Internal HMAC auth between Rust and the engine. */
  ENGINE_INTERNAL_KEY_ID: z.string().default('dev'),
  ENGINE_INTERNAL_KEY_SECRET: z.string().default('dev-secret'),
  /**
   * Redis for the per-device ownership lease. Empty means single-process mode,
   * which is only correct when exactly one engine replica runs.
   */
  ENGINE_REDIS_URL: z.string().default(''),
  /** Device lease lifetime and renewal cadence, in milliseconds. */
  ENGINE_LEASE_TTL_MS: z.coerce.number().int().positive().default(30_000),
  ENGINE_LEASE_RENEW_MS: z.coerce.number().int().positive().default(10_000),
  /**
   * When false the engine refuses to open real WhatsApp sockets. Always false
   * in CI and in the test suite; the adapter surfaces this in its capabilities.
   */
  ENGINE_LIVE_CONNECTIONS: z
    .enum(['true', 'false'])
    .default('false')
    .transform((value) => value === 'true'),
  /**
   * Where normalized events are forwarded. Empty disables forwarding, which is
   * only correct for a standalone engine (a test, or a manual socket session);
   * a deployment without it produces events nobody ever receives.
   */
  ENGINE_GATEWAY_URL: z.string().default(''),
  /**
   * The gateway expects the same HMAC scheme the engine verifies, and the shared
   * registry it names. Defaulted to the same development key so a local stack
   * works without configuration.
   */
  ENGINE_GATEWAY_KEY_ID: z.string().default('dev'),
  ENGINE_GATEWAY_KEY_SECRET: z.string().default('dev-secret'),
});

export type EngineEnv = z.infer<typeof envSchema>;

export interface ResolvedConfig {
  nodeEnv: EngineEnv['NODE_ENV'];
  host: string;
  port: number;
  logLevel: EngineEnv['ENGINE_LOG_LEVEL'];
  dataDir: string;
  sessionKey: string;
  maxDevices: number;
  internalKeyId: string;
  internalKeySecret: string;
  liveConnections: boolean;
  redisUrl: string;
  leaseTtlMs: number;
  leaseRenewMs: number;
  gatewayUrl: string;
  gatewayKeyId: string;
  gatewayKeySecret: string;
}

export class ConfigError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'ConfigError';
  }
}

export function resolveConfig(env: NodeJS.ProcessEnv = process.env): ResolvedConfig {
  const parsed = envSchema.safeParse(env);

  if (!parsed.success) {
    const detail = parsed.error.issues
      .map((issue) => `${issue.path.join('.') || '(root)'}: ${issue.message}`)
      .join('; ');
    throw new ConfigError(`Invalid engine configuration: ${detail}`);
  }

  const value = parsed.data;

  if (value.NODE_ENV === 'production') {
    if (value.ENGINE_SESSION_KEY.length < 32) {
      throw new ConfigError(
        'ENGINE_SESSION_KEY must be set to at least 32 characters in production (session material is encrypted with it).',
      );
    }
    if (value.ENGINE_INTERNAL_KEY_SECRET === 'dev-secret') {
      throw new ConfigError('ENGINE_INTERNAL_KEY_SECRET must not be the development default in production.');
    }
    if (value.ENGINE_GATEWAY_URL.length === 0) {
      throw new ConfigError(
        'ENGINE_GATEWAY_URL must be set in production: the engine produces events, and without a gateway to forward them to they are lost.',
      );
    }
    if (value.ENGINE_GATEWAY_KEY_SECRET === 'dev-secret') {
      throw new ConfigError('ENGINE_GATEWAY_KEY_SECRET must not be the development default in production.');
    }
  }

  // Outside production a missing key is tolerated, but downstream code still
  // needs material. It must be *stable*: a per-process random key would make
  // every sealed session unopenable after a restart. In development the key is
  // read from (or created in) the data directory, which is already the
  // engine's private volume. Production refuses to start without a real one.
  const sessionKey =
    value.ENGINE_SESSION_KEY.length > 0
      ? value.ENGINE_SESSION_KEY
      : resolveDevelopmentSessionKey(value.ENGINE_DATA_DIR);

  if (value.ENGINE_LEASE_RENEW_MS >= value.ENGINE_LEASE_TTL_MS) {
    throw new ConfigError(
      'ENGINE_LEASE_RENEW_MS must be comfortably below ENGINE_LEASE_TTL_MS, otherwise a lease can expire between renewals.',
    );
  }

  return {
    nodeEnv: value.NODE_ENV,
    host: value.ENGINE_HOST,
    port: value.ENGINE_PORT,
    logLevel: value.ENGINE_LOG_LEVEL,
    dataDir: value.ENGINE_DATA_DIR,
    sessionKey,
    maxDevices: value.ENGINE_MAX_DEVICES,
    internalKeyId: value.ENGINE_INTERNAL_KEY_ID,
    internalKeySecret: value.ENGINE_INTERNAL_KEY_SECRET,
    liveConnections: value.ENGINE_LIVE_CONNECTIONS,
    redisUrl: value.ENGINE_REDIS_URL,
    leaseTtlMs: value.ENGINE_LEASE_TTL_MS,
    leaseRenewMs: value.ENGINE_LEASE_RENEW_MS,
    gatewayUrl: value.ENGINE_GATEWAY_URL,
    gatewayKeyId: value.ENGINE_GATEWAY_KEY_ID,
    gatewayKeySecret: value.ENGINE_GATEWAY_KEY_SECRET,
  };
}

/**
 * Reads (or creates) the development session key in the data directory.
 *
 * Persisting it is the point: a random per-process key would silently make
 * every sealed session unrecoverable after a restart, which looks like a
 * logged-out device rather than a configuration mistake.
 */
function resolveDevelopmentSessionKey(dataDir: string): string {
  const keyPath = join(dataDir, '.session-key');
  try {
    const existing = readFileSync(keyPath, 'utf8').trim();
    if (existing.length >= 32) return existing;
  } catch {
    // Absent or unreadable: create it below.
  }

  const generated = randomBytes(32).toString('hex');
  try {
    mkdirSync(dataDir, { recursive: true, mode: 0o700 });
    writeFileSync(keyPath, generated, { mode: 0o600 });
  } catch {
    // A read-only data dir will fail the readiness probe anyway; keep the key
    // in memory for this process rather than refusing to boot.
  }
  return generated;
}
