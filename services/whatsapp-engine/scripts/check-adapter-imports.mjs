#!/usr/bin/env node
/**
 * CI guard: enforces the documentation-only integration boundary.
 *
 * Rules enforced:
 *  1. Only `src/adapters/elaina-baileys.adapter.ts` may *reference* the package
 *     from code. Doc comments that name the package are permitted (they are how
 *     the boundary is explained), but any import/require/dynamic import from
 *     another file fails the build.
 *  2. A deep import into the package's own tree (`/src/`, `/lib/`, `/dist/`) is
 *     forbidden even inside the adapter — only the bare specifier is allowed.
 *  3. No script may read the package's `node_modules` directory.
 *
 * Exits non-zero with the offending file and line on any violation.
 */

import { readdir, readFile } from 'node:fs/promises';
import { join, relative, extname } from 'node:path';

const ROOT = new URL('..', import.meta.url).pathname;
const SRC = join(ROOT, 'src');
const ADAPTER = join('src', 'adapters', 'elaina-baileys.adapter.ts');
const PACKAGE = '@rexxhayanasi/elaina-baileys';
const SOURCE_EXTENSIONS = new Set(['.ts', '.tsx', '.js', '.mjs', '.cjs']);
const DEEP_IMPORT = new RegExp(`${PACKAGE.replace(/[/@]/g, '\\$&')}/(src|lib|dist)/`);

async function walk(dir) {
  let entries;
  try {
    entries = await readdir(dir, { withFileTypes: true });
  } catch {
    return [];
  }

  const files = [];
  for (const entry of entries) {
    const full = join(dir, entry.name);
    if (entry.isDirectory()) {
      if (entry.name === 'node_modules' || entry.name === 'dist') continue;
      files.push(...(await walk(full)));
    } else if (SOURCE_EXTENSIONS.has(extname(entry.name))) {
      files.push(full);
    }
  }
  return files;
}

/** True when a line is entirely a comment (block body, line comment, or opener). */
function isCommentLine(line) {
  const trimmed = line.trim();
  return trimmed.startsWith('*') || trimmed.startsWith('//') || trimmed.startsWith('/*');
}

const violations = [];
const files = await walk(SRC);

for (const file of files) {
  const rel = relative(ROOT, file);
  const isAdapter = rel === ADAPTER;
  const lines = (await readFile(file, 'utf8')).split('\n');

  lines.forEach((line, index) => {
    if (!line.includes(PACKAGE)) return;
    if (isCommentLine(line)) return;

    if (!isAdapter) {
      violations.push(`${rel}:${index + 1} references ${PACKAGE} from code outside the allowlisted adapter.`);
      return;
    }

    if (DEEP_IMPORT.test(line)) {
      violations.push(`${rel}:${index + 1} performs a deep import into the package internals.`);
    }
  });
}

for (const file of await walk(join(ROOT, 'scripts'))) {
  if (file.endsWith('check-adapter-imports.mjs')) continue;
  const text = await readFile(file, 'utf8');
  if (/node_modules\/@rexxhayanasi/.test(text)) {
    violations.push(`${relative(ROOT, file)} reaches into the package's node_modules tree.`);
  }
}

if (violations.length > 0) {
  console.error('Adapter boundary violations:');
  for (const violation of violations) console.error(`  - ${violation}`);
  console.error(`\nOnly ${ADAPTER} may reference ${PACKAGE} from code.`);
  process.exit(1);
}

console.log(
  `Adapter boundary OK: ${files.length} source files scanned; only ${ADAPTER} references ${PACKAGE} from code.`,
);
