//! Integration tests for message intent ingestion.
//!
//! These drive the real router, the real auth layer, and the real Postgres and
//! Redis the test environment provides. The engine is a small local HTTP server
//! that speaks the documented send contract, so the dispatch path — including the
//! signed call out — is exercised end to end rather than mocked at a seam.
//!
//! What is deliberately *not* tested here: whether WhatsApp accepted the message.
//! That requires a paired device, which this environment does not have, and
//! faking it would mean asserting a transmission that never happened. These tests
//! assert what the platform claims, which is exactly what the ledger demands.

use std::collections::HashMap;
use std::sync::Arc;

use axum::body::Body;
use axum::extract::State;
use axum::http::{Request, StatusCode};
use axum::routing::post;
use axum::{Json, Router};
use elena_gateway::{router, AppState};
use elena_shared::auth;
use serde_json::{json, Value};
use sqlx::PgPool;
use tower::ServiceExt;
use uuid::Uuid;

const KEY_ID: &str = "test-key";
const SECRET: &str = "test-secret";

/// How the stand-in engine answers the next send.
#[derive(Clone)]
enum EngineBehaviour {
    /// Documented success: `202` with a message id.
    Accept,
    /// `202` without a message id — the documented return did not materialise.
    AcceptWithoutId,
    /// A documented refusal before transmission.
    Refuse,
    /// A 500, which may have happened after the message left.
    Fail500,
}

#[derive(Clone)]
struct EngineState {
    behaviour: EngineBehaviour,
    calls: Arc<tokio::sync::Mutex<Vec<Value>>>,
}

fn database_url() -> String {
    std::env::var("TEST_DATABASE_URL")
        .unwrap_or_else(|_| "postgres://elena:elena_dev_password@127.0.0.1:5432/elena_test".into())
}

fn redis_url() -> String {
    std::env::var("TEST_REDIS_URL").unwrap_or_else(|_| "redis://127.0.0.1:6379".into())
}

async fn test_pool() -> PgPool {
    sqlx::postgres::PgPoolOptions::new()
        .max_connections(2)
        .connect(&database_url())
        .await
        .expect("test database must be reachable")
}

async fn app_state(engine_url: String) -> Arc<AppState> {
    let mut config = elena_shared::config::Config::from_lookup("rust-gateway", |key| match key {
        "DATABASE_URL" => Some(database_url()),
        "REDIS_URL" => Some(redis_url()),
        "ENGINE_URL" => Some(engine_url.clone()),
        "ENGINE_KEY_ID" => Some(KEY_ID.to_string()),
        "ENGINE_KEY_SECRET" => Some(SECRET.to_string()),
        "ELENA_INTERNAL_KEY_ID" => Some(KEY_ID.to_string()),
        "ELENA_INTERNAL_KEY_SECRET" => Some(SECRET.to_string()),
        _ => std::env::var(key).ok(),
    })
    .expect("config must resolve");

    config.internal_keys = HashMap::from([(KEY_ID.to_string(), SECRET.to_string())]);

    let pool = test_pool().await;

    let redis = redis::Client::open(config.redis_url.clone()).expect("redis url");

    Arc::new(AppState {
        config,
        pool,
        redis,
        started_at: chrono::Utc::now(),
    })
}

