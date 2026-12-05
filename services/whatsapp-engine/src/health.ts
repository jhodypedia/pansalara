/**
 * Readiness probes.
 *
 * A probe reports what it actually observed. It never returns `ok` because the
 * process is running — that would be a fake health signal.
 */

import { access, mkdir } from 'node:fs/promises';
import { constants } from 'node:fs';
import type { ResolvedConfig } from './config.js';

export interface ProbeResult {
  name: string;
  ok: boolean;
  detail: string;
}

export async function probeDataDir(dataDir: string): Promise<ProbeResult> {
  try {
    await mkdir(dataDir, { recursive: true, mode: 0o700 });
    await access(dataDir, constants.W_OK | constants.R_OK);
    return { name: 'data_dir', ok: true, detail: 'readable and writable' };
  } catch (error) {
    return {
      name: 'data_dir',
      ok: false,
      detail: error instanceof Error ? error.message : 'unavailable',
    };
  }
}

export async function probeSessionKey(config: ResolvedConfig): Promise<ProbeResult> {
  if (config.nodeEnv === 'production') {
    return {
      name: 'session_key',
      ok: config.sessionKey.length >= 32,
      detail: config.sessionKey.length >= 32 ? 'configured' : 'missing or too short',
    };
  }
  return {
    name: 'session_key',
    ok: true,
    detail: 'development mode — key material optional',
  };
}

export interface ReadinessReport {
  ready: boolean;
  checks: ProbeResult[];
}

export async function readiness(config: ResolvedConfig): Promise<ReadinessReport> {
  const checks = await Promise.all([probeDataDir(config.dataDir), probeSessionKey(config)]);
  return {
    ready: checks.every((check) => check.ok),
    checks,
  };
}
