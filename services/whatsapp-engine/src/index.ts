/**
 * Engine process entrypoint.
 *
 * Boot order is deliberate:
 *   1. resolve + validate configuration (fail loudly, before any socket)
 *   2. create the logger and point the device log sink at it
 *   3. choose the lease store (Redis when configured, in-process otherwise)
 *   4. construct and initialize the adapter (validates data dir, session key,
 *      probes the optional image library)
 *   5. start the HTTP server and only then announce readiness
 *   6. on SIGTERM/SIGINT: stop accepting, drain in-flight sends (recording them
 *      as UNKNOWN rather than retrying), seal sessions, exit
 */

import { resolveConfig, ConfigError } from './config.js';
import { createLogger, DefaultDeviceLogger } from './logger.js';
import { createAdapter } from './adapters/elaina-baileys.adapter.js';
import { EventForwarder } from './events/forwarder.js';
import { buildServer } from './server.js';
import {
  MemoryLeaseStore,
  RedisLeaseStore,
  type LeaseStore,
  type RedisLike,
} from './connection/lease.js';

async function buildLeaseStore(redisUrl: string): Promise<LeaseStore> {
  if (!redisUrl) {
    return new MemoryLeaseStore();
  }

  // Imported lazily so a single-process deployment does not need the driver.
  const { createClient } = await import('redis');
  const client = createClient({ url: redisUrl });
  client.on('error', () => {
    // Lease failures are handled per call; a connection error must not crash
    // the process, and the client reconnects on its own.
  });
  await client.connect();
  return new RedisLeaseStore(client as unknown as RedisLike);
}

async function main(): Promise<void> {
  let config;
  try {
    config = resolveConfig();
  } catch (error) {
    if (error instanceof ConfigError) {
      // No logger yet; the configuration is what failed.
      console.error(`[whatsapp-engine] configuration error: ${error.message}`);
      process.exitCode = 1;
      return;
    }
    throw error;
  }

  const logger = createLogger(config);
  DefaultDeviceLogger.configure(logger);

  const leaseStore = await buildLeaseStore(config.redisUrl);
  if (config.redisUrl) {
    logger.info('per-device leases use Redis');
  } else {
    logger.warn(
      'ENGINE_REDIS_URL is not set: device leases are in-process only. Run exactly one engine replica, or two workers could open the same session.',
    );
  }

  const adapter = createAdapter({ leaseStore });

  try {
    await adapter.initialize({
      dataDir: config.dataDir,
      sessionKey: config.sessionKey,
      maxDevices: config.maxDevices,
      logLevel: config.logLevel,
      liveConnections: config.liveConnections,
    });
  } catch (error) {
    logger.fatal({ err: error }, 'adapter initialization failed');
    process.exitCode = 1;
    return;
  }

  // Events are forwarded to the gateway, which is the only writer of
  // transmission facts. Without this the engine's events would reach nothing.
  let forwarder: EventForwarder | null = null;

  if (config.gatewayUrl) {
    forwarder = new EventForwarder({
      gatewayUrl: config.gatewayUrl,
      keyId: config.gatewayKeyId,
      keySecret: config.gatewayKeySecret,
      logger,
    });

    adapter.onEvent((event) => forwarder?.enqueue(event));
    logger.info({ gateway: config.gatewayUrl }, 'forwarding engine events to the gateway');
  } else {
    logger.warn(
      'ENGINE_GATEWAY_URL is not set: engine events are produced and discarded. Inbound messages will never reach the inbox.',
    );
  }

  const app = await buildServer({
    config,
    logger,
    adapter,
    lease: { ttlMs: config.leaseTtlMs, renewIntervalMs: config.leaseRenewMs },
    forwarder,
  });

  let shuttingDown = false;

  const shutdown = async (signal: string): Promise<void> => {
    if (shuttingDown) return;
    shuttingDown = true;

    logger.info({ signal }, 'shutting down');

    try {
      await app.close();
      // Drain and seal every device before exiting.
      await adapter.shutdown();
      // Then hand over whatever events the adapter produced while closing: a
      // disconnect reason is an event, and dropping it would leave the platform
      // believing a device is still connected.
      if (forwarder !== null) {
        await forwarder.stop();
        logger.info(forwarder.stats(), 'event forwarder drained');
      }
      logger.info('shutdown complete');
      process.exit(0);
    } catch (error) {
      logger.error({ err: error }, 'error during shutdown');
      process.exit(1);
    }
  };

  process.on('SIGTERM', () => void shutdown('SIGTERM'));
  process.on('SIGINT', () => void shutdown('SIGINT'));

  try {
    await app.listen({ host: config.host, port: config.port });
    logger.info(
      {
        host: config.host,
        port: config.port,
        live_connections: config.liveConnections,
        capabilities: adapter.capabilities(),
      },
      'whatsapp engine listening',
    );
  } catch (error) {
    logger.fatal({ err: error }, 'failed to bind engine HTTP server');
    process.exitCode = 1;
  }
}

await main();
