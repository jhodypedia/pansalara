# syntax=docker/dockerfile:1.7

# ---------------------------------------------------------------------------
# One image definition for all four Rust binaries.
#
# `SERVICE` selects which workspace member to build and therefore which binary
# ends up in the runtime stage. Building all four from one Dockerfile keeps the
# dependency cache shared and guarantees they are compiled with identical flags.
# ---------------------------------------------------------------------------

# Pinned to the exact toolchain in rust-toolchain.toml so the image cannot drift
# from what the host and CI test. `rust:1.83` was too old: part of the dependency
# graph needs Cargo's edition-2024 support.
FROM rust:1.100.0-bookworm AS build

ARG SERVICE
RUN test -n "$SERVICE" || (echo "SERVICE build arg is required" && exit 1)

WORKDIR /src

# --- Dependency layer ------------------------------------------------------
# Copy manifests plus a throwaway source per crate so `cargo build` resolves and
# compiles the dependency graph once. Editing our own source then only recompiles
# our crates, not the ~200 dependencies.
COPY services/rust-gateway/Cargo.toml services/rust-gateway/Cargo.lock* ./
COPY services/rust-gateway/rust-toolchain.toml ./
COPY services/rust-gateway/crates/shared/Cargo.toml crates/shared/Cargo.toml
COPY services/rust-gateway/crates/gateway/Cargo.toml crates/gateway/Cargo.toml
COPY services/rust-gateway/crates/scheduler/Cargo.toml crates/scheduler/Cargo.toml
COPY services/rust-gateway/crates/events/Cargo.toml crates/events/Cargo.toml
COPY services/rust-gateway/crates/webhooks/Cargo.toml crates/webhooks/Cargo.toml

# `lib.rs` and `main.rs` must both exist and be non-empty for every crate,
# because each crate declares both targets.
RUN for crate in shared gateway scheduler events webhooks; do \
        mkdir -p "crates/$crate/src" \
        && echo "// dependency-cache placeholder" > "crates/$crate/src/lib.rs" \
        && echo "fn main() {}" > "crates/$crate/src/main.rs"; \
    done \
 && cargo build --release --locked -p "elena-$SERVICE"

# --- Real source -----------------------------------------------------------
COPY services/rust-gateway ./

# Touch every source file. Docker preserves the timestamps of the files it
# copies, so the real sources can be *older* than the placeholders created above.
# Cargo's fingerprinting is mtime-based and would then conclude nothing changed,
# shipping the placeholder binary as if it were the service. This was observed:
# the image contained a 404 KB `fn main() {}` stub that answered nothing.
RUN find . -name '*.rs' -exec touch {} +

# sqlx is used without compile-time query macros, so no DATABASE_URL is needed.
ENV SQLX_OFFLINE=true
RUN cargo build --release --locked -p "elena-$SERVICE" \
 && cp "target/release/elena-$SERVICE" /usr/local/bin/service

# Refuse to produce an image whose binary cannot report its own version.
#
# This is the guard for the placeholder bug observed above: `cargo build` can
# decide nothing changed and leave the stub in place. `--version` is handled
# before any dependency is touched, so it succeeds only for the real binary.
RUN test -n "$(/usr/local/bin/service --version)" || \
    (echo "FATAL: built binary is the placeholder, not the service" && exit 1)

# ---------------------------------------------------------------------------
FROM debian:bookworm-slim AS runtime

# TLS roots are required for outbound HTTPS; ca-certificates only.
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl \
 && rm -rf /var/lib/apt/lists/* \
 && groupadd --system --gid 10001 elena \
 && useradd --system --uid 10001 --gid elena --home /nonexistent elena

COPY --from=build /usr/local/bin/service /usr/local/bin/service

USER elena
# The concrete port is set per service by SERVICE_PORT in compose.
EXPOSE 7200

HEALTHCHECK --interval=15s --timeout=3s --start-period=8s --retries=3 \
  CMD curl -fsS "http://127.0.0.1:${SERVICE_PORT:-7200}/healthz" || exit 1

CMD ["/usr/local/bin/service"]
