//! Integration tests for engine event ingestion.
//!
//! These drive the real router over real HTTP against the real Postgres and
//! Redis the environment provides. The engine is a stand-in HTTP server, and so
//! is the Laravel control plane: the interesting properties here are the ones
//! that live in *this* service — deduplication, sequence handling, the failure
//! classification of a stale batch, and the fact that a status event is
//! forwarded rather than written locally.
//!
//! What is deliberately not asserted: that WhatsApp delivered anything. That
//! needs a paired device and a closed observation entry, and claiming it here
//! would be the exact fabrication the ledger exists to prevent.

use std::collections::HashMap;
use std::sync::Arc;

use axum::body::Body;
use axum::http::{Request, StatusCode};
use axum::routing::post;
use axum::{Json, Router};
use elena_gateway::{router, AppState};
use elena_shared::auth;
use serde_json::{json, Value};
use sqlx::PgPool;
use tower::ServiceExt;
use uuid::Uuid;

/// What the stand-in core was sent, in order.
type CoreCalls = Arc<tokio::sync::Mutex<Vec<(String, Value)>>>;

const KEY_ID: &str = "event-test-key";
const SECRET: &str = "event-test-secret";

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

async fn app_state(core_url: String) -> Arc<AppState> {
    let mut config = elena_shared::config::Config::from_lookup("rust-gateway", |key| match key {
        "DATABASE_URL" => Some(database_url()),
        "REDIS_URL" => Some(redis_url()),
        "CORE_URL" => Some(core_url.clone()),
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

/// A stand-in for Laravel's internal surface, capturing what it was sent.
async fn spawn_core() -> (String, CoreCalls) {
    let calls: CoreCalls = Arc::new(tokio::sync::Mutex::new(Vec::new()));
    let state = calls.clone();

    let app = Router::new()
        .route(
            "/api/internal/v1/messages/status",
            post(
                |axum::extract::State(calls): axum::extract::State<CoreCalls>,
                 body: axum::extract::Json<Value>| async move {
                    calls.lock().await.push(("status".to_string(), body.0));
                    (StatusCode::ACCEPTED, Json(json!({ "success": true })))
                },
            ),
        )
        .route(
            "/api/internal/v1/messages/inbound",
            post(
                |axum::extract::State(calls): axum::extract::State<CoreCalls>,
                 body: axum::extract::Json<Value>| async move {
                    calls.lock().await.push(("inbound".to_string(), body.0));
                    (StatusCode::ACCEPTED, Json(json!({ "success": true })))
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

struct Fixture {
    /// Kept for diagnostics: a failing assertion about a device is much easier to
    /// trace when the fixture's tenant can be looked up.
    #[allow(dead_code)]
    tenant_id: Uuid,
    device_id: Uuid,
    device_key: String,
    message_id: Uuid,
}

async fn fixture(pool: &PgPool) -> Fixture {
    let tenant_id = Uuid::now_v7();
    let device_id = Uuid::now_v7();
    let message_id = Uuid::now_v7();
    let device_key = format!("devkey_{}", Uuid::now_v7().simple());

    let mut connection = pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();

    sqlx::query(
        "INSERT INTO tenants (id, public_id, name, slug, timezone, locale, settings, status, created_at, updated_at)
         VALUES ($1, $2, 'Event test', $3, 'UTC', 'en', '{}'::jsonb, 'ACTIVE', now(), now())",
    )
    .bind(tenant_id)
    .bind(format!("ten_{}", tenant_id.simple()))
    .bind(format!("ev-{}", tenant_id.simple()))
    .execute(&mut *connection)
    .await
    .unwrap();

    sqlx::query(
        "INSERT INTO whatsapp_devices (
            id, tenant_id, public_id, engine_device_key, name, status, auth_state,
            default_delay_ms, daily_quota, last_status_change_at, metadata, created_at, updated_at
         ) VALUES ($1, $2, $3, $4, 'Event device', 'CONNECTED', 'AUTHENTICATED',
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
        device_key,
        message_id,
    }
}

fn status_batch(fixture: &Fixture, seq: i64, event_id: &str, status: &str) -> String {
    json!({
        "device_id": fixture.device_key,
        "event_seq": seq,
        "events": [{
            "event_id": event_id,
            "type": "message.status",
            "device_id": fixture.device_key,
            "occurred_at": "2026-12-05T10:00:00Z",
            "commandId": format!("cmd-{}", fixture.message_id.simple()),
            "engineMessageId": "wamid.EVENT1",
            "status": status,
            "failureClass": null,
            "errorCode": null,
            "errorMessage": null,
        }],
    })
    .to_string()
}

fn inbound_batch(fixture: &Fixture, seq: i64, event_id: &str) -> String {
    json!({
        "device_id": fixture.device_key,
        "event_seq": seq,
        "events": [{
            "event_id": event_id,
            "type": "message.received",
            "device_id": fixture.device_key,
            "occurred_at": "2026-12-05T10:00:00Z",
            "remoteJid": "15559876543@s.whatsapp.net",
            "fromMe": false,
            "engineMessageId": "wamid.INBOUND1",
            "contentType": "text",
            "text": "hello back",
            "caption": null,
            "pushName": "Alice",
            "qr_payload": "2@SENSITIVE-LOGIN-TOKEN",
        }],
    })
    .to_string()
}

async fn device_event_count(pool: &PgPool, device_id: Uuid) -> i64 {
    let mut connection = pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();

    sqlx::query_scalar::<_, i64>(
        "SELECT count(*) FROM whatsapp_device_events WHERE device_id = $1",
    )
    .bind(device_id)
    .fetch_one(&mut *connection)
    .await
    .unwrap()
}

#[tokio::test]
async fn a_status_event_is_forwarded_to_the_core_not_written_locally() {
    let (core_url, calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;
    let app = router(state.clone());

    // A sequence far above anything a previous test used, so the watermark from
    // an earlier run cannot make this batch look stale.
    let seq = chrono::Utc::now().timestamp_millis();

    // The event id must be unique per run. `whatsapp_device_events` deduplicates on
    // it, so a fixed id would make the *second* run of this test against the same
    // database look like a redelivery and count zero applied.
    let event_id = format!("evt_status_{}", Uuid::now_v7());

    let response = app
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &status_batch(&fixture, seq, &event_id, "SENT"),
        ))
        .await
        .unwrap();

    let status = response.status();
    let body = body_json(response).await;
    assert_eq!(status, StatusCode::ACCEPTED, "body: {body}");
    assert_eq!(body["data"]["applied"], 1);
    assert_eq!(body["data"]["forwarded"], 1);

    let forwarded = calls.lock().await.clone();
    assert_eq!(forwarded.len(), 1);
    assert_eq!(forwarded[0].0, "status");
    assert_eq!(forwarded[0].1["status"], "SENT");
    assert_eq!(forwarded[0].1["engine_message_id"], "wamid.EVENT1");

    // The gateway did not touch `messages.status`: Laravel is the only writer.
    let mut connection = state.pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();
    let status: String = sqlx::query_scalar("SELECT status FROM messages WHERE id = $1")
        .bind(fixture.message_id)
        .fetch_one(&mut *connection)
        .await
        .unwrap();
    assert_eq!(status, "QUEUED");
}

#[tokio::test]
async fn a_duplicate_event_id_is_recorded_once() {
    let (core_url, calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;
    let seq = chrono::Utc::now().timestamp_millis();
    let event_id = format!("evt_dup_{}", Uuid::now_v7().simple());

    let first = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &status_batch(&fixture, seq, &event_id, "SENT"),
        ))
        .await
        .unwrap();
    assert_eq!(body_json(first).await["data"]["applied"], 1);

    let second = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &status_batch(&fixture, seq + 1, &event_id, "SENT"),
        ))
        .await
        .unwrap();

    let body = body_json(second).await;
    assert_eq!(body["data"]["applied"], 0);
    assert_eq!(body["data"]["duplicates"], 1);

    assert_eq!(device_event_count(&state.pool, fixture.device_id).await, 1);
    assert_eq!(calls.lock().await.len(), 1, "a duplicate must not be re-forwarded");
}

#[tokio::test]
async fn a_stale_batch_is_acknowledged_and_dropped() {
    let (core_url, calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;
    let seq = chrono::Utc::now().timestamp_millis();

    router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &status_batch(&fixture, seq, &format!("evt_a_{}", Uuid::now_v7()), "SENT"),
        ))
        .await
        .unwrap();

    let stale = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &status_batch(&fixture, seq - 5, &format!("evt_b_{}", Uuid::now_v7()), "SENT"),
        ))
        .await
        .unwrap();

    // 202, not an error: the batch is genuinely stale, and a 4xx would make the
    // engine retry something that can never succeed.
    assert_eq!(stale.status(), StatusCode::ACCEPTED);
    let body = body_json(stale).await;
    assert_eq!(body["data"]["duplicate"], true);
    assert_eq!(body["data"]["reason"], "stale_sequence");

    assert_eq!(calls.lock().await.len(), 1);
}

