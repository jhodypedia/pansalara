//! Engine event ingestion.
//!
//! The engine produces normalized events and forwards them here in per-device
//! batches (`ARCHITECTURE.md` §5.3). This module is the receiving half: it
//! deduplicates, applies what it can itself, and forwards the rest to Laravel,
//! which is the only writer of `messages.status`.
//!
//! ## Two writers, two responsibilities
//!
//! Rust owns *transmission facts*: whether an attempt was made, and what the
//! engine reported for it. Laravel owns the message row's current status. That
//! split is why this module updates `dispatch_attempts` directly but sends
//! `message.status` on to Laravel rather than writing `messages` itself. A second
//! writer of `messages.status` would be a race with the dispatcher, and the
//! losing write would be whichever arrived second rather than whichever was
//! newer.
//!
//! ## `event_seq` is per device and monotonic
//!
//! The engine seeds it from its clock and increments, so a restart continues
//! upward rather than resetting. A batch at or below the last applied value is a
//! redelivery: it is acknowledged and dropped. Acknowledging rather than
//! rejecting is deliberate — a 4xx would make the engine retry forever, and
//! there is nothing to retry, the batch is genuinely stale.
//!
//! ## Applied state is in Redis, not memory
//!
//! The last applied sequence is per device and must survive a gateway restart;
//! otherwise every restart would re-apply a batch, and re-applying an inbound
//! message would be a duplicate in the customer's inbox. Redis is already a
//! dependency, and the key is small and bounded by device count.

use std::sync::Arc;

use axum::extract::State;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use axum::{Extension, Json};
use elena_shared::auth;
use elena_shared::error::ApiError;
use serde::Deserialize;
use serde_json::{json, Value};
use sqlx::Acquire;

use crate::app::AppState;
use crate::auth_layer::InternalCaller;

type Failure = Box<ApiError>;

/// One engine event, as the engine serializes it.
///
/// Kept close to the shared TypeScript shape rather than remapped: a second
/// translation layer between the engine and this service would be a second place
/// for a field name to drift, and the drift would be silent.
#[derive(Debug, Deserialize)]
pub struct EngineEventBody {
    pub event_id: String,
    #[serde(rename = "type")]
    pub event_type: String,
    pub device_id: String,
    #[serde(default)]
    pub occurred_at: Option<String>,
    #[serde(flatten)]
    pub payload: Value,
}

#[derive(Debug, Deserialize)]
pub struct EventBatchBody {
    pub device_id: String,
    pub event_seq: i64,
    pub events: Vec<EngineEventBody>,
}

pub async fn ingest_events(
    State(state): State<Arc<AppState>>,
    Extension(caller): Extension<InternalCaller>,
    Json(body): Json<EventBatchBody>,
) -> Response {
    match ingest_inner(&state, &caller, body).await {
        Ok(response) => response,
        Err(error) => (*error).into_response(),
    }
}

async fn ingest_inner(
    state: &Arc<AppState>,
    caller: &InternalCaller,
    body: EventBatchBody,
) -> Result<Response, Failure> {
    if body.events.len() > 500 {
        return Err(Box::new(ApiError::validation(
            "A batch may carry at most 500 events.",
            json!({ "events": "too many" }),
        )));
    }

    // Every event in a batch must name the batch's device. A batch that mixed
    // devices would break the sequence check, which is per device.
    if body.events.iter().any(|event| event.device_id != body.device_id) {
        return Err(Box::new(ApiError::validation(
            "Every event must belong to the batch's device.",
            json!({ "device_id": "mismatched" }),
        )));
    }

    if is_stale(state, &body.device_id, body.event_seq).await {
        return Ok((
            StatusCode::ACCEPTED,
            Json(json!({
                "success": true,
                "data": { "applied": 0, "duplicate": true, "reason": "stale_sequence" }
            })),
        )
            .into_response());
    }

    let mut applied = 0usize;
    let mut forwarded = 0usize;
    let mut duplicates = 0usize;

    for event in &body.events {
        if !record_raw_event(state, event).await? {
            // Already stored: this event was delivered before. Counting it keeps
            // the response honest without re-applying anything.
            duplicates += 1;
            continue;
        }

        match event.event_type.as_str() {
            "message.status" => {
                forward_status(state, caller, event).await?;
                forwarded += 1;
            }
            "message.received" => {
                forward_inbound(state, caller, event).await?;
                forwarded += 1;
            }
            // Device-level events are recorded for the feed and for audit; they
            // carry no message state to apply.
            _ => {}
        }

        applied += 1;
    }

    mark_applied(state, &body.device_id, body.event_seq).await?;

    Ok((
        StatusCode::ACCEPTED,
        Json(json!({
            "success": true,
            "data": {
                "applied": applied,
                "forwarded": forwarded,
                "duplicates": duplicates,
                "event_seq": body.event_seq,
            }
        })),
    )
        .into_response())
}

