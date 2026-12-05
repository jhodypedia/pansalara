//! Message intent ingestion.
//!
//! Laravel's API accepts a send, persists the intent as `QUEUED`, and hands it
//! here. This module is the transmission layer: it records the attempt, asks the
//! engine, and classifies what came back.
//!
//! ## The attempt row is committed before the engine is called
//!
//! That ordering is the whole reconciliation story. If this process dies between
//! the commit and the engine's answer, the row says `DISPATCHING` and a
//! reconciler can find it. Without it, a dead worker leaves a message that looks
//! undelivered when it may well have been sent — and the tempting fix, retrying,
//! is how a recipient gets the same message twice.
//!
//! ## `command_id` is the idempotency key
//!
//! It is unique in `dispatch_attempts`. A replay — Laravel retrying after an HTTP
//! timeout — hits that constraint, and this module returns the *recorded* outcome
//! of the first attempt rather than sending again. A second transmission for the
//! same intent is structurally impossible, not merely unlikely.
//!
//! ## Only documented evidence is `SENT`
//!
//! The engine's send route answers `202` with an `engine_message_id` when the
//! documented call resolved with a key id. That is the only thing this module
//! treats as acceptance. A transport error, a timeout, or a `202` without an id is
//! `UNKNOWN` with failure class `AMBIGUOUS`, and it is never retried here.

use std::sync::Arc;
use std::time::Instant;

use axum::extract::State;
use axum::http::StatusCode;
use axum::response::{IntoResponse, Response};
use axum::{Extension, Json};
use elena_shared::auth;
use elena_shared::error::ApiError;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use sqlx::Acquire;
use uuid::Uuid;

use crate::app::AppState;
use crate::auth_layer::InternalCaller;

/// The failure type these helpers return.
///
/// `ApiError` carries a message and a structured detail, so an unboxed `Err`
/// would make every `Result` on the call stack pay 160 bytes for the failure
/// path that almost never happens. Boxing it is what clippy's
/// `result_large_err` asks for, and `?` still converts from `ApiError` because
/// `Box<T>: From<T>`. The boundary unboxes once, when building the response.
type Failure = Box<ApiError>;

/// The intent Laravel sends.
///
/// `device_id` and `message_id` are the platform's own uuids; `device_key` is the
/// engine's handle for the same device. Both are needed: the attempt row is keyed
/// by uuid, the engine call by its own key.
#[derive(Debug, Deserialize)]
pub struct IntentBody {
    pub command_id: String,
    pub message_id: Uuid,
    pub tenant_id: Uuid,
    pub device_id: Uuid,
    pub device_key: String,
    pub to: String,
    pub r#type: String,
    #[serde(default)]
    pub payload: Value,
    #[serde(default)]
    pub body_text: Option<String>,
    #[serde(default)]
    pub media: Option<MediaRef>,
    #[serde(default)]
    pub correlation_id: Option<String>,
}

#[derive(Debug, Deserialize, Serialize, Clone)]
pub struct MediaRef {
    pub bucket: String,
    pub object_key: String,
    pub mime: String,
    #[serde(default)]
    pub bytes: i64,
}

#[derive(Debug, Serialize)]
struct AcceptedBody {
    command_id: String,
    engine_message_id: Option<String>,
    /// `SENT` only when the engine returned a documented message id.
    outcome: &'static str,
    replayed: bool,
}

/// What the engine said, reduced to the three cases that matter.
enum EngineOutcome {
    /// The engine accepted and produced a message id.
    Accepted { engine_message_id: String },
    /// The engine refused before transmitting. Nothing left the device.
    Refused { code: String, message: String },
    /// The call was made and no outcome was established.
    Ambiguous { code: String, message: String },
}

pub async fn ingest(
    State(state): State<Arc<AppState>>,
    Extension(caller): Extension<InternalCaller>,
    Json(body): Json<IntentBody>,
) -> Response {
    match ingest_inner(&state, &caller, body).await {
        Ok(response) => response,
        Err(error) => (*error).into_response(),
    }
}

