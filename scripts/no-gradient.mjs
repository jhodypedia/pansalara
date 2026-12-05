#!/usr/bin/env node
/**
 * CI gate: the UI uses solid colours only.
 *
 * The product brief forbids gradients in every interface. Rather than relying on
 * review, this scans the frontend sources and fails the build on any gradient.
 *
 * Patterns rejected:
 *   - `linear-gradient(...)` / `radial-gradient(...)` / `conic-gradient(...)`
 *   - `repeating-linear-gradient` / `repeating-radial-gradient` / `repeating-conic-gradient`
 *   - Tailwind's `bg-gradient-to-*`, `bg-linear-to-*`, `from-*`/`via-*`/`to-*`
 *     gradient stop utilities used alongside them
 *   - `@apply` of any of the above
 *
 * Deliberately allowed: the words "gradient" in comments and documentation,
 * because the ban itself has to be described somewhere.
 */

import { readdir, readFile } from 'node:fs/promises';
import { extname, join, relative } from 'node:path';

const ROOT = new URL('..', import.meta.url).pathname;
const TARGETS = ['apps', 'packages/design-tokens'];
const EXTENSIONS = new Set(['.ts', '.tsx', '.js', '.jsx', '.mjs', '.css', '.scss']);

/** CSS gradient function names, with an optional `repeating-` prefix. */
const CSS_GRADIENT = /\b(?:repeating-)?(?:linear|radial|conic)-gradient\s*\(/i;

/** Tailwind gradient utilities. */
const TAILWIND_GRADIENT =
  /\b(?:bg-gradient-to-(?:t|tr|r|br|b|bl|l|tl)|bg-linear-to-(?:t|tr|r|br|b|bl|l|tl)|bg-(?:linear|radial|conic)(?:-\d+)?)\b/i;

const IGNORED_DIRS = new Set(['node_modules', '.next', 'dist', 'build', '.git', 'coverage']);

async function walk(dir) {
  let entries;
  try {
    entries = await readdir(dir, { withFileTypes: true });
  } catch {
    return [];
  }

  const files = [];
  for (const entry of entries) {
    if (IGNORED_DIRS.has(entry.name)) continue;
    const full = join(dir, entry.name);
    if (entry.isDirectory()) {
      files.push(...(await walk(full)));
    } else if (EXTENSIONS.has(extname(entry.name))) {
      files.push(full);
    }
  }
  return files;
}

/**
 * Strips line and block comments so the ban can be *documented* without
 * tripping itself, while real code is still inspected.
 */
function stripComments(source) {
  return source
    .replace(/\/\*[\s\S]*?\*\//g, (match) => match.replace(/[^\n]/g, ' '))
    .replace(/(^|[^:])\/\/[^\n]*/g, (match, prefix) => prefix + ' '.repeat(match.length - prefix.length));
}

const violations = [];

for (const target of TARGETS) {
  for (const file of await walk(join(ROOT, target))) {
    const rel = relative(ROOT, file);
    const source = stripComments(await readFile(file, 'utf8'));

    source.split('\n').forEach((line, index) => {
      if (CSS_GRADIENT.test(line)) {
        violations.push({ file: rel, line: index + 1, detail: 'CSS gradient function', snippet: line.trim() });
      } else if (TAILWIND_GRADIENT.test(line)) {
        violations.push({ file: rel, line: index + 1, detail: 'Tailwind gradient utility', snippet: line.trim() });
      }
    });
  }
}

if (violations.length > 0) {
  console.error('Gradient usage is not permitted in the UI (solid colours only):');
  for (const violation of violations) {
    console.error(`  ${violation.file}:${violation.line} — ${violation.detail}`);
    console.error(`    ${violation.snippet}`);
  }
  process.exit(1);
}

const scanned = (await Promise.all(TARGETS.map((target) => walk(join(ROOT, target))))).flat().length;
console.log(`No-gradient check passed: ${scanned} frontend files scanned.`);