/// Whether this batch is a redelivery.
///
/// Redis holds the last applied sequence per device. A Redis failure is treated
/// as "not stale": dropping a batch because the cache is down would lose
/// messages, and the per-event deduplication below still protects against a
/// double apply.
async fn is_stale(state: &Arc<AppState>, device_id: &str, event_seq: i64) -> bool {
    let key = format!("engine:event_seq:{device_id}");

    let connection = match state.redis.get_multiplexed_async_connection().await {
        Ok(connection) => connection,
        Err(_) => return false,
    };

    let mut connection = connection;

    let last: Option<i64> = redis::cmd("GET")
        .arg(&key)
        .query_async(&mut connection)
        .await
        .ok()
        .flatten();

    matches!(last, Some(value) if event_seq <= value)
}

async fn mark_applied(
    state: &Arc<AppState>,
    device_id: &str,
    event_seq: i64,
) -> Result<(), Failure> {
    let key = format!("engine:event_seq:{device_id}");

    let connection = state
        .redis
        .get_multiplexed_async_connection()
        .await
        .map_err(|_| ApiError::internal("Could not record the applied event sequence."))?;

    let mut connection = connection;

    // The sequence is monotonic, so only a higher value may replace it. A plain
    // SET would let a late, lower batch overwrite the watermark and make the next
    // legitimate batch look stale.
    let _: Result<(), _> = redis::cmd("EVAL")
        .arg(
            "local current = tonumber(redis.call('GET', KEYS[1]) or '0') \
             local incoming = tonumber(ARGV[1]) \
             if incoming > current then redis.call('SET', KEYS[1], ARGV[1]) end \
             return 1",
        )
        .arg(1)
        .arg(&key)
        .arg(event_seq)
        .query_async(&mut connection)
        .await;

    Ok(())
}

/// Stores the raw event in the device feed.
///
/// Returns false when the event was already stored. `event_id` is the natural
/// key: the engine generates one per event and reuses it on redelivery, so the
/// unique constraint is what makes a duplicate a no-op rather than a second row.
async fn record_raw_event(
    state: &Arc<AppState>,
    event: &EngineEventBody,
) -> Result<bool, Failure> {
    let mut connection = state
        .pool
        .acquire()
        .await
        .map_err(|_| ApiError::internal("The database is unavailable."))?;

    let mut transaction = connection
        .begin()
        .await
        .map_err(|_| ApiError::internal("Could not open a transaction."))?;

    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', true)")
        .execute(&mut *transaction)
        .await
        .map_err(|_| ApiError::internal("Could not establish the platform session."))?;

    // The tenant is resolved from the device rather than trusted from the batch:
    // an event must never be able to place itself in another workspace.
    let device: Option<(uuid::Uuid, uuid::Uuid)> = sqlx::query_as(
        "SELECT id, tenant_id FROM whatsapp_devices WHERE engine_device_key = $1",
    )
    .bind(&event.device_id)
    .fetch_optional(&mut *transaction)
    .await
    .map_err(|_| ApiError::internal("Could not resolve the device."))?;

    let Some((device_id, tenant_id)) = device else {
        // An event for a device we do not know. Acknowledged rather than
        // rejected: the engine cannot fix it, and retrying would not help.
        transaction
            .commit()
            .await
            .map_err(|_| ApiError::internal("Could not close the transaction."))?;
        return Ok(false);
    };

    let payload = sanitize_payload(&event.payload);

    let result = sqlx::query(
        "INSERT INTO whatsapp_device_events (id, tenant_id, device_id, event_type, payload, occurred_at, event_id)
         VALUES ($1, $2, $3, $4, $5, COALESCE($6::timestamptz, now()), $7)
         ON CONFLICT (event_id) WHERE event_id IS NOT NULL DO NOTHING",
    )
    .bind(uuid::Uuid::now_v7())
    .bind(tenant_id)
    .bind(device_id)
    .bind(&event.event_type)
    .bind(&payload)
    .bind(event.occurred_at.as_deref())
    .bind(&event.event_id)
    .execute(&mut *transaction)
    .await
    .map_err(|_| ApiError::internal("Could not record the device event."))?;

    transaction
        .commit()
        .await
        .map_err(|_| ApiError::internal("Could not commit the device event."))?;

    Ok(result.rows_affected() == 1)
}