async fn ingest_inner(
    state: &Arc<AppState>,
    caller: &InternalCaller,
    body: IntentBody,
) -> Result<Response, Failure> {
    if body.command_id.trim().is_empty() {
        return Err(Box::new(ApiError::validation(
            "command_id is required.",
            json!({ "field": "command_id" }),
        )));
    }

    if body.to.trim().is_empty() {
        return Err(Box::new(ApiError::validation(
            "A recipient is required.",
            json!({ "field": "to" }),
        )));
    }

    // Replay check first: if this command id already has an attempt, the caller is
    // retrying and must get the first attempt's outcome, not a second send.
    if let Some(existing) = find_attempt(state, &body.command_id).await? {
        return Ok(replay_response(existing));
    }

    // Defence in depth. The API already refused an unconnected device, and the
    // engine is the real authority; checking here means a device that went down
    // between those two points does not produce an attempt row for a send that
    // could not possibly succeed.
    let status = device_status(state, body.tenant_id, body.device_id).await?;

    if status.as_deref() != Some("CONNECTED") {
        return Err(Box::new(ApiError::new(
            elena_shared::error::ErrorCode::DeviceNotConnected,
            format!(
                "Device is not connected (state: {}).",
                status.unwrap_or_else(|| "UNKNOWN".to_string())
            ),
        )));
    }

    // Commit the attempt before any network call. `ON CONFLICT DO NOTHING` makes a
    // concurrent duplicate return no row, which is the replay path rather than an
    // error.
    let inserted = insert_attempt(state, caller, &body).await?;

    if !inserted {
        let existing = find_attempt(state, &body.command_id)
            .await?
            .ok_or_else(|| ApiError::internal("Attempt insert reported a conflict but no row exists."))?;

        return Ok(replay_response(existing));
    }

    let started = Instant::now();
    let outcome = call_engine(state, &body).await;
    let duration_ms = started.elapsed().as_millis() as i32;

    match outcome {
        EngineOutcome::Accepted { engine_message_id } => {
            record_completed(
                state,
                &body.command_id,
                "COMPLETED",
                Some(&engine_message_id),
                duration_ms,
                None,
                None,
            )
            .await?;

            Ok(accept_response(&body.command_id, Some(engine_message_id), false))
        }

        EngineOutcome::Refused { code, message } => {
            // Nothing was transmitted, so this is safely retryable *by the
            // operator*. The classification says so explicitly.
            record_completed(
                state,
                &body.command_id,
                "FAILED",
                None,
                duration_ms,
                Some("PRE_TRANSMISSION"),
                Some((&code, &message)),
            )
            .await?;

            // The engine's own code decides whether a retry could ever help. A
            // capability refusal is permanent; a closed session or an invalid
            // recipient is not. Reporting both as the same code would tell the
            // caller to retry something that can never succeed.
            let mapped = match code.as_str() {
                "unsupported_capability" => elena_shared::error::ErrorCode::UnsupportedCapability,
                "invalid_recipient" => elena_shared::error::ErrorCode::ValidationError,
                _ => elena_shared::error::ErrorCode::DeviceNotConnected,
            };

            Err(Box::new(ApiError::new(
                mapped,
                format!("The engine refused the send: {message}"),
            )))
        }

        EngineOutcome::Ambiguous { code, message } => {
            // The call was made. The message may be out. Record the ambiguity and
            // answer 202 with outcome UNKNOWN so the caller does not retry.
            record_completed(
                state,
                &body.command_id,
                "UNKNOWN",
                None,
                duration_ms,
                Some("AMBIGUOUS"),
                Some((&code, &message)),
            )
            .await?;

            Ok(ambiguous_response(&body.command_id, &code))
        }
    }
}

fn accept_response(command_id: &str, engine_message_id: Option<String>, replayed: bool) -> Response {
    let body = AcceptedBody {
        command_id: command_id.to_string(),
        engine_message_id,
        outcome: "SENT",
        replayed,
    };

    (StatusCode::ACCEPTED, Json(json!({ "success": true, "data": body }))).into_response()
}

fn ambiguous_response(command_id: &str, code: &str) -> Response {
    // 202 rather than an error: the request was accepted, the outcome is simply
    // not known. An error status would invite the caller to retry, which is
    // exactly what must not happen.
    (
        StatusCode::ACCEPTED,
        Json(json!({
            "success": true,
            "data": {
                "command_id": command_id,
                "engine_message_id": null,
                "outcome": "UNKNOWN",
                "detail": code,
                "replayed": false,
            }
        })),
    )
        .into_response()
}

#[derive(Debug)]
struct ExistingAttempt {
    status: String,
    engine_message_id: Option<String>,
    failure_class: Option<String>,
}