#[tokio::test]
async fn an_inbound_message_is_forwarded_with_its_device_key() {
    let (core_url, calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &inbound_batch(
                &fixture,
                chrono::Utc::now().timestamp_millis(),
                &format!("evt_in_{}", Uuid::now_v7()),
            ),
        ))
        .await
        .unwrap();

    assert_eq!(response.status(), StatusCode::ACCEPTED);

    let forwarded = calls.lock().await.clone();
    assert_eq!(forwarded.len(), 1);
    assert_eq!(forwarded[0].0, "inbound");
    assert_eq!(forwarded[0].1["device_key"], fixture.device_key);
    assert_eq!(forwarded[0].1["remote_jid"], "15559876543@s.whatsapp.net");
    assert_eq!(forwarded[0].1["text"], "hello back");
    assert_eq!(forwarded[0].1["contact_name"], "Alice");
}

#[tokio::test]
async fn a_stored_event_never_contains_a_qr_payload() {
    let (core_url, _calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;

    router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &inbound_batch(
                &fixture,
                chrono::Utc::now().timestamp_millis(),
                &format!("evt_qr_{}", Uuid::now_v7()),
            ),
        ))
        .await
        .unwrap();

    let mut connection = state.pool.acquire().await.unwrap();
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', false)")
        .execute(&mut *connection)
        .await
        .unwrap();

    let payload: Value = sqlx::query_scalar(
        "SELECT payload FROM whatsapp_device_events WHERE device_id = $1 ORDER BY occurred_at DESC LIMIT 1",
    )
    .bind(fixture.device_id)
    .fetch_one(&mut *connection)
    .await
    .unwrap();

    // A QR string is a live login credential for the customer's account. It must
    // not survive into the feed even if the engine one day forwards it.
    assert!(payload.get("qr_payload").is_none());
    assert!(!payload.to_string().contains("SENSITIVE-LOGIN-TOKEN"));
}

