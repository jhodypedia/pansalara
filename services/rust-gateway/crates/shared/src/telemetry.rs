//! Structured logging initialization.

use tracing_subscriber::fmt::format::FmtSpan;
use tracing_subscriber::EnvFilter;

use crate::config::Config;

/// Installs a JSON-capable tracing subscriber.
///
/// JSON is used in production so log aggregators can parse fields; a compact
/// human format is used in development so local output stays readable. Both
/// carry the service name and environment on every event.
pub fn init(config: &Config) {
    let filter = EnvFilter::try_new(&config.log_level)
        .unwrap_or_else(|_| EnvFilter::new("info"))
        .add_directive("sqlx=warn".parse().expect("static directive"))
        .add_directive("hyper=warn".parse().expect("static directive"));

    let builder = tracing_subscriber::fmt()
        .with_env_filter(filter)
        .with_span_events(FmtSpan::CLOSE)
        .with_target(true);

    if config.is_production() {
        builder
            .json()
            .with_current_span(true)
            .with_span_list(true)
            .with_ansi(false)
            .init();
    } else {
        builder.with_ansi(true).init();
    }
}

/// Convenience for emitting the boot banner in a consistent shape.
pub fn log_startup(config: &Config, capabilities: serde_json::Value) {
    tracing::info!(
        service = %config.service_name,
        environment = %config.environment,
        host = %config.host,
        port = config.port,
        capabilities = %capabilities,
        "service starting"
    );
}