fn replay_response(existing: ExistingAttempt) -> Response {
    let outcome = match existing.status.as_str() {
        "COMPLETED" | "DISPATCHED" if existing.engine_message_id.is_some() => "SENT",
        "UNKNOWN" => "UNKNOWN",
        "FAILED" | "CANCELLED" => "FAILED",
        // Still in flight: the first request has not finished. Answering UNKNOWN
        // is honest and stops the caller from retrying into a duplicate.
        _ => "UNKNOWN",
    };

    (
        StatusCode::ACCEPTED,
        Json(json!({
            "success": true,
            "data": {
                "engine_message_id": existing.engine_message_id,
                "outcome": outcome,
                "failure_class": existing.failure_class,
                "replayed": true,
            }
        })),
    )
        .into_response()
}

async fn find_attempt(
    state: &Arc<AppState>,
    command_id: &str,
) -> Result<Option<ExistingAttempt>, Failure> {
    let mut connection = state
        .pool
        .acquire()
        .await
        .map_err(|_| ApiError::internal("The database is unavailable."))?;

    let mut transaction = connection
        .begin()
        .await
        .map_err(|_| ApiError::internal("Could not open a transaction."))?;

    // `platform_bypass` is the audited escape hatch the schema documents for
    // platform-level reads. An attempt lookup by command id cannot know the
    // tenant yet, and the row carries no tenant content beyond the ids it already
    // holds.
    //
    // `set_config(..., true)` is *transaction-local*: it is discarded when the
    // transaction ends. Setting it on a bare pooled connection and then running
    // the query outside a transaction looks right and does nothing — the implicit
    // transaction commits immediately, the setting evaporates, and RLS answers
    // with an empty result instead of the row.
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', true)")
        .execute(&mut *transaction)
        .await
        .map_err(|_| ApiError::internal("Could not establish the platform session."))?;

    let row = sqlx::query_as::<_, (String, Option<String>, Option<String>)>(
        "SELECT status, engine_message_id, failure_class FROM dispatch_attempts WHERE command_id = $1",
    )
    .bind(command_id)
    .fetch_optional(&mut *transaction)
    .await
    .map_err(|_| ApiError::internal("Could not read the dispatch attempt."))?;

    transaction
        .commit()
        .await
        .map_err(|_| ApiError::internal("Could not close the platform session."))?;

    Ok(row.map(|(status, engine_message_id, failure_class)| ExistingAttempt {
        status,
        engine_message_id,
        failure_class,
    }))
}

async fn device_status(
    state: &Arc<AppState>,
    tenant_id: Uuid,
    device_id: Uuid,
) -> Result<Option<String>, Failure> {
    let mut connection = state
        .pool
        .acquire()
        .await
        .map_err(|_| ApiError::internal("The database is unavailable."))?;

    let mut transaction = connection
        .begin()
        .await
        .map_err(|_| ApiError::internal("Could not open a transaction."))?;

    sqlx::query("SELECT set_config('elena.tenant_id', $1, true)")
        .bind(tenant_id.to_string())
        .execute(&mut *transaction)
        .await
        .map_err(|_| ApiError::internal("Could not establish the tenant session."))?;

    let row = sqlx::query_scalar::<_, String>(
        "SELECT status FROM whatsapp_devices WHERE id = $1 AND deleted_at IS NULL",
    )
    .bind(device_id)
    .fetch_optional(&mut *transaction)
    .await
    .map_err(|_| ApiError::internal("Could not read the device."))?;

    let _ = transaction.rollback().await;

    Ok(row)
}

async fn insert_attempt(
    state: &Arc<AppState>,
    caller: &InternalCaller,
    body: &IntentBody,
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

    sqlx::query("SELECT set_config('elena.tenant_id', $1, true)")
        .bind(body.tenant_id.to_string())
        .execute(&mut *transaction)
        .await
        .map_err(|_| ApiError::internal("Could not establish the tenant session."))?;

    // `attempt_number` is the count of prior attempts for this message plus one,
    // computed in the same statement so two concurrent retries cannot both claim
    // number two.
    let result = sqlx::query(
        "INSERT INTO dispatch_attempts (
            id, tenant_id, message_id, device_id, command_id, attempt_number,
            status, dispatch_at, correlation_id, created_at
         ) VALUES (
            $1, $2, $3, $4, $5,
            (SELECT COALESCE(MAX(attempt_number), 0) + 1 FROM dispatch_attempts WHERE message_id = $3),
            'DISPATCHING', now(), $6, now()
         )
         ON CONFLICT (command_id) DO NOTHING",
    )
    .bind(Uuid::now_v7())
    .bind(body.tenant_id)
    .bind(body.message_id)
    .bind(body.device_id)
    .bind(&body.command_id)
    .bind(
        body.correlation_id
            .clone()
            .or_else(|| caller.correlation_id.clone())
            .unwrap_or_else(|| body.command_id.clone()),
    )
    .execute(&mut *transaction)
    .await
    .map_err(|_| ApiError::internal("Could not record the dispatch attempt."))?;

    transaction
        .commit()
        .await
        .map_err(|_| ApiError::internal("Could not commit the dispatch attempt."))?;

    Ok(result.rows_affected() == 1)
}

