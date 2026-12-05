# syntax=docker/dockerfile:1.7

# ---------------------------------------------------------------------------
# Both Next.js apps. `APP` selects which workspace to build.
#
# Requires `output: "standalone"` in the app's next.config.ts so the runtime
# image needs no npm install and no build toolchain.
# ---------------------------------------------------------------------------

FROM node:22-bookworm-slim AS deps
ARG APP
RUN test -n "$APP" || (echo "APP build arg is required" && exit 1)
WORKDIR /repo

COPY package.json package-lock.json ./
COPY packages/shared-types/package.json packages/shared-types/
COPY packages/design-tokens/package.json packages/design-tokens/
COPY services/whatsapp-engine/package.json services/whatsapp-engine/
COPY apps/dashboard/package.json apps/dashboard/
COPY apps/admin/package.json apps/admin/

RUN npm ci --workspace "apps/$APP" --include-workspace-root=false

FROM deps AS build
ARG APP
WORKDIR /repo
COPY packages packages
COPY apps/$APP apps/$APP

# The API base URL is baked into the client bundle at build time.
ARG NEXT_PUBLIC_API_URL=http://localhost/api/v1
ENV NEXT_PUBLIC_API_URL=$NEXT_PUBLIC_API_URL \
    NEXT_TELEMETRY_DISABLED=1

RUN npm run build --workspace "apps/$APP"

FROM node:22-bookworm-slim AS runtime
ARG APP
ENV NODE_ENV=production \
    NEXT_TELEMETRY_DISABLED=1 \
    PORT=3000 \
    HOSTNAME=0.0.0.0 \
    APP_DIR=/app/apps/${APP}

WORKDIR /app
RUN groupadd --system --gid 10001 elena \
 && useradd --system --uid 10001 --gid elena --home /app elena

# Standalone output includes its own minimal node_modules.
COPY --from=build --chown=elena:elena /repo/apps/$APP/.next/standalone ./
COPY --from=build --chown=elena:elena /repo/apps/$APP/.next/static ./apps/$APP/.next/static
COPY --from=build --chown=elena:elena /repo/apps/$APP/public ./apps/$APP/public

USER elena
EXPOSE 3000

HEALTHCHECK --interval=20s --timeout=3s --start-period=15s --retries=3 \
  CMD node -e "fetch('http://127.0.0.1:3000/').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"

CMD ["sh", "-c", "node \"$APP_DIR/server.js\""]
