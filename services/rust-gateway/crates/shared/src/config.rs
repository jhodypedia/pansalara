use std::collections::HashMap;
use std::env;

use anyhow::{Context, Result};

/// Runtime configuration for a Rust service, resolved once at startup.
///
/// Every field has an explicit default so a missing variable never silently
/// changes behaviour. Values that are unsafe to default (secrets in
/// production) are validated in [`Config::validate`] instead of being given a
/// pretend value.
#[derive(Debug, Clone)]
pub struct Config {
    pub service_name: String,
    pub environment: String,
    pub host: String,
    pub port: u16,
    pub log_level: String,
    pub database_url: String,
    pub database_max_connections: u32,
    pub redis_url: String,
    pub engine_url: String,
    /// The Laravel control plane. The gateway forwards state changes it observed
    /// to Laravel rather than writing Laravel's domain tables itself: one writer
    /// per column is what keeps `messages.status` free of races.
    pub core_url: String,
    pub engine_key_id: String,
    pub engine_key_secret: String,
    pub internal_keys: HashMap<String, String>,
    pub internal_replay_window_secs: i64,
}

impl Config {
    pub fn from_env(service_name: &str) -> Result<Self> {
        Self::from_lookup(service_name, |key| env::var(key).ok())
    }

    /// The same resolution against an arbitrary variable source.
    ///
    /// Taken as a closure so the tests can exercise `resolve`/`validate` with a
    /// fixed map instead of mutating the process environment, which would make
    /// concurrently running tests race with each other.
    pub fn from_lookup<F>(service_name: &str, lookup: F) -> Result<Self>
    where
        F: Fn(&str) -> Option<String>,
    {
        let internal_keys = read_internal_keys(&lookup);

        // Each service reads its own `<SERVICE>_PORT`/`_HOST`/`_LOG_LEVEL`
        // first so several can run in one compose file without colliding, then
        // falls back to the generic names, then to the default.
        let prefix = service_name.to_uppercase().replace('-', "_");
        let port_key = format!("{prefix}_PORT");
        let host_key = format!("{prefix}_HOST");
        let log_key = format!("{prefix}_LOG_LEVEL");

        let env_or = |key: &str, default: &str| lookup(key).unwrap_or_else(|| default.to_string());

        Ok(Self {
            service_name: service_name.to_string(),
            environment: env_or("APP_ENV", "development"),
            host: env_or(&host_key, &env_or("SERVICE_HOST", "0.0.0.0")),
            port: env_or(&port_key, &env_or("SERVICE_PORT", "7200"))
                .parse()
                .with_context(|| format!("{port_key} must be a number"))?,
            log_level: env_or(&log_key, &env_or("RUST_LOG", "info")),
            database_url: env_or(
                "DATABASE_URL",
                "postgres://elena:elena_dev_password@127.0.0.1:5432/elena",
            ),
            database_max_connections: env_or("DATABASE_MAX_CONNECTIONS", "10")
                .parse()
                .context("DATABASE_MAX_CONNECTIONS must be a number")?,
            redis_url: env_or("REDIS_URL", "redis://127.0.0.1:6379"),
            engine_url: env_or("ENGINE_URL", "http://127.0.0.1:7100"),
            core_url: env_or("CORE_URL", "http://127.0.0.1:7321"),
            engine_key_id: env_or("ENGINE_KEY_ID", "dev"),
            engine_key_secret: env_or("ENGINE_KEY_SECRET", "dev-secret"),
            internal_keys,
            internal_replay_window_secs: env_or("ELENA_INTERNAL_REPLAY_WINDOW_MS", "300000")
                .parse::<i64>()
                .context("ELENA_INTERNAL_REPLAY_WINDOW_MS must be a number")?
                / 1000,
        })
    }

    /// Fails fast on configurations that would be silently insecure.
    ///
    /// Guessing here would mean running production with a published default
    /// secret, so these are hard failures rather than warnings.
    pub fn validate(&self) -> Result<()> {
        if self.internal_keys.is_empty() {
            anyhow::bail!("no internal keys configured: signed requests could never be verified");
        }

        if self.environment == "production" {
            if self
                .internal_keys
                .values()
                .any(|secret| secret == "dev-secret" || secret.is_empty())
            {
                anyhow::bail!(
                    "internal key secret must not be the development default in production"
                );
            }

            if self.engine_key_secret == "dev-secret" || self.engine_key_secret.is_empty() {
                anyhow::bail!(
                    "ENGINE_KEY_SECRET must not be the development default in production"
                );
            }

            if self.internal_replay_window_secs <= 0 {
                anyhow::bail!("the internal replay window must be positive");
            }
        }

        Ok(())
    }

    pub fn is_production(&self) -> bool {
        self.environment == "production"
    }
}

fn read_internal_keys<F>(lookup: &F) -> HashMap<String, String>
where
    F: Fn(&str) -> Option<String>,
{
    let mut keys = HashMap::new();

    let current_id = lookup("ELENA_INTERNAL_KEY_ID").unwrap_or_else(|| "dev".to_string());
    let current_secret =
        lookup("ELENA_INTERNAL_KEY_SECRET").unwrap_or_else(|| "dev-secret".to_string());
    keys.insert(current_id, current_secret);

    // A rotation keeps the previous key accepted until it is explicitly removed.
    if let (Some(id), Some(secret)) = (
        lookup("ELENA_INTERNAL_KEY_ID_PREVIOUS"),
        lookup("ELENA_INTERNAL_KEY_SECRET_PREVIOUS"),
    ) {
        if !id.is_empty() && !secret.is_empty() {
            keys.insert(id, secret);
        }
    }

    keys
}
