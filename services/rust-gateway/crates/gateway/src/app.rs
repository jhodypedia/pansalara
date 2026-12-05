//! Route assembly and shared state.

use std::sync::Arc;

use axum::extract::State;
use axum::routing::{get, post};
use axum::{Json, Router};
use chrono::{DateTime, Utc};
use elena_shared::health;
use serde::Serialize;
use serde_json::json;
use sqlx::PgPool;

use crate::auth_layer::InternalCaller;

pub struct AppState {
    pub config: elena_shared::config::Config,
    pub pool: PgPool,
    pub redis: redis::Client,
    pub started_at: DateTime<Utc>,
}

pub fn router(state: Arc<AppState>) -> Router {
    // Probes are unauthenticated: an orchestrator must be able to ask before it
    // has credentials, and they expose only status.
    let public = Router::new()
        .route("/healthz", get(liveness))
        .route("/readyz", get(readiness))
        .route("/version", get(version));

    // Everything else is signed.
    //
    // `route_layer` (not `layer`) is deliberate. `layer` also wraps the router's
    // fallback, which would make an unknown path run the auth middleware and
    // answer 401 — turning "this route does not exist" into "authenticate
    // first". Unknown paths must stay 404, and the auth boundary must apply only
    // to routes that actually exist.
    let internal = Router::new()
        .route("/internal/v1/whoami", get(whoami))
        .route("/internal/v1/messages", post(crate::messages::ingest))
        .route("/internal/v1/engine/events", post(crate::events::ingest_events))
        .route_layer(axum::middleware::from_fn_with_state(
            state.clone(),
            crate::auth_layer::require_internal_auth,
        ));

    Router::new()
        .merge(public)
        .merge(internal)
        .layer(axum::middleware::from_fn(crate::body::capture_raw_body))
        .with_state(state)
}

#[derive(Serialize)]
struct LiveResponse {
    status: &'static str,
    service: &'static str,
    uptime_s: i64,
}

async fn liveness(State(state): State<Arc<AppState>>) -> Json<LiveResponse> {
    Json(LiveResponse {
        status: "ok",
        service: "rust-gateway",
        uptime_s: (Utc::now() - state.started_at).num_seconds(),
    })
}

async fn readiness(
    State(state): State<Arc<AppState>>,
) -> (axum::http::StatusCode, Json<serde_json::Value>) {
    let report = health::readiness(&state.pool, &state.redis).await;

    let status = if report.ready {
        axum::http::StatusCode::OK
    } else {
        axum::http::StatusCode::SERVICE_UNAVAILABLE
    };

    let body = json!({
        "success": report.ready,
        "data": {
            "status": if report.ready { "ready" } else { "not_ready" },
            "checks": report.checks,
        }
    });

    (status, Json(body))
}

async fn version() -> Json<serde_json::Value> {
    Json(json!({
        "service": "rust-gateway",
        "version": env!("CARGO_PKG_VERSION"),
        "contract_version": "1.0.0",
    }))
}

/// Echoes the verified caller identity. Exists so the auth boundary can be
/// integration-tested end to end from another service; it performs no work.
async fn whoami(caller: axum::Extension<InternalCaller>) -> Json<serde_json::Value> {
    Json(json!({
        "success": true,
        "data": {
            "key_id": caller.0.key_id,
            "request_id": caller.0.request_id,
            "correlation_id": caller.0.correlation_id,
        }
    }))
}
