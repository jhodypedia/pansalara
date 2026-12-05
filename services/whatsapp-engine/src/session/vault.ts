/**
 * Per-device session vault.
 *
 * WhatsApp auth state is a full account credential: leaking it lets someone use
 * the account (L1.5). It is therefore encrypted at rest with a key derived from
 * `ENGINE_SESSION_KEY`, which never leaves the engine process.
 *
 * What is and is not encrypted, stated precisely:
 *
 *  - A **stopped** device has no plaintext session file: `session.db` is sealed
 *    into `session.db.enc` (AES-256-GCM) and the plaintext removed.
 *  - A **connected** device necessarily has an open SQLite file, because the
 *    documented store owns its own file handle. While that device is connected
 *    the file is plaintext inside a `0700` directory. This is a real limit of
 *    the documented store surface, recorded in
 *    `docs/BAILEYS_LIMITATIONS.md` L1.6, not hidden behind a claim of
 *    application-level encryption everywhere.
 *
 * The seal is authenticated (GCM), so a truncated or edited file fails to open
 * instead of yielding a half-valid credential. A failed open is a hard error:
 * the engine never falls back to "start a fresh session" silently, because that
 * would unlink the user's device without anyone asking.
 */

import {
  createCipheriv,
  createDecipheriv,
  hkdfSync,
  randomBytes,
} from 'node:crypto';
import { chmod, readFile, rename, rm, stat, writeFile } from 'node:fs/promises';
import { basename, dirname, join } from 'node:path';

const MAGIC = Buffer.from('ELENASESS1');
const IV_BYTES = 12;
const TAG_BYTES = 16;
const SALT = Buffer.from('elena-whatsapp-session-v1');

export class SessionVaultError extends Error {
  constructor(message: string, options?: { cause?: unknown }) {
    super(message, options);
    this.name = 'SessionVaultError';
  }
}

export function deriveDeviceKey(sessionKey: string, deviceId: string): Buffer {
  // HKDF-SHA256 with the device id as the info parameter: one master key
  // yields an independent key per device, so a leaked device key does not
  // unlock every other device.
  return Buffer.from(
    hkdfSync('sha256', Buffer.from(sessionKey, 'utf8'), SALT, Buffer.from(deviceId, 'utf8'), 32),
  );
}

export interface SessionPaths {
  /** Directory owned by the engine for this device. */
  directory: string;
  /** The plaintext SQLite database the documented store opens. */
  plaintext: string;
  /** The sealed counterpart. */
  sealed: string;
}

export function sessionPaths(dataDir: string, deviceId: string): SessionPaths {
  // Device ids are engine-issued opaque strings; reject anything that could
  // escape the directory even if a caller ever passes user input.
  if (!/^[A-Za-z0-9._-]{1,128}$/.test(deviceId)) {
    throw new SessionVaultError(`Refusing unsafe device id for a session path: ${deviceId}`);
  }
  const directory = join(dataDir, 'devices', deviceId);
  return {
    directory,
    plaintext: join(directory, 'session.db'),
    sealed: join(directory, 'session.db.enc'),
  };
}

/**
 * Every plaintext artefact the documented SQLite store can leave behind.
 *
 * SQLite in WAL mode writes `<db>-wal` and `<db>-shm` alongside the database.
 * Sealing only `session.db` would leave the most recent credential writes —
 * exactly the ones not yet checkpointed — sitting in plaintext. Observed
 * directly: after `useSqliteAuthState({dbPath})` the directory contains
 * `session.db`, `session.db-shm`, `session.db-wal`. All three are sealed and
 * removed together.
 */
export function plaintextArtifacts(paths: SessionPaths): string[] {
  return [paths.plaintext, `${paths.plaintext}-wal`, `${paths.plaintext}-shm`];
}

async function exists(path: string): Promise<boolean> {
  try {
    await stat(path);
    return true;
  } catch {
    return false;
  }
}

/**
 * Ensures a plaintext session file is available to the documented store.
 *
 * Returns true when a sealed session was opened, so the caller can log whether
 * this device already holds credentials (and therefore must not be offered a
 * pairing code again).
 */
