/**
 * Engine HTTP surface.
 *
 * Internal only: binds inside the Docker network, never published to the host.
 * Every route except the health probes requires a valid HMAC signature.
 *
 * Phase 1 exposes the *shape* of the contract with real signature verification,
 * real request validation, and real error mapping. The operations themselves
 * delegate to the adapter, which returns `unsupported_capability` until Phase 2
 * implements them against documented calls. That is deliberate: a route that
 * answers `202 accepted` before anything can be sent would be a fake success.
 */

import Fastify, {
  LogController,
  type FastifyBaseLogger,
  type FastifyInstance,
  type FastifyReply,
  type FastifyRequest,
} from 'fastify';
import type { Logger } from 'pino';
import { z } from 'zod';

import type { ResolvedConfig } from './config.js';
import { readiness } from './health.js';
import { INTERNAL_HEADERS, verifyInternalRequest } from './auth/internal.js';
import { UnsupportedCapabilityError } from './types/adapter.js';
import type { WhatsAppEngineAdapter } from './types/adapter.js';
import { CONTRACT_VERSION, SERVICE_VERSION } from './version.js';

declare module 'fastify' {
  interface FastifyRequest {
    /** Raw body captured for signature verification. */
    rawBody: string;
    internalKeyId: string | null;
  }
}

const connectBody = z.object({
  method: z.enum(['pairing_code', 'qr']).default('pairing_code'),
  phone: z.string().optional(),
});

const sendBody = z.object({
  command_id: z.string().min(1),
  to: z.string().min(1),
  payload: z.discriminatedUnion('type', [
    z.object({ type: z.literal('text'), text: z.string().min(1) }),
    z.object({
      type: z.enum(['image', 'video', 'document']),
      path: z.string().min(1),
      mime: z.string().min(1),
      caption: z.string().optional(),
      fileName: z.string().optional(),
    }),
    z.object({
      type: z.literal('location'),
      latitude: z.number(),
      longitude: z.number(),
      name: z.string().optional(),
      address: z.string().optional(),
    }),
  ]),
  correlation_id: z.string().optional(),
});

const pairingBody = z.object({
  phone: z.string().min(6).max(20),
});

const checkNumbersBody = z.object({
  numbers: z.array(z.string().min(6)).min(1).max(100),
});

export interface ServerDeps {
  config: ResolvedConfig;
  logger: Logger;
  adapter: WhatsAppEngineAdapter;
}

/** Maps an adapter error to an HTTP status + stable error envelope. */
function toErrorResponse(reply: FastifyReply, error: unknown): FastifyReply {
  if (error instanceof UnsupportedCapabilityError) {
    return reply.status(422).send({
      error: 'unsupported_capability',
      capability: error.capability,
      limitation_ref: error.limitationRef,
      message: error.message,
    });
  }

  if (error instanceof z.ZodError) {
    return reply.status(400).send({
      error: 'validation_error',
      message: 'Request payload failed validation.',
      issues: error.issues.map((issue) => ({
        path: issue.path.join('.'),
        message: issue.message,
      })),
    });
  }

  const message = error instanceof Error ? error.message : 'Unknown engine error.';
  return reply.status(500).send({ error: 'internal_error', message });
}

