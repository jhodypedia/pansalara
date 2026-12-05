import { mkdtempSync, readFileSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { ConfigError, resolveConfig } from '../src/config.js';

// Each test gets its own data dir: resolving a config in development mode
// writes a session key there, so a shared path would leak state between tests.
let dataDir: string;

beforeEach(() => {
  dataDir = mkdtempSync(join(tmpdir(), 'elena-config-'));
});

afterEach(() => {
  rmSync(dataDir, { recursive: true, force: true });
});

const base = () => ({
  NODE_ENV: 'test' as const,
  ENGINE_DATA_DIR: dataDir,
});

describe('resolveConfig', () => {
  it('applies documented defaults when optional values are absent', () => {
    const config = resolveConfig(base());

    expect(config.port).toBe(7100);
    expect(config.host).toBe('0.0.0.0');
    expect(config.logLevel).toBe('info');
    expect(config.maxDevices).toBe(50);
    expect(config.liveConnections).toBe(false);
    expect(config.dataDir).toBe(dataDir);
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
    expect(() => resolveConfig({ ...base(), ENGINE_LOG_LEVEL: 'verbose' })).toThrow(ConfigError);
  });

  it('rejects a non-numeric port', () => {
    expect(() => resolveConfig({ ...base(), ENGINE_PORT: 'eighty' })).toThrow(ConfigError);
  });

  it('requires session key material in production', () => {
    expect(() =>
      resolveConfig({ ...base(), NODE_ENV: 'production', ENGINE_INTERNAL_KEY_SECRET: 'real-secret-value' }),
    ).toThrow(/ENGINE_SESSION_KEY/);
  });

  it('requires a non-default internal secret in production', () => {
    expect(() =>
      resolveConfig({ ...base(), NODE_ENV: 'production', ENGINE_SESSION_KEY: 'x'.repeat(40) }),
    ).toThrow(/ENGINE_INTERNAL_KEY_SECRET/);
  });

  it('persists the development session key so sealed sessions survive a restart', () => {
    const first = resolveConfig(base());
    const second = resolveConfig(base());

    // A per-process random key would make every sealed session unopenable after
    // a restart, which is indistinguishable from a logged-out device.
    expect(second.sessionKey).toBe(first.sessionKey);

    const keyPath = join(dataDir, '.session-key');
    expect(readFileSync(keyPath, 'utf8').trim()).toBe(first.sessionKey);

    // The key file is owner-only: it decrypts every session on the volume.
    expect(statSync(keyPath).mode & 0o777).toBe(0o600);
  });

  it('rejects a lease renewal interval that is not below the TTL', () => {
    expect(() =>
      resolveConfig({ ...base(), ENGINE_LEASE_TTL_MS: '10000', ENGINE_LEASE_RENEW_MS: '10000' }),
    ).toThrow(/ENGINE_LEASE_RENEW_MS/);
  });

  it('accepts a production configuration that sets both secrets', () => {
    const config = resolveConfig({
      ...base,
      NODE_ENV: 'production',
      ENGINE_SESSION_KEY: 'k'.repeat(44),
      ENGINE_INTERNAL_KEY_SECRET: 'a-real-secret-value',
      ENGINE_GATEWAY_URL: 'http://rust-gateway:7200',
      ENGINE_GATEWAY_KEY_SECRET: 'a-real-gateway-secret',
    });

    expect(config.nodeEnv).toBe('production');
    expect(config.sessionKey).toHaveLength(44);
    expect(config.gatewayUrl).toBe('http://rust-gateway:7200');
  });

  it('refuses to start in production without a gateway to forward events to', () => {
    // The engine produces events and keeps no database. Without a gateway they
    // are produced and discarded, so an inbound message would never reach an
    // inbox — a failure that looks like "WhatsApp is quiet" rather than a
    // misconfiguration, which is why it is a hard start-up error.
    expect(() =>
      resolveConfig({
        ...base,
        NODE_ENV: 'production',
        ENGINE_SESSION_KEY: 'k'.repeat(44),
        ENGINE_INTERNAL_KEY_SECRET: 'a-real-secret-value',
        ENGINE_GATEWAY_KEY_SECRET: 'a-real-gateway-secret',
      }),
    ).toThrow(/ENGINE_GATEWAY_URL/);
  });

  it('refuses the development gateway secret in production', () => {
    expect(() =>
      resolveConfig({
        ...base,
        NODE_ENV: 'production',
        ENGINE_SESSION_KEY: 'k'.repeat(44),
        ENGINE_INTERNAL_KEY_SECRET: 'a-real-secret-value',
        ENGINE_GATEWAY_URL: 'http://rust-gateway:7200',
      }),
    ).toThrow(/ENGINE_GATEWAY_KEY_SECRET/);
  });

  it('leaves forwarding disabled when no gateway is configured outside production', () => {
    const config = resolveConfig(base());

    expect(config.gatewayUrl).toBe('');
  });
});
