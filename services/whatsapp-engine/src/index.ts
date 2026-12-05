/**
 * Engine process entrypoint.
 *
 * Boot order is deliberate:
 *   1. resolve + validate configuration (fail loudly, before any socket)
 *   2. create the logger
 *   3. construct and initialize the adapter (validates data dir, session key)
 *   4. start the HTTP server and only then announce readiness
 *   5. on SIGTERM/SIGINT: stop accepting, drain in-flight requests, shut the
 *      adapter down, exit
 */

import { resolveConfig, ConfigError } from './config.js';
import { createLogger } from './logger.js';
import { createAdapter } from './adapters/elaina-baileys.adapter.js';
import { buildServer } from './server.js';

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
  const adapter = createAdapter();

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

  const app = await buildServer({ config, logger, adapter });

  let shuttingDown = false;

  const shutdown = async (signal: string): Promise<void> => {
    if (shuttingDown) return;
    shuttingDown = true;

    logger.info({ signal }, 'shutting down');

    try {
      await app.close();
      await adapter.shutdown();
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