export async function buildServer(deps: ServerDeps): Promise<FastifyInstance> {
  const { config, logger, adapter } = deps;

  const app = Fastify({
    // pino's Logger is structurally a FastifyBaseLogger; the cast keeps Fastify's
    // generic parameters at their defaults so the instance type stays portable.
    loggerInstance: logger as unknown as FastifyBaseLogger,
    // Request lifecycle logging is produced by our own `onResponse` hook in a
    // shape that carries request/correlation ids; Fastify's default logging
    // would duplicate it.
    logController: new LogController({ disableRequestLogging: true }),
    trustProxy: false,
    bodyLimit: 2 * 1024 * 1024,
  });

  // Capture the raw body verbatim: the signature is computed over exactly these
  // bytes, so re-serializing the parsed object would break verification.
  app.addHook('preParsing', async (request, _reply, payload) => {
    const chunks: Buffer[] = [];
    for await (const chunk of payload) {
      chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk));
    }
    const raw = Buffer.concat(chunks);
    request.rawBody = raw.toString('utf8');
    const { Readable } = await import('node:stream');
    return Readable.from(raw) as unknown as typeof payload;
  });

  // The signature covers the raw body, so verification must happen after the
  // body has been read: `preHandler`, not `onRequest`.
  app.addHook('preHandler', async (request: FastifyRequest, reply: FastifyReply) => {
    const path = request.url.split('?')[0] ?? request.url;

    if (path === '/healthz' || path === '/readyz' || path === '/version') {
      return;
    }

    const result = verifyInternalRequest(
      request.headers as Record<string, string | string[] | undefined>,
      { method: request.method, path: request.url, body: request.rawBody ?? '' },
      { keys: { [config.internalKeyId]: config.internalKeySecret } },
    );

    if (!result.ok) {
      request.log.warn({ code: result.code }, 'internal authentication failed');
      await reply.status(401).send({ error: 'unauthenticated', message: result.detail });
      return;
    }

    request.internalKeyId = result.keyId;
  });

  app.addHook('onResponse', async (request, reply) => {
    request.log.info(
      {
        method: request.method,
        path: request.url.split('?')[0],
        status: reply.statusCode,
        duration_ms: Math.round(reply.elapsedTime),
        request_id: request.headers[INTERNAL_HEADERS.requestId] ?? null,
        correlation_id: request.headers[INTERNAL_HEADERS.correlationId] ?? null,
        key_id: request.internalKeyId,
      },
      'request completed',
    );
  });

  /* ------------------------------------------------------------------ */
  /* Probes                                                             */
  /* ------------------------------------------------------------------ */

  app.get('/healthz', async () => ({
    status: 'ok',
    service: 'whatsapp-engine',
    version: SERVICE_VERSION,
    uptime_s: Math.round(process.uptime()),
  }));

  app.get('/readyz', async (_request, reply) => {
    const report = await readiness(config);
    return reply.status(report.ready ? 200 : 503).send({
      ready: report.ready,
      checks: report.checks,
    });
  });

  app.get('/version', async () => ({
    service: 'whatsapp-engine',
    version: SERVICE_VERSION,
    contract_version: CONTRACT_VERSION,
    node: process.version,
    capabilities: adapter.capabilities(),
  }));

  /* ------------------------------------------------------------------ */
  /* Devices                                                            */
  /* ------------------------------------------------------------------ */

  app.post<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/connect',
    async (request, reply) => {
      try {
        const body = connectBody.parse(request.body ?? {});
        const result = await adapter.connect(request.params.deviceId, {
          method: body.method,
          ...(body.phone ? { phone: body.phone } : {}),
        });
        return reply.status(202).send(result);
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  app.post<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/disconnect',
    async (request, reply) => {
      try {
        await adapter.disconnect(request.params.deviceId);
        return reply.status(204).send();
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  app.post<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/destroy',
    async (request, reply) => {
      try {
        await adapter.destroy(request.params.deviceId);
        return reply.status(204).send();
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  app.get<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/status',
    async (request, reply) => {
      try {
        const status = await adapter.getConnectionStatus(request.params.deviceId);
        return reply.send(status);
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  app.post<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/pairing-code',
    async (request, reply) => {
      try {
        const body = pairingBody.parse(request.body ?? {});
        const result = await adapter.requestPairingCode(request.params.deviceId, body.phone);
        return reply.send(result);
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  app.post<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/check-numbers',
    async (request, reply) => {
      try {
        const body = checkNumbersBody.parse(request.body ?? {});
        const result = await adapter.checkNumbers(request.params.deviceId, body.numbers);
        return reply.send({ results: result });
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  app.get<{ Params: { deviceId: string } }>(
    '/engine/v1/devices/:deviceId/account-health',
    async (request, reply) => {
      try {
        const health = await adapter.getAccountHealth(request.params.deviceId);
        return reply.send(health);
      } catch (error) {
        return toErrorResponse(reply, error);
      }
    },
  );

  /* ------------------------------------------------------------------ */
  /* Sends                                                              */
  /* ------------------------------------------------------------------ */

  app.post<{ Params: { deviceId: string } }>('/engine/v1/devices/:deviceId/send', async (request, reply) => {
    try {
      const body = sendBody.parse(request.body ?? {});
      const payload = body.payload;

      const result =
        payload.type === 'text'
          ? await adapter.sendText(request.params.deviceId, body.to, payload.text)
          : payload.type === 'location'
            ? await adapter.sendLocation(request.params.deviceId, body.to, {
                latitude: payload.latitude,
                longitude: payload.longitude,
                ...(payload.name ? { name: payload.name } : {}),
                ...(payload.address ? { address: payload.address } : {}),
              })
            : await adapter.sendMedia(request.params.deviceId, body.to, {
                ref: {
                  bucket: 'inline',
                  key: payload.path,
                  mime: payload.mime,
                  bytes: 0,
                  sha256: '',
                },
                path: payload.path,
                ...(payload.caption ? { caption: payload.caption } : {}),
                ...(payload.fileName ? { fileName: payload.fileName } : {}),
              });

      return reply.status(202).send({
        command_id: body.command_id,
        engine_message_id: result.engineMessageId,
        accepted: true,
      });
    } catch (error) {
      return toErrorResponse(reply, error);
    }
  });

  app.setNotFoundHandler(async (_request, reply) =>
    reply.status(404).send({ error: 'not_found', message: 'No such engine route.' }),
  );

  app.setErrorHandler(async (error, request, reply) => {
    request.log.error({ err: error }, 'unhandled engine error');
    return reply.status(500).send({ error: 'internal_error', message: 'Unexpected engine failure.' });
  });

  return app;
}
