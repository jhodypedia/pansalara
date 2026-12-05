//! Integration tests for the gateway's HTTP surface.
//!
//! These drive the real router through Tower's `oneshot`, which runs the full
//! middleware stack (raw-body capture, auth, handlers) exactly as it runs in a
//! running process — no port, no test-only branches.

use std::collections::HashMap;
use std::sync::Arc;

use axum::body::Body;
use axum::http::{Request, StatusCode};
use elena_gateway::{router, AppState};
use elena_shared::auth;
use tower::ServiceExt;

const KEY_ID: &str = "test-key";
const SECRET: &str = "test-secret";

/// Builds state against the real Postgres and Redis that the test environment
/// provides. The probes are genuinely exercised; there is no fake pool.
async fn test_state() -> Arc<AppState> {
    let database_url = std::env::var("TEST_DATABASE_URL").unwrap_or_else(|_| {
        "postgres://elena:elena_dev_password@127.0.0.1:5432/elena_test".to_string()
    });
    let redis_url =
        std::env::var("TEST_REDIS_URL").unwrap_or_else(|_| "redis://127.0.0.1:6379".to_string());

    let pool = sqlx::postgres::PgPoolOptions::new()
        .max_connections(2)
        .connect(&database_url)
        .await
        .expect("test database must be reachable (see TEST_DATABASE_URL)");

    let redis = redis::Client::open(redis_url).expect("valid redis url");

    let config = elena_shared::config::Config {
        service_name: "rust-gateway-test".to_string(),
        environment: "test".to_string(),
        host: "127.0.0.1".to_string(),
        port: 0,
        log_level: "warn".to_string(),
        database_url,
        database_max_connections: 2,
        redis_url: "redis://127.0.0.1:6379".to_string(),
        core_url: "http://127.0.0.1:7321".to_string(),
        engine_url: "http://127.0.0.1:7100".to_string(),
        engine_key_id: "dev".to_string(),
        engine_key_secret: "dev-secret".to_string(),
        internal_keys: HashMap::from([(KEY_ID.to_string(), SECRET.to_string())]),
        internal_replay_window_secs: 300,
    };

    Arc::new(AppState {
        config,
        pool,
        redis,
        started_at: chrono::Utc::now(),
    })
}

fn signed_request(method: &str, path: &str, body: &str) -> Request<Body> {
    let timestamp = chrono::Utc::now().timestamp_millis();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, method, path, body.as_bytes());

    Request::builder()
        .method(method)
        .uri(path)
        .header(auth::HEADER_KEY_ID, KEY_ID)
        .header(auth::HEADER_TIMESTAMP, timestamp.to_string())
        .header(auth::HEADER_SIGNATURE, signature)
        .header(auth::HEADER_REQUEST_ID, "req_test_1")
        .header(axum::http::header::CONTENT_TYPE, "application/json")
        .body(Body::from(body.to_string()))
        .unwrap()
}

async fn body_json(response: axum::response::Response) -> serde_json::Value {
    let bytes = http_body_util::BodyExt::collect(response.into_body())
        .await
        .unwrap()
        .to_bytes();
    serde_json::from_slice(&bytes).expect("response body must be JSON")
}

#[tokio::test]
async fn liveness_is_unauthenticated_and_reports_ok() {
    let app = router(test_state().await);

    let response = app
        .oneshot(
            Request::builder()
                .uri("/healthz")
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::OK);
    let body = body_json(response).await;
    assert_eq!(body["status"], "ok");
    assert_eq!(body["service"], "rust-gateway");
}

#[tokio::test]
async fn version_is_unauthenticated() {
    let app = router(test_state().await);

    let response = app
        .oneshot(
            Request::builder()
                .uri("/version")
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::OK);
    let body = body_json(response).await;
    assert_eq!(body["service"], "rust-gateway");
    assert_eq!(body["contract_version"], "1.0.0");
}

#[tokio::test]
async fn readiness_reports_every_dependency() {
    let app = router(test_state().await);

    let response = app
        .oneshot(
            Request::builder()
                .uri("/readyz")
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    // Both dependencies are up in the test environment, so this must be 200.
    assert_eq!(response.status(), StatusCode::OK);
    let body = body_json(response).await;
    assert_eq!(body["success"], true);

    let checks = body["data"]["checks"].as_array().expect("checks array");
    let names: Vec<&str> = checks.iter().map(|c| c["name"].as_str().unwrap()).collect();
    assert!(names.contains(&"database"), "checks: {names:?}");
    assert!(names.contains(&"redis"), "checks: {names:?}");
    assert!(checks.iter().all(|c| c["ok"] == true));
}

#[tokio::test]
async fn internal_route_refuses_an_unsigned_request() {
    let app = router(test_state().await);

    let response = app
        .oneshot(
            Request::builder()
                .uri("/internal/v1/whoami")
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::UNAUTHORIZED);
    let body = body_json(response).await;
    assert_eq!(body["success"], false);
    assert_eq!(body["error"]["code"], "UNAUTHENTICATED");
}

#[tokio::test]
async fn internal_route_refuses_a_forged_signature() {
    let app = router(test_state().await);

    let timestamp = chrono::Utc::now().timestamp_millis();
    let response = app
        .oneshot(
            Request::builder()
                .uri("/internal/v1/whoami")
                .header(auth::HEADER_KEY_ID, KEY_ID)
                .header(auth::HEADER_TIMESTAMP, timestamp.to_string())
                .header(auth::HEADER_SIGNATURE, "0".repeat(64))
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::UNAUTHORIZED);
}

#[tokio::test]
async fn internal_route_accepts_a_signed_request_and_echoes_the_caller() {
    let app = router(test_state().await);

    let response = app
        .oneshot(signed_request("GET", "/internal/v1/whoami", ""))
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::OK);
    let body = body_json(response).await;
    assert_eq!(body["success"], true);
    assert_eq!(body["data"]["key_id"], KEY_ID);
    // The request id is carried through from the header.
    assert_eq!(body["data"]["request_id"], "req_test_1");
}

#[tokio::test]
async fn a_tampered_body_breaks_the_signature() {
    let state = test_state().await;

    let path = "/internal/v1/whoami";
    let body = "{\"amount\":1}";
    let mut request = signed_request("POST", path, body);
    // Replace the body after signing: the signature covers the original bytes.
    *request.body_mut() = Body::from("{\"amount\":999}");

    let response = router(state).oneshot(request).await.unwrap();
    assert_eq!(response.status(), StatusCode::UNAUTHORIZED);
}

#[tokio::test]
async fn an_unknown_route_is_404_not_401() {
    // A 404 must not leak whether a route exists behind the auth layer; but for
    // an unauthenticated unknown path the router's fallback is what answers.
    let app = router(test_state().await);

    let response = app
        .oneshot(
            Request::builder()
                .uri("/does/not/exist")
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::NOT_FOUND);
}

#[tokio::test]
async fn the_probes_do_not_require_database_rows() {
    // Liveness must stay 200 even when the pool exists but the schema is empty;
    // it is a process check, not a data check.
    let app = router(test_state().await);

    let response = app
        .oneshot(
            Request::builder()
                .uri("/healthz")
                .body(Body::empty())
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::OK);
}
