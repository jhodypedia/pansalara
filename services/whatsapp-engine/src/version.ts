/**
 * Version constants reported by the engine.
 *
 * The package version is read from `package.json` at runtime. Because this file
 * sits at `src/version.ts` when run from source and `dist/version.js` after a
 * build, both relative locations are tried; a missing file is a hard failure so
 * the reported version can never silently become a lie.
 */

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);

function readVersion(): string {
  for (const candidate of ['../package.json', '../../package.json']) {
    try {
      const pkg = require(candidate) as { version?: string };
      if (pkg.version) return pkg.version;
    } catch {
      // Try the next candidate.
    }
  }
  throw new Error('Unable to read the engine package version from package.json.');
}

export const SERVICE_VERSION: string = readVersion();

/** Version of the internal HTTP contract this engine implements. */
export const CONTRACT_VERSION = '1.0.0';
