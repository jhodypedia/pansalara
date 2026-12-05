//! A bootable service shell.
//!
//! The scheduler, event processor and webhook workers share the same startup
//! contract: resolve config, validate it, connect Postgres and Redis, refuse to
//! start if either is unreachable, expose real probes, and shut down cleanly.
//!
//! Each service supplies only what makes it different (its routes and its work
//! loop); everything else lives here so the four services cannot drift.

use std::sync::Arc;

use anyhow::{Context, Result};
use axum::extract::State;
use axum::routing::get;
use axum::{Json, Router};
use chrono::{DateTime, Utc};
use serde_json::json;
use sqlx::postgres::PgPoolOptions;
use sqlx::PgPool;

use crate::config::Config;
use crate::health;
use crate::telemetry;

#[derive(Clone)]
pub struct ServiceState {
    pub config: Config,
    pub pool: PgPool,
    pub redis: redis::Client,
    pub started_at: DateTime<Utc>,
    pub service_name: String,
}

/// Boots a service with probes only.
///
/// `extra_routes` lets a service attach its own authenticated surface; it is
/// applied before the state is sealed.
pub async fn run<F>(service_name: &str, extra_routes: F) -> Result<()>
where
    F: FnOnce(Router<Arc<ServiceState>>) -> Router<Arc<ServiceState>>,
{
    // `--version` must work without any infrastructure, so an image build can
    // prove it shipped the real binary rather than a placeholder.
    if std::env::args().any(|arg| arg == "--version" || arg == "-V") {
        println!("{service_name} {}", env!("CARGO_PKG_VERSION"));
        return Ok(());
    }

    let config = Config::from_env(service_name)?;
    config.validate()?;

    telemetry::init(&config);

    let pool = PgPoolOptions::new()
        .max_connections(config.database_max_connections)
        .acquire_timeout(std::time::Duration::from_secs(5))
        .connect(&config.database_url)
        .await
        .with_context(|| format!("{service_name}: failed to connect to PostgreSQL"))?;

    let redis_client =
        redis::Client::open(config.redis_url.clone()).context("invalid REDIS_URL")?;

    let mut probe = redis_client
        .get_multiplexed_async_connection()
        .await
        .with_context(|| format!("{service_name}: failed to connect to Redis"))?;
    let _: String = redis::cmd("PING")
        .query_async(&mut probe)
        .await
        .with_context(|| format!("{service_name}: Redis PING failed"))?;
    drop(probe);

    let state = Arc::new(ServiceState {
        config: config.clone(),
        pool,
        redis: redis_client,
        started_at: Utc::now(),
        service_name: service_name.to_string(),
    });

    let probes = Router::new()
        .route("/healthz", get(liveness))
        .route("/readyz", get(readiness))
        .route("/version", get(version));

    let router = extra_routes(Router::new()).merge(probes).with_state(state);

    telemetry::log_startup(&config, json!({ "service": service_name, "phase": 1 }));

    let listener = tokio::net::TcpListener::bind((config.host.as_str(), config.port))
        .await
        .with_context(|| {
            format!(
                "{service_name}: failed to bind {}:{}",
                config.host, config.port
            )
        })?;

    tracing::info!(address = %listener.local_addr()?, service = service_name, "service listening");

    axum::serve(listener, router)
        .with_graceful_shutdown(shutdown_signal())
        .await
        .context("server error")?;

    tracing::info!(service = service_name, "service stopped");
    Ok(())
}

async fn liveness(State(state): State<Arc<ServiceState>>) -> Json<serde_json::Value> {
    Json(json!({
        "status": "ok",
        "service": state.service_name,
        "uptime_s": (Utc::now() - state.started_at).num_seconds(),
    }))
}

async fn readiness(
    State(state): State<Arc<ServiceState>>,
) -> (axum::http::StatusCode, Json<serde_json::Value>) {
    let report = health::readiness(&state.pool, &state.redis).await;

    let status = if report.ready {
        axum::http::StatusCode::OK
    } else {
        axum::http::StatusCode::SERVICE_UNAVAILABLE
    };

    (
        status,
        Json(json!({
            "success": report.ready,
            "data": {
                "status": if report.ready { "ready" } else { "not_ready" },
                "checks": report.checks,
            }
        })),
    )
}

async fn version(State(state): State<Arc<ServiceState>>) -> Json<serde_json::Value> {
    Json(json!({
        "service": state.service_name,
        "version": env!("CARGO_PKG_VERSION"),
        "contract_version": "1.0.0",
    }))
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
