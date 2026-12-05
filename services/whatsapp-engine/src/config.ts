/**
 * Engine configuration, resolved once at process start.
 *
 * Every value has an explicit default and is validated here rather than at the
 * point of use, so a misconfigured deployment fails loudly at boot instead of
 * halfway through a campaign.
 */

import { randomBytes } from 'node:crypto';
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
   * Required in production; a development placeholder is generated elsewhere.
   */
  ENGINE_SESSION_KEY: z.string().default(''),
  ENGINE_MAX_DEVICES: z.coerce.number().int().positive().default(50),
  /** Internal HMAC auth between Rust and the engine. */
  ENGINE_INTERNAL_KEY_ID: z.string().default('dev'),
  ENGINE_INTERNAL_KEY_SECRET: z.string().default('dev-secret'),
  /**
   * When false the engine refuses to open real WhatsApp sockets. Always false
   * in CI and in the test suite; the adapter surfaces this in its capabilities.
   */
  ENGINE_LIVE_CONNECTIONS: z
    .enum(['true', 'false'])
    .default('false')
    .transform((value) => value === 'true'),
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
  }

  // Outside production a missing key is tolerated, but downstream code still
  // needs material: generate a per-process development key. It is intentionally
  // ephemeral — restarts re-key, and production refuses to start without a real one.
  const sessionKey =
    value.ENGINE_SESSION_KEY.length > 0
      ? value.ENGINE_SESSION_KEY
      : randomBytes(32).toString('hex');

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
  };
}
