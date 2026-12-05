/**
 * API contract fragments.
 *
 * The OpenAPI document is assembled from these pieces by `scripts/build-openapi.mjs`
 * so a schema is defined once and referenced from every operation. Phase 1
 * defines the envelope and error shapes (which already exist and are tested);
 * each later phase adds its own path and schema fragments here.
 *
 * Nothing in this file describes an endpoint that is not implemented. The
 * generated `openapi.json` is the published contract and is diffed in CI.
 */

/** The success envelope every endpoint returns. */
export const apiSuccess = {
  type: 'object',
  required: ['success', 'message', 'data', 'meta'],
  properties: {
    success: { type: 'boolean', enum: [true] },
    message: { type: ['string', 'null'] },
    data: {},
    meta: {
      type: 'object',
      required: ['request_id'],
      properties: {
        request_id: { type: ['string', 'null'] },
      },
      additionalProperties: true,
    },
  },
} as const;

/** The error object nested in a failed envelope. */
export const apiError = {
  type: 'object',
  required: ['code'],
  properties: {
    code: {
      type: 'string',
      description: 'Stable machine-readable error code.',
      enum: [
        'VALIDATION_ERROR',
        'UNAUTHENTICATED',
        'FORBIDDEN',
        'NOT_FOUND',
        'CONFLICT',
        'RATE_LIMITED',
        'UNSUPPORTED_CAPABILITY',
        'DEVICE_NOT_CONNECTED',
        'DEPENDENCY_UNAVAILABLE',
        'INTERNAL_ERROR',
      ],
    },
    capability: {
      type: 'string',
      description: 'Present when code is UNSUPPORTED_CAPABILITY: the capability that is not established by the official documentation.',
    },
    limitation_ref: {
      type: 'string',
      description: 'Present when code is UNSUPPORTED_CAPABILITY: the limitation entry (e.g. L1.1) that explains why.',
    },
    fields: {
      type: 'object',
      additionalProperties: {
        type: 'array',
        items: { type: 'string' },
      },
      description: 'Per-field validation messages, keyed by field path.',
    },
  },
  additionalProperties: true,
} as const;

/** The failure envelope. */
export const apiFailure = {
  type: 'object',
  required: ['success', 'message', 'error', 'meta'],
  properties: {
    success: { type: 'boolean', enum: [false] },
    message: { type: 'string' },
    error: { $ref: '#/components/schemas/ApiError' },
    meta: {
      type: 'object',
      required: ['request_id'],
      properties: {
        request_id: { type: ['string', 'null'] },
      },
      additionalProperties: true,
    },
  },
} as const;

/** Health probe result, matching `App\Support\HealthProbe`. */
export const healthCheck = {
  type: 'object',
  required: ['name', 'ok', 'detail'],
  properties: {
    name: { type: 'string' },
    ok: { type: 'boolean' },
    detail: { type: 'string' },
  },
} as const;

/**
 * Reusable responses. Every operation references these rather than restating
 * the envelope, so a change to the envelope cannot miss an endpoint.
 */
export const reusableResponses = {
  ValidationError: {
    description: 'The request body or query is invalid.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
  Unauthenticated: {
    description: 'Missing or invalid credentials.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
  Forbidden: {
    description: 'The caller lacks the required permission.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
  NotFound: {
    description: 'The resource does not exist in this tenant.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
  Conflict: {
    description: 'The request conflicts with current state.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
  RateLimited: {
    description: 'A rate limit was exceeded.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
  InternalError: {
    description: 'An unexpected server error. The request id identifies it in logs.',
    content: { 'application/json': { schema: { $ref: '#/components/schemas/ApiFailure' } } },
  },
} as const;

/** Parameters every endpoint accepts. */
export const commonParameters = {
  RequestId: {
    name: 'X-Request-Id',
    in: 'header',
    required: false,
    schema: { type: 'string', maxLength: 64 },
    description: 'Caller-supplied id for log correlation. The server generates one when absent or malformed.',
  },
  CorrelationId: {
    name: 'X-Correlation-Id',
    in: 'header',
    required: false,
    schema: { type: 'string', maxLength: 64 },
    description: 'Groups several requests into one logical operation.',
  },
  IdempotencyKey: {
    name: 'Idempotency-Key',
    in: 'header',
    required: false,
    schema: { type: 'string', maxLength: 255 },
    description: 'Makes a mutating request safe to retry. A repeat with the same key returns the original result.',
  },
} as const;
