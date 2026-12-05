# syntax=docker/dockerfile:1.7

# ---------------------------------------------------------------------------
# whatsapp-engine — Node 22, ESM, ESM-only dependency tree
# ---------------------------------------------------------------------------

FROM node:22-bookworm-slim AS base
ENV NODE_ENV=production \
    NPM_CONFIG_UPDATE_NOTIFIER=false \
    NPM_CONFIG_FUND=false
WORKDIR /app

# ---------------------------------------------------------------------------
# Build stage: install workspace deps and compile TypeScript.
# ---------------------------------------------------------------------------
FROM base AS build
ENV NODE_ENV=development
COPY package.json package-lock.json ./
COPY packages/shared-types/package.json packages/shared-types/
COPY packages/design-tokens/package.json packages/design-tokens/
COPY services/whatsapp-engine/package.json services/whatsapp-engine/
RUN npm ci --workspace services/whatsapp-engine --workspace packages/shared-types --include-workspace-root=false

COPY packages/shared-types packages/shared-types
COPY services/whatsapp-engine services/whatsapp-engine

RUN npm run build --workspace packages/shared-types \
 && npm run build --workspace services/whatsapp-engine

# ---------------------------------------------------------------------------
# Runtime stage: only the compiled output + production deps.
# ---------------------------------------------------------------------------
FROM base AS runtime
ENV ENGINE_PORT=7100 \
    ENGINE_HOST=0.0.0.0 \
    ENGINE_DATA_DIR=/var/lib/elena/engine

# Run as a non-root user; the engine owns its data directory.
RUN groupadd --system --gid 10001 elena \
 && useradd --system --uid 10001 --gid elena --home /app elena \
 && mkdir -p /var/lib/elena/engine \
 && chown -R elena:elena /var/lib/elena

COPY package.json package-lock.json ./
COPY packages/shared-types/package.json packages/shared-types/
COPY services/whatsapp-engine/package.json services/whatsapp-engine/
RUN npm ci --omit=dev --workspace services/whatsapp-engine --workspace packages/shared-types --include-workspace-root=false \
 && npm cache clean --force

COPY --from=build /app/packages/shared-types/dist packages/shared-types/dist
COPY --from=build /app/services/whatsapp-engine/dist services/whatsapp-engine/dist

RUN chown -R elena:elena /app

USER elena
EXPOSE 7100

HEALTHCHECK --interval=15s --timeout=3s --start-period=10s --retries=3 \
  CMD node -e "fetch('http://127.0.0.1:'+(process.env.ENGINE_PORT||7100)+'/healthz').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"

CMD ["node", "services/whatsapp-engine/dist/index.js"]
