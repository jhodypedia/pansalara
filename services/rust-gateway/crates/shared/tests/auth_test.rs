use std::collections::HashMap;

use axum::http::{HeaderMap, HeaderValue};
use elena_shared::auth::{self, VerifyError, HEADER_KEY_ID, HEADER_SIGNATURE, HEADER_TIMESTAMP};

const KEY_ID: &str = "test-key";
const SECRET: &str = "test-secret";
const PATH: &str = "/engine/v1/devices/dev1/send";
const BODY: &[u8] = br#"{"command_id":"c1"}"#;

fn keys() -> HashMap<String, String> {
    HashMap::from([(KEY_ID.to_string(), SECRET.to_string())])
}

fn headers(signature: &str, timestamp_ms: i64, key_id: &str) -> HeaderMap {
    let mut headers = HeaderMap::new();
    headers.insert(HEADER_KEY_ID, HeaderValue::from_str(key_id).unwrap());
    headers.insert(
        HEADER_TIMESTAMP,
        HeaderValue::from_str(&timestamp_ms.to_string()).unwrap(),
    );
    headers.insert(HEADER_SIGNATURE, HeaderValue::from_str(signature).unwrap());
    headers
}

fn now_ms() -> i64 {
    chrono::Utc::now().timestamp_millis()
}

#[test]
fn canonical_string_is_stable_and_five_parts() {
    let canonical = auth::canonical_string(KEY_ID, 1000, "post", PATH, BODY);
    assert_eq!(canonical.split('.').count(), 5);
    // Method is upper-cased so a lowercase caller still produces the same string.
    assert_eq!(
        canonical,
        auth::canonical_string(KEY_ID, 1000, "POST", PATH, BODY)
    );
}

#[test]
fn sha256_hex_is_deterministic() {
    assert_eq!(auth::sha256_hex(b"abc"), auth::sha256_hex(b"abc"));
    assert_ne!(auth::sha256_hex(b"abc"), auth::sha256_hex(b"abd"));
}

#[test]
fn verifies_a_correctly_signed_request() {
    let timestamp = now_ms();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

    let result = auth::verify(
        &headers(&signature, timestamp, KEY_ID),
        "POST",
        PATH,
        BODY,
        &keys(),
        300,
        now_ms(),
    );

    assert_eq!(result, Ok(KEY_ID.to_string()));
}

#[test]
fn rejects_missing_headers() {
    let result = auth::verify(
        &HeaderMap::new(),
        "POST",
        PATH,
        BODY,
        &keys(),
        300,
        now_ms(),
    );
    assert_eq!(result, Err(VerifyError::MissingHeaders));
}

#[test]
fn rejects_unknown_key_id() {
    let timestamp = now_ms();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

    let result = auth::verify(
        &headers(&signature, timestamp, KEY_ID),
        "POST",
        PATH,
        BODY,
        &HashMap::new(),
        300,
        now_ms(),
    );

    assert_eq!(result, Err(VerifyError::UnknownKey));
}

#[test]
fn rejects_a_tampered_body() {
    let timestamp = now_ms();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

    let result = auth::verify(
        &headers(&signature, timestamp, KEY_ID),
        "POST",
        PATH,
        br#"{"command_id":"tampered"}"#,
        &keys(),
        300,
        now_ms(),
    );

    assert_eq!(result, Err(VerifyError::BadSignature));
}

#[test]
fn rejects_a_tampered_path() {
    let timestamp = now_ms();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

    let result = auth::verify(
        &headers(&signature, timestamp, KEY_ID),
        "POST",
        "/engine/v1/devices/dev2/send",
        BODY,
        &keys(),
        300,
        now_ms(),
    );

    assert_eq!(result, Err(VerifyError::BadSignature));
}

#[test]
fn rejects_a_stale_timestamp() {
    let timestamp = now_ms() - 10 * 60 * 1000;
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

    let result = auth::verify(
        &headers(&signature, timestamp, KEY_ID),
        "POST",
        PATH,
        BODY,
        &keys(),
        300,
        now_ms(),
    );

    assert_eq!(result, Err(VerifyError::Expired));
}

#[test]
fn accepts_timestamps_inside_the_window_in_either_direction() {
    for offset in [-60_000_i64, 60_000] {
        let timestamp = now_ms() + offset;
        let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

        let result = auth::verify(
            &headers(&signature, timestamp, KEY_ID),
            "POST",
            PATH,
            BODY,
            &keys(),
            300,
            now_ms(),
        );

        assert_eq!(
            result,
            Ok(KEY_ID.to_string()),
            "offset {offset} should be accepted"
        );
    }
}

#[test]
fn rejects_a_malformed_timestamp() {
    let mut map = HeaderMap::new();
    map.insert(HEADER_KEY_ID, HeaderValue::from_static(KEY_ID));
    map.insert(HEADER_TIMESTAMP, HeaderValue::from_static("not-a-number"));
    map.insert(HEADER_SIGNATURE, HeaderValue::from_static("deadbeef"));

    let result = auth::verify(&map, "POST", PATH, BODY, &keys(), 300, now_ms());
    assert_eq!(result, Err(VerifyError::MalformedTimestamp));
}

#[test]
fn supports_key_rotation() {
    let timestamp = now_ms();
    let signature = auth::sign(SECRET, KEY_ID, timestamp, "POST", PATH, BODY);

    let rotating = HashMap::from([
        (KEY_ID.to_string(), SECRET.to_string()),
        ("new-key".to_string(), "new-secret".to_string()),
    ]);

    let result = auth::verify(
        &headers(&signature, timestamp, KEY_ID),
        "POST",
        PATH,
        BODY,
        &rotating,
        300,
        now_ms(),
    );

    assert_eq!(result, Ok(KEY_ID.to_string()));
}

#[test]
fn error_codes_are_stable_strings() {
    // These values are part of the cross-service contract.
    assert_eq!(VerifyError::MissingHeaders.code(), "missing_headers");
    assert_eq!(VerifyError::UnknownKey.code(), "unknown_key");
    assert_eq!(VerifyError::Expired.code(), "expired");
    assert_eq!(VerifyError::BadSignature.code(), "bad_signature");
}
