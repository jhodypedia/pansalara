/**
 * Path fragments.
 *
 * One entry per implemented endpoint. Phase 1 implements the health surface and
 * nothing else, so that is all this file contains. Adding a path here without
 * implementing it would publish a contract the server does not honour, which is
 * exactly the kind of documentation drift this package exists to prevent.
 */

const probeResponse = (description: string) => ({
  description,
  content: {
    'application/json': {
      schema: {
        type: 'object',
        required: ['success', 'data'],
        properties: {
          success: { type: 'boolean' },
          data: {
            type: 'object',
            required: ['status', 'checks'],
            properties: {
              status: { type: 'string' },
              checks: {
                type: 'array',
                items: { $ref: '#/components/schemas/HealthCheck' },
              },
            },
          },
          meta: {
            type: 'object',
            properties: { request_id: { type: ['string', 'null'] } },
          },
        },
      },
    },
  },
});

export const paths = {
  '/api/v1/health': {
    get: {
      operationId: 'getHealth',
      summary: 'Liveness probe',
      description:
        'Reports that the process is running. Does not touch the database or Redis, so a dependency outage does not make the process look dead.',
      tags: ['System'],
      parameters: [{ $ref: '#/components/parameters/RequestId' }],
      responses: {
        '200': {
          description: 'The process is alive.',
          content: {
            'application/json': {
              schema: { $ref: '#/components/schemas/ApiSuccess' },
            },
          },
        },
        '503': probeResponse('The process is running but reports itself unhealthy.'),
      },
    },
  },

  '/api/v1/ready': {
    get: {
      operationId: 'getReadiness',
      summary: 'Readiness probe',
      description:
        'Performs real round trips to the database, the cache, and the Redis connection, and reports the schema state. Returns 503 when any check fails, with the failing check named.',
      tags: ['System'],
      parameters: [{ $ref: '#/components/parameters/RequestId' }],
      responses: {
        '200': probeResponse('Every dependency is reachable.'),
        '503': probeResponse('At least one dependency is not reachable.'),
      },
    },
  },

  '/api/v1/version': {
    get: {
      operationId: 'getVersion',
      summary: 'Build and runtime information',
      description:
        'The API version, Laravel version, PHP version, environment, and the contract version the service speaks.',
      tags: ['System'],
      parameters: [{ $ref: '#/components/parameters/RequestId' }],
      responses: {
        '200': {
          description: 'Version information.',
          content: {
            'application/json': {
              schema: {
                type: 'object',
                properties: {
                  success: { type: 'boolean' },
                  data: {
                    type: 'object',
                    required: ['service', 'version', 'laravel', 'php', 'environment'],
                    properties: {
                      service: { type: 'string' },
                      version: { type: 'string' },
                      laravel: { type: 'string' },
                      php: { type: 'string' },
                      environment: { type: 'string' },
                    },
                  },
                },
              },
            },
          },
        },
      },
    },
  },
} as const;
