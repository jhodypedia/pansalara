//! The Elena gateway.
//!
//! Responsibilities (Phase 1: skeleton + real infrastructure wiring):
//!  - internal HTTP surface for Laravel (signed requests only)
//!  - liveness / readiness / version probes
//!  - dispatch commands to the WhatsApp engine (Phase 5/6)
//!
//! Phase 1 exposes the health surface and the auth boundary with real
//! behaviour. Domain routes are added per phase; nothing here answers a success
//! for work it does not do.

use std::sync::Arc;

use anyhow::{Context, Result};
use elena_shared::{config::Config, health, telemetry};
use sqlx::postgres::PgPoolOptions;

use elena_gateway::{app, AppState};

#[tokio::main]
async fn main() -> Result<()> {
    // This must be answered before any dependency is touched, so an image build
    // can verify it contains the real binary.
    if std::env::args().any(|arg| arg == "--version" || arg == "-V") {
        println!("rust-gateway {}", env!("CARGO_PKG_VERSION"));
        return Ok(());
    }

    let config = Config::from_env("rust-gateway")?;
    config.validate()?;

    telemetry::init(&config);

    let pool = PgPoolOptions::new()
        .max_connections(config.database_max_connections)
        .acquire_timeout(std::time::Duration::from_secs(5))
        .connect(&config.database_url)
        .await
        .context("failed to connect to PostgreSQL")?;

    let redis_client =
        redis::Client::open(config.redis_url.clone()).context("invalid REDIS_URL")?;

    // Fail fast if Redis is unreachable at boot: a gateway that cannot enqueue
    // would accept work it can never perform.
    let mut redis_probe = redis_client
        .get_multiplexed_async_connection()
        .await
        .context("failed to connect to Redis")?;
    let _: String = redis::cmd("PING")
        .query_async(&mut redis_probe)
        .await
        .context("Redis PING failed")?;
    drop(redis_probe);

    let readiness = health::readiness(&pool, &redis_client).await;
    telemetry::log_startup(
        &config,
        serde_json::json!({
            "database": readiness.checks.iter().find(|c| c.name == "database").map(|c| c.ok),
            "redis": readiness.checks.iter().find(|c| c.name == "redis").map(|c| c.ok),
        }),
    );

    let state = Arc::new(AppState {
        config: config.clone(),
        pool,
        redis: redis_client,
        started_at: chrono::Utc::now(),
    });

    let listener = tokio::net::TcpListener::bind((config.host.as_str(), config.port))
        .await
        .with_context(|| format!("failed to bind {}:{}", config.host, config.port))?;

    tracing::info!(address = %listener.local_addr()?, "gateway listening");

    axum::serve(listener, app::router(state))
        .with_graceful_shutdown(shutdown_signal())
        .await
        .context("server error")?;

    tracing::info!("gateway stopped");
    Ok(())
}

async fn shutdown_signal() {
    let ctrl_c = async {
        tokio::signal::ctrl_c().await.expect("ctrl-c handler");
    };

    #[cfg(unix)]
    let terminate = async {
        tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
            .expect("SIGTERM handler")
            .recv()
            .await;
    };

    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();

    tokio::select! {
        _ = ctrl_c => tracing::info!("received SIGINT"),
        _ = terminate => tracing::info!("received SIGTERM"),
    }
}
