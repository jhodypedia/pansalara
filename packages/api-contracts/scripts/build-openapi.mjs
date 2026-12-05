#!/usr/bin/env node
/**
 * Assembles `openapi.json` from the TypeScript fragments.
 *
 * The document is generated rather than hand-maintained so a schema can only
 * exist in one place. CI regenerates it and fails if the committed file differs,
 * which means the published contract can never drift from the code that defines
 * it.
 */

import { writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

import {
  apiError,
  apiFailure,
  apiSuccess,
  commonParameters,
  healthCheck,
  paths,
  reusableResponses,
} from '../src/index.ts';

const here = dirname(fileURLToPath(import.meta.url));
const outFile = join(here, '..', 'openapi.json');

const document = {
  openapi: '3.1.0',
  info: {
    title: 'Elena Platform API',
    version: '1.0.0',
    summary: 'Multi-tenant WhatsApp messaging and campaign automation.',
    description: [
      'Every endpoint returns the same envelope:',
      '',
      '```json',
      '{ "success": true, "message": null, "data": {}, "meta": { "request_id": "req_..." } }',
      '```',
      '',
      'A failure sets `success` to false and carries a typed `error` object. `meta.request_id`',
      'identifies the request in logs and is also returned in the `X-Request-Id` header.',
      '',
      'Capabilities the official WhatsApp library documentation does not establish are refused with',
      '`UNSUPPORTED_CAPABILITY` and a `limitation_ref`, never emulated.',
    ].join('\n'),
    license: { name: 'Proprietary' },
  },
  servers: [{ url: '/', description: 'The current host' }],
  tags: [
    { name: 'System', description: 'Health, readiness, and version.' },
  ],
  paths,
  components: {
    schemas: {
      ApiSuccess: apiSuccess,
      ApiFailure: apiFailure,
      ApiError: apiError,
      HealthCheck: healthCheck,
    },
    parameters: commonParameters,
    responses: reusableResponses,
    securitySchemes: {
      bearer: {
        type: 'http',
        scheme: 'bearer',
        description: 'A tenant API key, prefixed `key_`.',
      },
    },
  },
};

await writeFile(outFile, `${JSON.stringify(document, null, 2)}\n`, 'utf8');
console.log(`wrote ${outFile}`);