/// A stand-in engine that implements the documented send route.
async fn spawn_engine(behaviour: EngineBehaviour) -> (String, Arc<tokio::sync::Mutex<Vec<Value>>>) {
    let calls = Arc::new(tokio::sync::Mutex::new(Vec::new()));
    let state = EngineState {
        behaviour,
        calls: calls.clone(),
    };

    let app = Router::new()
        .route(
            "/engine/v1/devices/:deviceId/send",
            post(
                |State(state): State<EngineState>, body: axum::extract::Json<Value>| async move {
                    state.calls.lock().await.push(body.0);

                    match state.behaviour {
                        EngineBehaviour::Accept => (
                            StatusCode::ACCEPTED,
                            Json(json!({
                                "command_id": "cmd",
                                "engine_message_id": "wamid.TEST123",
                                "accepted": true
                            })),
                        ),
                        EngineBehaviour::AcceptWithoutId => (
                            StatusCode::ACCEPTED,
                            Json(json!({ "command_id": "cmd", "accepted": true })),
                        ),
                        EngineBehaviour::Refuse => (
                            StatusCode::UNPROCESSABLE_ENTITY,
                            Json(json!({
                                "error": "unsupported_capability",
                                "capability": "media_send",
                                "message": "Media is unavailable."
                            })),
                        ),
                        EngineBehaviour::Fail500 => (
                            StatusCode::INTERNAL_SERVER_ERROR,
                            Json(json!({ "error": "internal_error", "message": "boom" })),
                        ),
                    }
                },
            ),
        )
        .with_state(state);

    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();

    tokio::spawn(async move {
        axum::serve(listener, app).await.unwrap();
    });

    (format!("http://{address}"), calls)
}

fn signed_request(path: &str, body: &str) -> Request<Body> {
    let timestamp = chrono::Utc::now().timestamp_millis();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", path, body.as_bytes());

    Request::builder()
        .method("POST")
        .uri(path)
        .header(auth::HEADER_KEY_ID, KEY_ID)
        .header(auth::HEADER_TIMESTAMP, timestamp.to_string())
        .header(auth::HEADER_SIGNATURE, signature)
        .header(axum::http::header::CONTENT_TYPE, "application/json")
        .body(Body::from(body.to_string()))
        .unwrap()
}

async fn body_json(response: axum::response::Response) -> Value {
    let bytes = http_body_util::BodyExt::collect(response.into_body())
        .await
        .unwrap()
        .to_bytes();
    serde_json::from_slice(&bytes).unwrap_or(Value::Null)
}

/// A tenant, a connected device, and a queued message — the minimum the gateway
/// needs to accept an intent.
struct Fixture {
    tenant_id: Uuid,
    device_id: Uuid,
    message_id: Uuid,
    device_key: String,
}

async fn fixture(pool: &PgPool) -> Fixture {
    let tenant_id = Uuid::now_v7();
    let device_id = Uuid::now_v7();
    let message_id = Uuid::now_v7();
    let device_key = format!("devkey_{}", Uuid::now_v7().simple());
    let tenant_public = format!("ten_{}", tenant_id.simple());

    let mut connection = pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();

    sqlx::query(
        "INSERT INTO tenants (id, public_id, name, slug, timezone, locale, settings, status, created_at, updated_at)
         VALUES ($1, $2, 'Gateway test', $3, 'UTC', 'en', '{}'::jsonb, 'ACTIVE', now(), now())",
    )
    .bind(tenant_id)
    .bind(&tenant_public)
    .bind(format!("gw-{}", tenant_id.simple()))
    .execute(&mut *connection)
    .await
    .unwrap();

    sqlx::query(
        "INSERT INTO whatsapp_devices (
            id, tenant_id, public_id, engine_device_key, name, status, auth_state,
            default_delay_ms, daily_quota, last_status_change_at, metadata, created_at, updated_at
         ) VALUES ($1, $2, $3, $4, 'Gateway device', 'CONNECTED', 'AUTHENTICATED',
            15000, 1000, now(), '{}'::jsonb, now(), now())",
    )
    .bind(device_id)
    .bind(tenant_id)
    .bind(format!("dev_{}", device_id.simple()))
    .bind(&device_key)
    .execute(&mut *connection)
    .await
    .unwrap();

    sqlx::query(
        "INSERT INTO messages (
            id, tenant_id, public_id, device_id, direction, channel, type, status,
            to_jid, to_phone_e164, body_text, payload, command_id, correlation_id,
            queued_at, created_at, updated_at
         ) VALUES ($1, $2, $3, $4, 'OUT', 'whatsapp', 'text', 'QUEUED',
            '15551234567@s.whatsapp.net', '+15551234567', 'hello', '{\"type\":\"text\"}'::jsonb,
            $5, $6, now(), now(), now())",
    )
    .bind(message_id)
    .bind(tenant_id)
    .bind(format!("msg_{}", message_id.simple()))
    .bind(device_id)
    .bind(format!("cmd-{}", message_id.simple()))
    .bind(format!("corr-{}", message_id.simple()))
    .execute(&mut *connection)
    .await
    .unwrap();

    Fixture {
        tenant_id,
        device_id,
        message_id,
        device_key,
    }
}