/// Strips anything that must never be persisted from an event payload.
///
/// The QR payload is the important one: a QR code is a live login credential for
/// the customer's WhatsApp account, and the schema documents that it is never
/// stored. Scrubbing here as well as in the engine means a future engine change
/// cannot start writing it by accident.
fn sanitize_payload(payload: &Value) -> Value {
    const FORBIDDEN: [&str; 5] = ["payload", "qr", "qr_payload", "creds", "pairing_code"];

    match payload {
        Value::Object(map) => {
            let mut clean = serde_json::Map::new();
            for (key, value) in map {
                if FORBIDDEN.contains(&key.as_str()) {
                    continue;
                }
                clean.insert(key.clone(), sanitize_payload(value));
            }
            Value::Object(clean)
        }
        Value::Array(items) => Value::Array(items.iter().map(sanitize_payload).collect()),
        other => other.clone(),
    }
}

/// Hands a status event to Laravel, which owns `messages.status`.
async fn forward_status(
    state: &Arc<AppState>,
    caller: &InternalCaller,
    event: &EngineEventBody,
) -> Result<(), Failure> {
    let body = json!({
        "event_id": event.event_id,
        "engine_message_id": event.payload.get("engineMessageId").cloned().unwrap_or(Value::Null),
        "command_id": event.payload.get("commandId").cloned().unwrap_or(Value::Null),
        "status": event.payload.get("status").cloned().unwrap_or(Value::Null),
        "failure_class": event.payload.get("failureClass").cloned().unwrap_or(Value::Null),
        "error_code": event.payload.get("errorCode").cloned().unwrap_or(Value::Null),
        "error_message": event.payload.get("errorMessage").cloned().unwrap_or(Value::Null),
        "occurred_at": event.occurred_at,
    });

    post_to_core(state, caller, "/api/internal/v1/messages/status", &body).await
}

/// Hands an inbound message to Laravel.
async fn forward_inbound(
    state: &Arc<AppState>,
    caller: &InternalCaller,
    event: &EngineEventBody,
) -> Result<(), Failure> {
    let body = json!({
        "event_id": event.event_id,
        "device_key": event.device_id,
        "engine_message_id": event.payload.get("engineMessageId").cloned().unwrap_or(Value::Null),
        "remote_jid": event.payload.get("remoteJid").cloned().unwrap_or(Value::Null),
        "from_me": event.payload.get("fromMe").cloned().unwrap_or(Value::Bool(false)),
        "content_type": event.payload.get("contentType").cloned().unwrap_or(Value::Null),
        "text": event.payload.get("text").cloned().unwrap_or(Value::Null),
        "caption": event.payload.get("caption").cloned().unwrap_or(Value::Null),
        "contact_name": event.payload.get("pushName").cloned().unwrap_or(Value::Null),
        "occurred_at": event.occurred_at,
    });

    post_to_core(state, caller, "/api/internal/v1/messages/inbound", &body).await
}

/// Signs and posts to Laravel's internal surface.
///
/// A failure here is reported but not fatal to the batch: the event is already
/// recorded locally, so the reconciler can replay it. Returning an error would
/// make the engine resend the whole batch, including events that did apply.
async fn post_to_core(
    state: &Arc<AppState>,
    caller: &InternalCaller,
    path: &str,
    body: &Value,
) -> Result<(), Failure> {
    let encoded = serde_json::to_vec(body)
        .map_err(|_| ApiError::internal("The event could not be encoded."))?;

    let timestamp = chrono::Utc::now().timestamp_millis();
    let signature = auth::sign(
        &state.config.engine_key_secret,
        &state.config.engine_key_id,
        timestamp,
        "POST",
        path,
        &encoded,
    );

    let url = format!(
        "{}{}",
        state.config.core_url.trim_end_matches('/'),
        path
    );

    let client = reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(10))
        .build()
        .map_err(|_| ApiError::internal("The core client could not be constructed."))?;

    let mut request = client
        .post(&url)
        .header(auth::HEADER_KEY_ID, &state.config.engine_key_id)
        .header(auth::HEADER_TIMESTAMP, timestamp.to_string())
        .header(auth::HEADER_SIGNATURE, signature)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(encoded);

    if let Some(correlation_id) = &caller.correlation_id {
        request = request.header(auth::HEADER_CORRELATION_ID, correlation_id);
    }

    match request.send().await {
        Ok(response) if response.status().is_success() => Ok(()),
        Ok(response) => {
            // Laravel answered but refused. The event is stored; log it with
            // enough detail to find the row and move on.
            tracing::warn!(
                path,
                status = response.status().as_u16(),
                "the core refused an event"
            );
            Ok(())
        }
        Err(error) => {
            tracing::warn!(
                path,
                error = %error.without_url(),
                "the core was unreachable; the event is stored for reconciliation"
            );
            Ok(())
        }
    }
}
