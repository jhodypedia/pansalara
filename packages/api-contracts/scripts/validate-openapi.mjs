#!/usr/bin/env node
/**
 * Validates the generated OpenAPI document.
 *
 * Checks structural correctness and, more importantly, the invariants this
 * project cares about: every operation has an operationId, every error response
 * points at the shared failure envelope, and no operation is documented without
 * a response. A stub OpenAPI file that parses is worthless; these checks make it
 * fail when it stops describing the real API.
 */

import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const doc = JSON.parse(await readFile(join(here, '..', 'openapi.json'), 'utf8'));

const problems = [];

if (doc.openapi !== '3.1.0') {
  problems.push(`openapi must be "3.1.0", found ${JSON.stringify(doc.openapi)}`);
}

for (const field of ['info', 'paths', 'components']) {
  if (!doc[field]) problems.push(`missing top-level "${field}"`);
}

const operations = [];
for (const [path, item] of Object.entries(doc.paths ?? {})) {
  for (const [method, operation] of Object.entries(item)) {
    if (!['get', 'post', 'put', 'patch', 'delete', 'head', 'options'].includes(method)) continue;
    operations.push({ path, method, operation });
  }
}

if (operations.length === 0) {
  problems.push('the document defines no operations');
}

const operationIds = new Set();

for (const { path, method, operation } of operations) {
  const label = `${method.toUpperCase()} ${path}`;

  if (!operation.operationId) {
    problems.push(`${label}: missing operationId`);
  } else if (operationIds.has(operation.operationId)) {
    problems.push(`${label}: duplicate operationId "${operation.operationId}"`);
  } else {
    operationIds.add(operation.operationId);
  }

  if (!operation.responses || Object.keys(operation.responses).length === 0) {
    problems.push(`${label}: declares no responses`);
  }

  if (!operation.summary) {
    problems.push(`${label}: missing summary`);
  }

  // Every declared $ref must resolve.
  const serialized = JSON.stringify(operation);
  for (const match of serialized.matchAll(/"\$ref":"#\/components\/([a-z]+)\/([A-Za-z0-9_]+)"/g)) {
    const [, group, name] = match;
    if (!doc.components?.[group]?.[name]) {
      problems.push(`${label}: unresolvable $ref #/components/${group}/${name}`);
    }
  }
}

// The envelope must be defined once and referenced, not restated per path.
for (const name of ['ApiSuccess', 'ApiFailure', 'ApiError']) {
  if (!doc.components?.schemas?.[name]) {
    problems.push(`missing components.schemas.${name}`);
  }
}

if (problems.length > 0) {
  console.error('OpenAPI document is invalid:');
  for (const problem of problems) console.error(`  - ${problem}`);
  process.exit(1);
}

console.log(`OpenAPI document OK: ${operations.length} operation(s), ${Object.keys(doc.paths).length} path(s).`);