fn intent(fixture: &Fixture, command_id: &str) -> String {
    json!({
        "command_id": command_id,
        "message_id": fixture.message_id,
        "tenant_id": fixture.tenant_id,
        "device_id": fixture.device_id,
        "device_key": fixture.device_key,
        "to": "15551234567@s.whatsapp.net",
        "type": "text",
        "body_text": "hello",
        "payload": { "type": "text", "text": "hello" },
        "correlation_id": "corr-test",
    })
    .to_string()
}

async fn attempt_row(pool: &PgPool, command_id: &str) -> Option<(String, Option<String>, Option<String>)> {
    let mut connection = pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();

    sqlx::query_as::<_, (String, Option<String>, Option<String>)>(
        "SELECT status, engine_message_id, failure_class FROM dispatch_attempts WHERE command_id = $1",
    )
    .bind(command_id)
    .fetch_optional(&mut *connection)
    .await
    .unwrap()
}

#[tokio::test]
async fn a_documented_acceptance_records_sent_and_one_attempt() {
    let (engine_url, calls) = spawn_engine(EngineBehaviour::Accept).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let command_id = format!("cmd-ok-{}", Uuid::now_v7());
    let app = router(state.clone());

    let response = app
        .oneshot(signed_request(
            "/internal/v1/messages",
            &intent(&fixture, &command_id),
        ))
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::ACCEPTED);
    let body = body_json(response).await;
    assert_eq!(body["data"]["outcome"], "SENT");
    assert_eq!(body["data"]["engine_message_id"], "wamid.TEST123");

    let row = attempt_row(&state.pool, &command_id).await.expect("attempt");
    assert_eq!(row.0, "COMPLETED");
    assert_eq!(row.1.as_deref(), Some("wamid.TEST123"));

    assert_eq!(calls.lock().await.len(), 1);
}

#[tokio::test]
async fn a_replayed_command_id_returns_the_first_outcome_and_does_not_send_again() {
    let (engine_url, calls) = spawn_engine(EngineBehaviour::Accept).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let command_id = format!("cmd-replay-{}", Uuid::now_v7());

    for _ in 0..2 {
        let response = router(state.clone())
            .oneshot(signed_request(
                "/internal/v1/messages",
                &intent(&fixture, &command_id),
            ))
            .await
            .unwrap();

        assert_eq!(response.status(), StatusCode::ACCEPTED);
        let body = body_json(response).await;
        assert_eq!(body["data"]["outcome"], "SENT");
    }

    // The whole point: the engine was called once, not twice.
    assert_eq!(
        calls.lock().await.len(),
        1,
        "a replayed command id must not reach the engine a second time"
    );
}

#[tokio::test]
async fn an_acceptance_without_a_message_id_is_unknown_not_sent() {
    let (engine_url, _calls) = spawn_engine(EngineBehaviour::AcceptWithoutId).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let command_id = format!("cmd-noid-{}", Uuid::now_v7());

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/messages",
            &intent(&fixture, &command_id),
        ))
        .await
        .unwrap();

    // 202, not an error: the request was accepted and the outcome is unknown.
    assert_eq!(response.status(), StatusCode::ACCEPTED);
    let body = body_json(response).await;
    assert_eq!(body["data"]["outcome"], "UNKNOWN");

    let row = attempt_row(&state.pool, &command_id).await.expect("attempt");
    assert_eq!(row.0, "UNKNOWN");
    assert_eq!(row.2.as_deref(), Some("AMBIGUOUS"));
}