#[allow(clippy::too_many_arguments)]
async fn record_completed(
    state: &Arc<AppState>,
    command_id: &str,
    status: &str,
    engine_message_id: Option<&str>,
    duration_ms: i32,
    failure_class: Option<&str>,
    error: Option<(&str, &str)>,
) -> Result<(), Failure> {
    let mut connection = state
        .pool
        .acquire()
        .await
        .map_err(|_| ApiError::internal("The database is unavailable."))?;

    let mut transaction = connection
        .begin()
        .await
        .map_err(|_| ApiError::internal("Could not open a transaction."))?;

    // Same transaction-local caveat as `find_attempt`: the attempt row is
    // addressed by `command_id`, which does not carry a tenant, so the update
    // runs under the audited platform bypass — inside the transaction that needs
    // it.
    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', true)")
        .execute(&mut *transaction)
        .await
        .map_err(|_| ApiError::internal("Could not establish the platform session."))?;

    sqlx::query(
        "UPDATE dispatch_attempts
            SET status = $2,
                engine_message_id = $3,
                duration_ms = $4,
                failure_class = $5,
                error_code = $6,
                error_message = $7,
                dispatched_at = COALESCE(dispatched_at, now()),
                completed_at = now()
          WHERE command_id = $1",
    )
    .bind(command_id)
    .bind(status)
    .bind(engine_message_id)
    .bind(duration_ms)
    .bind(failure_class)
    .bind(error.map(|(code, _)| code))
    .bind(error.map(|(_, message)| message))
    .execute(&mut *transaction)
    .await
    .map_err(|_| ApiError::internal("Could not update the dispatch attempt."))?;

    transaction
        .commit()
        .await
        .map_err(|_| ApiError::internal("Could not commit the dispatch attempt."))?;

    Ok(())
}

