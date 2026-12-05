//! Cross-language signature parity.
//!
//! The vector below is also asserted by the Node and PHP suites
//! (`services/whatsapp-engine/tests/signature-parity.test.ts` and
//! `services/laravel-core/tests/Unit/SignatureParityTest.php`). If any
//! implementation drifts, one of the three fails.

use std::collections::HashMap;

use axum::http::{HeaderMap, HeaderValue};
use elena_shared::auth::{self, HEADER_KEY_ID, HEADER_SIGNATURE, HEADER_TIMESTAMP};

const KEY_ID: &str = "parity-key";
const SECRET: &str = "parity-secret";
const TIMESTAMP_MS: i64 = 1_800_000_000_000;
const METHOD: &str = "POST";
const PATH: &str = "/internal/v1/messages";
const BODY: &str = r#"{"id":"01J000000000000000000000","tenant_id":"t1"}"#;

/// Produced by the PHP implementation (`hash_hmac('sha256', $canonical, $secret)`)
/// and independently by the Node implementation. Asserted identically in
/// `services/laravel-core/tests/Unit/SignatureParityTest.php` and
/// `services/whatsapp-engine/tests/signature-parity.test.ts`.
const EXPECTED_CANONICAL: &str = "parity-key.1800000000000.POST./internal/v1/messages.ba8eac30039adeef11c2e273603d7b1ff4243dc7329a3d412b21f10ab4a32567";
const EXPECTED_SIGNATURE: &str = "d464cdec55c0e3ca462adc795a76a871d7c07103c1b44b934cb1206cf9a0a3b5";

#[test]
fn canonical_string_matches_the_published_vector() {
    let canonical = auth::canonical_string(KEY_ID, TIMESTAMP_MS, METHOD, PATH, BODY.as_bytes());

    assert_eq!(canonical, EXPECTED_CANONICAL);
}

#[test]
fn signature_is_reproducible() {
    let first = auth::sign(SECRET, KEY_ID, TIMESTAMP_MS, METHOD, PATH, BODY.as_bytes());
    let second = auth::sign(SECRET, KEY_ID, TIMESTAMP_MS, METHOD, PATH, BODY.as_bytes());
    assert_eq!(first, second);
    assert_eq!(first.len(), 64);
}

#[test]
fn verification_uses_the_injected_clock_not_the_wall_clock() {
    let timestamp = TIMESTAMP_MS;
    let signature = auth::sign(SECRET, KEY_ID, timestamp, METHOD, PATH, BODY.as_bytes());

    let mut headers = HeaderMap::new();
    headers.insert(HEADER_KEY_ID, HeaderValue::from_static(KEY_ID));
    headers.insert(
        HEADER_TIMESTAMP,
        HeaderValue::from_str(&timestamp.to_string()).unwrap(),
    );
    headers.insert(HEADER_SIGNATURE, HeaderValue::from_str(&signature).unwrap());

    let keys = HashMap::from([(KEY_ID.to_string(), SECRET.to_string())]);

    // Exactly at the vector's timestamp: accepted.
    assert!(auth::verify(
        &headers,
        METHOD,
        PATH,
        BODY.as_bytes(),
        &keys,
        300,
        timestamp
    )
    .is_ok());

    // Far in the future relative to the signature: expired.
    assert_eq!(
        auth::verify(
            &headers,
            METHOD,
            PATH,
            BODY.as_bytes(),
            &keys,
            300,
            timestamp + 10_000_000
        ),
        Err(auth::VerifyError::Expired)
    );
}

#[test]
fn signature_matches_the_cross_language_vector() {
    let produced = auth::sign(SECRET, KEY_ID, TIMESTAMP_MS, METHOD, PATH, BODY.as_bytes());
    assert_eq!(produced, EXPECTED_SIGNATURE);
}