#[tokio::test]
async fn an_engine_failure_is_unknown_and_never_retried() {
    let (engine_url, calls) = spawn_engine(EngineBehaviour::Fail500).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let command_id = format!("cmd-500-{}", Uuid::now_v7());

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/messages",
            &intent(&fixture, &command_id),
        ))
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::ACCEPTED);
    let body = body_json(response).await;
    assert_eq!(body["data"]["outcome"], "UNKNOWN");

    let row = attempt_row(&state.pool, &command_id).await.expect("attempt");
    assert_eq!(row.0, "UNKNOWN");
    assert_eq!(row.2.as_deref(), Some("AMBIGUOUS"));

    // One call. The gateway does not retry an ambiguous outcome.
    assert_eq!(calls.lock().await.len(), 1);
}

#[tokio::test]
async fn a_documented_refusal_is_failed_with_pre_transmission_class() {
    let (engine_url, _calls) = spawn_engine(EngineBehaviour::Refuse).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let command_id = format!("cmd-refuse-{}", Uuid::now_v7());

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/messages",
            &intent(&fixture, &command_id),
        ))
        .await
        .unwrap();

    // The stand-in engine refuses with `unsupported_capability`, so the mapped
    // code is the permanent one — a retry could never help.
    assert_eq!(response.status(), StatusCode::UNPROCESSABLE_ENTITY);
    let body = body_json(response).await;
    assert_eq!(body["error"]["code"], "UNSUPPORTED_CAPABILITY");

    let row = attempt_row(&state.pool, &command_id).await.expect("attempt");
    assert_eq!(row.0, "FAILED");
    assert_eq!(row.2.as_deref(), Some("PRE_TRANSMISSION"));
}

#[tokio::test]
async fn a_device_that_is_not_connected_is_refused_before_any_attempt_is_recorded() {
    let (engine_url, calls) = spawn_engine(EngineBehaviour::Accept).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    // Take the device down after the fixture created it.
    let mut connection = state.pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();
    sqlx::query("UPDATE whatsapp_devices SET status = 'DISCONNECTED' WHERE id = $1")
        .bind(fixture.device_id)
        .execute(&mut *connection)
        .await
        .unwrap();
    drop(connection);

    let command_id = format!("cmd-offline-{}", Uuid::now_v7());

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/messages",
            &intent(&fixture, &command_id),
        ))
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::CONFLICT);

    // No attempt row: nothing was attempted, so there is nothing to reconcile.
    assert!(attempt_row(&state.pool, &command_id).await.is_none());
    assert_eq!(calls.lock().await.len(), 0);
}

#[tokio::test]
async fn an_unsigned_intent_is_rejected() {
    let (engine_url, _calls) = spawn_engine(EngineBehaviour::Accept).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let response = router(state.clone())
        .oneshot(
            Request::builder()
                .method("POST")
                .uri("/internal/v1/messages")
                .header(axum::http::header::CONTENT_TYPE, "application/json")
                .body(Body::from(intent(&fixture, "cmd-unsigned")))
                .unwrap(),
        )
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::UNAUTHORIZED);
}

#[tokio::test]
async fn an_unsupported_message_type_is_refused_without_calling_the_engine() {
    let (engine_url, calls) = spawn_engine(EngineBehaviour::Accept).await;
    let state = app_state(engine_url).await;
    let fixture = fixture(&state.pool).await;

    let command_id = format!("cmd-sticker-{}", Uuid::now_v7());

    let mut body: Value = serde_json::from_str(&intent(&fixture, &command_id)).unwrap();
    body["type"] = json!("sticker");
    body["payload"] = json!({ "type": "sticker" });

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/messages",
            &body.to_string(),
        ))
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::CONFLICT);
    assert_eq!(calls.lock().await.len(), 0);
}