/// Calls the engine's documented send route, signed with the engine key.
async fn call_engine(state: &Arc<AppState>, body: &IntentBody) -> EngineOutcome {
    let config = &state.config;
    let path = format!("/engine/v1/devices/{}/send", body.device_key);

    let payload = match build_payload(body) {
        Ok(payload) => payload,
        Err(error) => {
            return EngineOutcome::Refused {
                code: "INVALID_PAYLOAD".to_string(),
                message: error,
            }
        }
    };

    let encoded = match serde_json::to_vec(&payload) {
        Ok(encoded) => encoded,
        Err(_) => {
            return EngineOutcome::Refused {
                code: "INVALID_PAYLOAD".to_string(),
                message: "The intent could not be encoded.".to_string(),
            }
        }
    };

    let timestamp = chrono::Utc::now().timestamp_millis();
    let signature = auth::sign(
        &config.engine_key_secret,
        &config.engine_key_id,
        timestamp,
        "POST",
        &path,
        &encoded,
    );

    let url = format!("{}{}", config.engine_url.trim_end_matches('/'), path);

    let client = match reqwest::Client::builder()
        .timeout(std::time::Duration::from_secs(30))
        .build()
    {
        Ok(client) => client,
        Err(_) => {
            return EngineOutcome::Ambiguous {
                code: "ENGINE_CLIENT_UNAVAILABLE".to_string(),
                message: "The engine client could not be constructed.".to_string(),
            }
        }
    };

    let response = client
        .post(&url)
        .header(auth::HEADER_KEY_ID, &config.engine_key_id)
        .header(auth::HEADER_TIMESTAMP, timestamp.to_string())
        .header(auth::HEADER_SIGNATURE, signature)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(encoded)
        .send()
        .await;

    let response = match response {
        Ok(response) => response,
        Err(error) => {
            // The request was sent and no answer came back. That is the textbook
            // ambiguous case: the engine may have handed the message to WhatsApp
            // before the connection failed.
            return EngineOutcome::Ambiguous {
                code: "ENGINE_UNREACHABLE".to_string(),
                message: format!("The engine did not answer: {}", error.without_url()),
            };
        }
    };

    let status = response.status();
    let parsed: Value = response.json().await.unwrap_or(Value::Null);

    if status == reqwest::StatusCode::ACCEPTED || status == reqwest::StatusCode::OK {
        let engine_message_id = parsed
            .get("engine_message_id")
            .and_then(Value::as_str)
            .map(str::to_string);

        return match engine_message_id {
            Some(id) if !id.is_empty() => EngineOutcome::Accepted {
                engine_message_id: id,
            },
            // A 202 with no message id is not acceptance. The documented call
            // returns a key id; without it nothing is established.
            _ => EngineOutcome::Ambiguous {
                code: "ACCEPTED_WITHOUT_MESSAGE_ID".to_string(),
                message: "The engine accepted the send but reported no message id.".to_string(),
            },
        };
    }

    let code = parsed
        .get("error")
        .and_then(Value::as_str)
        .unwrap_or("ENGINE_ERROR")
        .to_string();

    let message = parsed
        .get("message")
        .and_then(Value::as_str)
        .unwrap_or("The engine refused the send.")
        .to_string();

    // 500 and 503 mean the engine failed while handling the request, and it may
    // have done so after handing the message over. 422 is a documented refusal
    // before transmission; 409 is a closed session, also before transmission.
    if status == reqwest::StatusCode::INTERNAL_SERVER_ERROR
        || status == reqwest::StatusCode::SERVICE_UNAVAILABLE
        || status == reqwest::StatusCode::BAD_GATEWAY
        || status == reqwest::StatusCode::GATEWAY_TIMEOUT
    {
        return EngineOutcome::Ambiguous { code, message };
    }

    EngineOutcome::Refused { code, message }
}

/// Builds the engine's documented `sendBody`.
///
/// The engine accepts exactly three payload shapes; an intent that does not map
/// onto one of them is refused here rather than sent as something it is not.
fn build_payload(body: &IntentBody) -> Result<Value, String> {
    let payload = match body.r#type.as_str() {
        "text" => {
            let text = body
                .body_text
                .clone()
                .or_else(|| body.payload.get("text").and_then(Value::as_str).map(str::to_string))
                .ok_or_else(|| "A text message needs `body_text`.".to_string())?;

            json!({ "type": "text", "text": text })
        }

        "image" | "video" | "document" => {
            let media = body
                .media
                .as_ref()
                .ok_or_else(|| "A media message needs a media reference.".to_string())?;

            // The engine materializes media from a path on a shared volume. The
            // object key is the stable handle; the storage layer maps it to a path
            // the engine can open.
            let path = media.object_key.clone();

            let mut shape = json!({
                "type": body.r#type,
                "path": path,
                "mime": media.mime,
            });

            if let Some(caption) = body.payload.get("caption").and_then(Value::as_str) {
                shape["caption"] = json!(caption);
            }

            if let Some(file_name) = body.payload.get("file_name").and_then(Value::as_str) {
                shape["fileName"] = json!(file_name);
            }

            shape
        }

        "location" => {
            let latitude = body
                .payload
                .get("latitude")
                .and_then(Value::as_f64)
                .ok_or_else(|| "A location message needs a latitude.".to_string())?;

            let longitude = body
                .payload
                .get("longitude")
                .and_then(Value::as_f64)
                .ok_or_else(|| "A location message needs a longitude.".to_string())?;

            let mut shape = json!({
                "type": "location",
                "latitude": latitude,
                "longitude": longitude,
            });

            if let Some(name) = body.payload.get("name").and_then(Value::as_str) {
                shape["name"] = json!(name);
            }

            if let Some(address) = body.payload.get("address").and_then(Value::as_str) {
                shape["address"] = json!(address);
            }

            shape
        }

        other => {
            return Err(format!(
                "Message type \"{other}\" has no documented send shape at the engine."
            ))
        }
    };

    Ok(json!({
        "command_id": body.command_id,
        "to": body.to,
        "payload": payload,
        "correlation_id": body.correlation_id,
    }))
}
