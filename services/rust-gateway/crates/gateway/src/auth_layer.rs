//! Request authentication middleware.
//!
//! Every route except the probes requires a valid HMAC signature. The raw body
//! is captured by a body-collecting middleware that runs *before* this layer,
//! because the signature is computed over exactly the bytes the client sent.

use std::collections::HashMap;
use std::sync::Arc;

use axum::extract::{Request, State};
use axum::middleware::Next;
use axum::response::{IntoResponse, Response};
use elena_shared::auth;
use elena_shared::error::ApiError;

use crate::app::AppState;

/// Extension inserted on every authenticated request so handlers and logs can
/// attribute the call without re-reading headers.
#[derive(Debug, Clone)]
pub struct InternalCaller {
    pub key_id: String,
    pub request_id: Option<String>,
    pub correlation_id: Option<String>,
}

/// Axum middleware. Requires `request.extensions()` to already contain the raw
/// body under [`crate::body::RawBody`].
///
/// Returns a `Response` rather than `Result<_, ApiError>`: an `ApiError` carries
/// the error detail plus request id, which makes the `Err` variant large enough
/// for clippy's `result_large_err`. Building the response on the failure path is
/// also clearer — authentication either produces a caller identity or a refusal.
pub async fn require_internal_auth(
    State(state): State<Arc<AppState>>,
    mut request: Request,
    next: Next,
) -> Response {
    let raw = request
        .extensions()
        .get::<crate::body::RawBody>()
        .map(|body| body.0.clone())
        .unwrap_or_default();

    let keys: HashMap<String, String> = state.config.internal_keys.clone();

    let path = request
        .uri()
        .path_and_query()
        .map(|value| value.as_str().to_string())
        .unwrap_or_else(|| request.uri().path().to_string());

    let now_ms = chrono::Utc::now().timestamp_millis();

    let key_id = match auth::verify(
        request.headers(),
        request.method().as_str(),
        &path,
        &raw,
        &keys,
        state.config.internal_replay_window_secs,
        now_ms,
    ) {
        Ok(key_id) => key_id,
        Err(error) => {
            tracing::warn!(code = error.code(), path = %path, "internal authentication failed");
            return ApiError::unauthenticated(error.message()).into_response();
        }
    };

    let request_id = request
        .headers()
        .get(auth::HEADER_REQUEST_ID)
        .and_then(|value| value.to_str().ok())
        .map(str::to_string);

    let correlation_id = request
        .headers()
        .get(auth::HEADER_CORRELATION_ID)
        .and_then(|value| value.to_str().ok())
        .map(str::to_string);

    request.extensions_mut().insert(InternalCaller {
        key_id,
        request_id,
        correlation_id,
    });

    next.run(request).await
}