export async function unsealSession(
  paths: SessionPaths,
  sessionKey: string,
  deviceId: string,
): Promise<{ restored: boolean }> {
  await chmod(dirname(paths.plaintext), 0o700).catch(async () => {
    const { mkdir } = await import('node:fs/promises');
    await mkdir(dirname(paths.plaintext), { recursive: true, mode: 0o700 });
  });

  if (await exists(paths.plaintext)) {
    // A previous process died while connected: the working copy is
    // authoritative. Its WAL and SHM sidecars (if present) belong with it, so
    // they are deliberately left untouched.
    return { restored: true };
  }

  // A sealed archive is a single file: any stray sidecar from a previous
  // unseal is stale and must not be replayed over the restored database.
  for (const artifact of plaintextArtifacts(paths).slice(1)) {
    await rm(artifact, { force: true });
  }

  if (!(await exists(paths.sealed))) {
    return { restored: false };
  }

  if (!sessionKey) {
    throw new SessionVaultError(
      'A sealed session exists but ENGINE_SESSION_KEY is not configured, so it cannot be opened.',
    );
  }

  const blob = await readFile(paths.sealed);
  if (blob.length < MAGIC.length + IV_BYTES + TAG_BYTES) {
    throw new SessionVaultError('Sealed session is truncated.');
  }
  const magic = blob.subarray(0, MAGIC.length);
  if (!magic.equals(MAGIC)) {
    throw new SessionVaultError('Sealed session has an unrecognised header.');
  }

  const iv = blob.subarray(MAGIC.length, MAGIC.length + IV_BYTES);
  const tag = blob.subarray(MAGIC.length + IV_BYTES, MAGIC.length + IV_BYTES + TAG_BYTES);
  const ciphertext = blob.subarray(MAGIC.length + IV_BYTES + TAG_BYTES);

  let payload: Buffer;
  try {
    const decipher = createDecipheriv('aes-256-gcm', deriveDeviceKey(sessionKey, deviceId), iv);
    decipher.setAuthTag(tag);
    payload = Buffer.concat([decipher.update(ciphertext), decipher.final()]);
  } catch (error) {
    throw new SessionVaultError(
      'Sealed session failed authentication: wrong key or corrupted file. Refusing to start a fresh session silently.',
      { cause: error },
    );
  }

  if (payload.length < 4) {
    throw new SessionVaultError('Sealed session payload is truncated.');
  }
  const manifestLength = payload.readUInt32BE(0);
  const manifestEnd = 4 + manifestLength;
  if (payload.length < manifestEnd) {
    throw new SessionVaultError('Sealed session manifest is truncated.');
  }

  let manifest: Array<{ name: string; bytes: number }>;
  try {
    manifest = JSON.parse(payload.subarray(4, manifestEnd).toString('utf8')) as Array<{
      name: string;
      bytes: number;
    }>;
  } catch (error) {
    throw new SessionVaultError('Sealed session manifest is not valid JSON.', { cause: error });
  }

  // Each name is checked against the directory's own artefact set: a manifest
  // is authenticated, but it must still not be able to write outside the
  // engine-owned directory.
  const allowed = new Set(plaintextArtifacts(paths).map((artifact) => basename(artifact)));
  let offset = manifestEnd;
  for (const entry of manifest) {
    if (!allowed.has(entry.name) || entry.bytes < 0) {
      throw new SessionVaultError(`Sealed session lists an unexpected artefact: ${entry.name}`);
    }
    const end = offset + entry.bytes;
    if (payload.length < end) {
      throw new SessionVaultError(`Sealed session is truncated inside ${entry.name}.`);
    }
    await writeFile(join(dirname(paths.plaintext), entry.name), payload.subarray(offset, end), {
      mode: 0o600,
    });
    offset = end;
  }

  if (!manifest.some((entry) => entry.name === basename(paths.plaintext))) {
    throw new SessionVaultError('Sealed session does not contain the auth database.');
  }

  // The sealed copy is kept: if the process dies before the next seal, the
  // credentials still exist.
  return { restored: true };
}

/** Seals the plaintext session and removes it. Safe to call when absent. */
export async function sealSession(
  paths: SessionPaths,
  sessionKey: string,
  deviceId: string,
): Promise<boolean> {
  if (!(await exists(paths.plaintext))) {
    return false;
  }
  if (!sessionKey) {
    throw new SessionVaultError(
      'Refusing to seal a session without ENGINE_SESSION_KEY: the credential would be left in plaintext.',
    );
  }

  // Archive the database and its sidecars together. Each artefact is a separate
  // AES-GCM record under the same per-device key, written as one container so a
  // restore is all-or-nothing.
  const artifacts: Array<{ name: string; bytes: Buffer }> = [];
  for (const artifact of plaintextArtifacts(paths)) {
    if (!(await exists(artifact))) continue;
    artifacts.push({ name: basename(artifact), bytes: await readFile(artifact) });
  }

  const key = deriveDeviceKey(sessionKey, deviceId);
  const iv = randomBytes(IV_BYTES);
  const cipher = createCipheriv('aes-256-gcm', key, iv);

  // Header: the JSON manifest of archived names, so a restore knows what to
  // recreate. It is authenticated by the same GCM tag as the payload.
  const manifest = Buffer.from(
    JSON.stringify(artifacts.map((artifact) => ({ name: artifact.name, bytes: artifact.bytes.length }))),
    'utf8',
  );
  const manifestLength = Buffer.alloc(4);
  manifestLength.writeUInt32BE(manifest.length, 0);
  const payload = Buffer.concat([manifestLength, manifest, ...artifacts.map((a) => a.bytes)]);

  const ciphertext = Buffer.concat([cipher.update(payload), cipher.final()]);
  const tag = cipher.getAuthTag();

  const blob = Buffer.concat([MAGIC, iv, tag, ciphertext]);

  // Write-then-rename: a crash mid-write leaves the previous sealed session
  // intact rather than a truncated one.
  const temporary = `${paths.sealed}.tmp`;
  await writeFile(temporary, blob, { mode: 0o600 });
  await rename(temporary, paths.sealed);

  // Only once the archive is durable are the plaintext artefacts removed. A
  // failure before this point leaves them in place, which is recoverable; a
  // failure after removing one would lose credentials, so they go last.
  for (const artifact of plaintextArtifacts(paths)) {
    await rm(artifact, { force: true });
  }
  return true;
}

/**
 * Removes every artefact for a device.
 *
 * Used by `destroy` after the documented `logout()`; the directory is
 * engine-owned, so removing it is a file operation rather than an undocumented
 * store method (L1.4).
 */
export async function purgeSession(paths: SessionPaths): Promise<void> {
  await rm(paths.directory, { recursive: true, force: true });
}

/** True when this device has credentials on disk in either form. */
export async function hasStoredSession(paths: SessionPaths): Promise<boolean> {
  return (await exists(paths.plaintext)) || (await exists(paths.sealed));
}