#[tokio::test]
async fn an_event_for_an_unknown_device_is_acknowledged_without_a_row() {
    let (core_url, calls) = spawn_core().await;
    let state = app_state(core_url).await;

    let batch = json!({
        "device_id": "devkey_does_not_exist",
        "event_seq": chrono::Utc::now().timestamp_millis(),
        "events": [{
            "event_id": format!("evt_unknown_{}", Uuid::now_v7()),
            "type": "message.status",
            "device_id": "devkey_does_not_exist",
            "engine_message_id": "wamid.X",
            "status": "SENT",
        }],
    })
    .to_string();

    let response = router(state.clone())
        .oneshot(signed_request("/internal/v1/engine/events", &batch))
        .await
        .unwrap();

    // The engine cannot fix this, so retrying would gain nothing. It is
    // acknowledged and nothing is forwarded.
    assert_eq!(response.status(), StatusCode::ACCEPTED);
    assert_eq!(calls.lock().await.len(), 0);
}

#[tokio::test]
async fn an_unsigned_batch_is_refused() {
    let (core_url, _calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;

    let request = Request::builder()
        .method("POST")
        .uri("/internal/v1/engine/events")
        .header(axum::http::header::CONTENT_TYPE, "application/json")
        .body(Body::from(status_batch(
            &fixture,
            chrono::Utc::now().timestamp_millis(),
            &format!("evt_unsigned_{}", Uuid::now_v7()),
            "SENT",
        )))
        .unwrap();

    let response = router(state.clone()).oneshot(request).await.unwrap();

    assert_eq!(response.status(), StatusCode::UNAUTHORIZED);
}

#[tokio::test]
async fn a_batch_mixing_devices_is_refused() {
    let (core_url, _calls) = spawn_core().await;
    let state = app_state(core_url).await;
    let fixture = fixture(&state.pool).await;

    let mut batch: Value =
        serde_json::from_str(&status_batch(&fixture, 1, "evt_mixed", "SENT")).unwrap();
    batch["events"][0]["device_id"] = json!("devkey_somewhere_else");

    let response = router(state.clone())
        .oneshot(signed_request(
            "/internal/v1/engine/events",
            &batch.to_string(),
        ))
        .await
        .unwrap();

    // The sequence check is per device, so a mixed batch would make it
    // meaningless. Refusing is the only honest answer.
    assert_eq!(response.status(), StatusCode::UNPROCESSABLE_ENTITY);
}
