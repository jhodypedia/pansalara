import { describe, expect, it } from 'vitest';
import { ConfigError, resolveConfig } from '../src/config.js';

const base = {
  NODE_ENV: 'test' as const,
  ENGINE_DATA_DIR: '/tmp/elena-test-engine',
};

describe('resolveConfig', () => {
  it('applies documented defaults when optional values are absent', () => {
    const config = resolveConfig(base);

    expect(config.port).toBe(7100);
    expect(config.host).toBe('0.0.0.0');
    expect(config.logLevel).toBe('info');
    expect(config.maxDevices).toBe(50);
    expect(config.liveConnections).toBe(false);
    expect(config.dataDir).toBe('/tmp/elena-test-engine');
  });

  it('parses explicit values and coerces numeric strings', () => {
    const config = resolveConfig({
      ...base,
      ENGINE_PORT: '7199',
      ENGINE_MAX_DEVICES: '7',
      ENGINE_LOG_LEVEL: 'debug',
      ENGINE_LIVE_CONNECTIONS: 'true',
    });

    expect(config.port).toBe(7199);
    expect(config.maxDevices).toBe(7);
    expect(config.logLevel).toBe('debug');
    expect(config.liveConnections).toBe(true);
  });

  it('rejects an invalid enum value instead of silently falling back', () => {
    expect(() => resolveConfig({ ...base, ENGINE_LOG_LEVEL: 'verbose' })).toThrow(ConfigError);
  });

  it('rejects a non-numeric port', () => {
    expect(() => resolveConfig({ ...base, ENGINE_PORT: 'eighty' })).toThrow(ConfigError);
  });

  it('requires session key material in production', () => {
    expect(() =>
      resolveConfig({ ...base, NODE_ENV: 'production', ENGINE_INTERNAL_KEY_SECRET: 'real-secret-value' }),
    ).toThrow(/ENGINE_SESSION_KEY/);
  });

  it('requires a non-default internal secret in production', () => {
    expect(() =>
      resolveConfig({ ...base, NODE_ENV: 'production', ENGINE_SESSION_KEY: 'x'.repeat(40) }),
    ).toThrow(/ENGINE_INTERNAL_KEY_SECRET/);
  });

  it('accepts a production configuration that sets both secrets', () => {
    const config = resolveConfig({
      ...base,
      NODE_ENV: 'production',
      ENGINE_SESSION_KEY: 'k'.repeat(44),
      ENGINE_INTERNAL_KEY_SECRET: 'a-real-secret-value',
    });

    expect(config.nodeEnv).toBe('production');
    expect(config.sessionKey).toHaveLength(44);
  });
});
