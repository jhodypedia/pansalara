//! Configuration resolution and validation.
//!
//! `Config::from_lookup` takes the variable source as a closure so these tests
//! never mutate the process environment; mutating it would make concurrently
//! running tests interfere with each other.

use std::collections::HashMap;

use elena_shared::config::Config;

fn config_from(pairs: &[(&str, &str)]) -> anyhow::Result<Config> {
    let map: HashMap<String, String> = pairs
        .iter()
        .map(|(k, v)| (k.to_string(), v.to_string()))
        .collect();

    Config::from_lookup("rust-gateway", move |key| map.get(key).cloned())
}

#[test]
fn defaults_are_development_safe() {
    let config = config_from(&[]).expect("empty environment must resolve");

    assert_eq!(config.environment, "development");
    assert_eq!(config.host, "0.0.0.0");
    assert_eq!(config.port, 7200);
    assert_eq!(config.database_max_connections, 10);
    // The development defaults make the service start; validate() is what
    // refuses them in production.
    assert_eq!(
        config.internal_keys.get("dev").map(String::as_str),
        Some("dev-secret")
    );
    assert!(!config.is_production());
}

#[test]
fn service_specific_names_win_over_the_generic_ones() {
    let config = config_from(&[
        ("RUST_GATEWAY_PORT", "7201"),
        ("SERVICE_PORT", "9999"),
        ("RUST_GATEWAY_HOST", "127.0.0.1"),
        ("SERVICE_HOST", "0.0.0.0"),
        ("RUST_GATEWAY_LOG_LEVEL", "debug"),
        ("RUST_LOG", "info"),
    ])
    .expect("resolution must succeed");

    assert_eq!(config.port, 7201);
    assert_eq!(config.host, "127.0.0.1");
    assert_eq!(config.log_level, "debug");
}

#[test]
fn generic_names_are_the_fallback() {
    let config = config_from(&[("SERVICE_PORT", "7300"), ("SERVICE_HOST", "10.0.0.5")])
        .expect("resolution must succeed");

    assert_eq!(config.port, 7300);
    assert_eq!(config.host, "10.0.0.5");
}

#[test]
fn a_non_numeric_port_is_a_named_error() {
    let error = config_from(&[("RUST_GATEWAY_PORT", "not-a-port")])
        .expect_err("a non-numeric port must fail");

    let message = error.to_string();
    assert!(
        message.contains("RUST_GATEWAY_PORT"),
        "error must name the offending variable, got: {message}"
    );
}

#[test]
fn the_replay_window_is_converted_from_milliseconds() {
    let config = config_from(&[("ELENA_INTERNAL_REPLAY_WINDOW_MS", "300000")]).expect("resolves");

    assert_eq!(config.internal_replay_window_secs, 300);
}

#[test]
fn validation_refuses_a_production_default_secret() {
    let config = config_from(&[("APP_ENV", "production")]).expect("resolution succeeds");

    let error = config
        .validate()
        .expect_err("production defaults must be refused");
    assert!(
        error.to_string().contains("development default"),
        "got: {error}"
    );
}

#[test]
fn validation_refuses_a_production_default_engine_secret() {
    let config = config_from(&[
        ("APP_ENV", "production"),
        ("ELENA_INTERNAL_KEY_ID", "prod-1"),
        ("ELENA_INTERNAL_KEY_SECRET", "a-real-secret-from-the-vault"),
    ])
    .expect("resolution succeeds");

    // Engine secret is still the development default.
    let error = config
        .validate()
        .expect_err("engine default must be refused");
    assert!(
        error.to_string().contains("ENGINE_KEY_SECRET"),
        "got: {error}"
    );
}

#[test]
fn validation_accepts_a_fully_configured_production() {
    let config = config_from(&[
        ("APP_ENV", "production"),
        ("ELENA_INTERNAL_KEY_ID", "prod-1"),
        ("ELENA_INTERNAL_KEY_SECRET", "a-real-secret-from-the-vault"),
        ("ENGINE_KEY_SECRET", "another-real-secret"),
        ("ELENA_INTERNAL_REPLAY_WINDOW_MS", "300000"),
    ])
    .expect("resolution succeeds");

    assert!(config.is_production());
    assert!(
        config.validate().is_ok(),
        "a real production config must pass"
    );
}

#[test]
fn key_rotation_keeps_both_keys_verifiable() {
    let config = config_from(&[
        ("ELENA_INTERNAL_KEY_ID", "new"),
        ("ELENA_INTERNAL_KEY_SECRET", "new-secret"),
        ("ELENA_INTERNAL_KEY_ID_PREVIOUS", "old"),
        ("ELENA_INTERNAL_KEY_SECRET_PREVIOUS", "old-secret"),
    ])
    .expect("resolves");

    assert_eq!(config.internal_keys.len(), 2);
    assert_eq!(
        config.internal_keys.get("new").map(String::as_str),
        Some("new-secret")
    );
    assert_eq!(
        config.internal_keys.get("old").map(String::as_str),
        Some("old-secret")
    );
}

#[test]
fn an_incomplete_previous_pair_is_ignored() {
    let config = config_from(&[
        ("ELENA_INTERNAL_KEY_ID", "new"),
        ("ELENA_INTERNAL_KEY_SECRET", "new-secret"),
        ("ELENA_INTERNAL_KEY_ID_PREVIOUS", "old"),
        // secret deliberately absent
    ])
    .expect("resolves");

    assert_eq!(config.internal_keys.len(), 1);
    assert!(!config.internal_keys.contains_key("old"));
}

#[test]
fn validation_refuses_a_negative_replay_window_in_production() {
    let config = config_from(&[
        ("APP_ENV", "production"),
        ("ELENA_INTERNAL_KEY_ID", "prod-1"),
        ("ELENA_INTERNAL_KEY_SECRET", "a-real-secret"),
        ("ENGINE_KEY_SECRET", "another-real-secret"),
        ("ELENA_INTERNAL_REPLAY_WINDOW_MS", "-1000"),
    ])
    .expect("resolves");

    let error = config
        .validate()
        .expect_err("a negative window must be refused");
    assert!(error.to_string().contains("replay window"), "got: {error}");
}
