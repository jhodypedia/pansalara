//! Internal HMAC-SHA256 request signing and verification.
//!
//! The canonical string is byte-identical to the Node and PHP implementations:
//!
//! ```text
//!   {keyId}.{timestampMs}.{METHOD}.{path}.{sha256hex(rawBody)}
//! ```
//!
//! Any change here must be mirrored in
//! `services/whatsapp-engine/src/auth/internal.ts` and the Laravel signer, or
//! cross-service calls break loudly (which is the intended failure mode — a
//! silent mismatch would be worse).

use std::collections::HashMap;

use hmac::{Hmac, Mac};
use sha2::{Digest, Sha256};
use subtle::ConstantTimeEq;

type HmacSha256 = Hmac<Sha256>;

pub const HEADER_KEY_ID: &str = "x-internal-key-id";
pub const HEADER_TIMESTAMP: &str = "x-internal-timestamp";
pub const HEADER_SIGNATURE: &str = "x-internal-signature";
pub const HEADER_REQUEST_ID: &str = "x-request-id";
pub const HEADER_CORRELATION_ID: &str = "x-correlation-id";

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum VerifyError {
    MissingHeaders,
    UnknownKey,
    Expired,
    BadSignature,
    MalformedTimestamp,
}

impl VerifyError {
    pub fn code(&self) -> &'static str {
        match self {
            Self::MissingHeaders => "missing_headers",
            Self::UnknownKey => "unknown_key",
            Self::Expired => "expired",
            Self::BadSignature => "bad_signature",
            Self::MalformedTimestamp => "malformed_timestamp",
        }
    }

    pub fn message(&self) -> &'static str {
        match self {
            Self::MissingHeaders => "Internal auth headers are incomplete.",
            Self::UnknownKey => "Unknown internal key id.",
            Self::Expired => "Internal request timestamp is outside the replay window.",
            Self::BadSignature => "Internal request signature does not match.",
            Self::MalformedTimestamp => "Internal timestamp is not a number.",
        }
    }
}

pub fn sha256_hex(body: &[u8]) -> String {
    let mut hasher = Sha256::new();
    hasher.update(body);
    hex::encode(hasher.finalize())
}

pub fn canonical_string(
    key_id: &str,
    timestamp_ms: i64,
    method: &str,
    path: &str,
    body: &[u8],
) -> String {
    format!(
        "{}.{}.{}.{}.{}",
        key_id,
        timestamp_ms,
        method.to_uppercase(),
        path,
        sha256_hex(body)
    )
}

pub fn sign(
    secret: &str,
    key_id: &str,
    timestamp_ms: i64,
    method: &str,
    path: &str,
    body: &[u8],
) -> String {
    let canonical = canonical_string(key_id, timestamp_ms, method, path, body);
    let mut mac =
        HmacSha256::new_from_slice(secret.as_bytes()).expect("HMAC accepts any key length");
    mac.update(canonical.as_bytes());
    hex::encode(mac.finalize().into_bytes())
}

/// Verifies an inbound internal request.
///
/// `now_ms` is injected so tests can control the clock without sleeping.
pub fn verify(
    headers: &axum::http::HeaderMap,
    method: &str,
    path: &str,
    body: &[u8],
    keys: &HashMap<String, String>,
    replay_window_secs: i64,
    now_ms: i64,
) -> Result<String, VerifyError> {
    let read = |name: &str| -> Option<String> {
        headers
            .get(name)
            .and_then(|value| value.to_str().ok())
            .map(str::to_string)
    };

    let key_id = read(HEADER_KEY_ID).ok_or(VerifyError::MissingHeaders)?;
    let timestamp = read(HEADER_TIMESTAMP).ok_or(VerifyError::MissingHeaders)?;
    let signature = read(HEADER_SIGNATURE).ok_or(VerifyError::MissingHeaders)?;

    let secret = keys.get(&key_id).ok_or(VerifyError::UnknownKey)?;

    let timestamp_ms: i64 = timestamp
        .parse()
        .map_err(|_| VerifyError::MalformedTimestamp)?;

    let window_ms = replay_window_secs.saturating_mul(1000);
    if (now_ms - timestamp_ms).abs() > window_ms {
        return Err(VerifyError::Expired);
    }

    let expected = sign(secret, &key_id, timestamp_ms, method, path, body);

    let matches: bool = expected.as_bytes().ct_eq(signature.as_bytes()).into();
    if !matches {
        return Err(VerifyError::BadSignature);
    }

    Ok(key_id)
}
