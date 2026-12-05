//! Dependency health probes.
//!
//! Both probes perform real round trips and report the observed result. A probe
//! that never fails is indistinguishable from no probe at all.

use std::time::Instant;

use serde::Serialize;
use sqlx::PgPool;

#[derive(Debug, Clone, Serialize)]
pub struct ProbeResult {
    pub name: &'static str,
    pub ok: bool,
    pub detail: String,
}

pub async fn probe_database(pool: &PgPool) -> ProbeResult {
    let start = Instant::now();

    match sqlx::query_scalar::<_, i32>("SELECT 1")
        .fetch_one(pool)
        .await
    {
        Ok(_) => ProbeResult {
            name: "database",
            ok: true,
            detail: format!("responded in {}ms", start.elapsed().as_millis()),
        },
        // The driver error can embed the connection string (and therefore the
        // password), so only the error kind is reported.
        Err(error) => ProbeResult {
            name: "database",
            ok: false,
            detail: format!(
                "{:?}",
                error.as_database_error().map(|e| format!("{:?}", e.kind()))
            ),
        },
    }
}

pub async fn probe_redis(client: &redis::Client) -> ProbeResult {
    let start = Instant::now();

    match client.get_multiplexed_async_connection().await {
        Ok(mut connection) => {
            let pong: Result<String, _> = redis::cmd("PING").query_async(&mut connection).await;
            match pong {
                Ok(_) => ProbeResult {
                    name: "redis",
                    ok: true,
                    detail: format!("responded in {}ms", start.elapsed().as_millis()),
                },
                Err(_) => ProbeResult {
                    name: "redis",
                    ok: false,
                    detail: "PING failed".to_string(),
                },
            }
        }
        Err(_) => ProbeResult {
            name: "redis",
            ok: false,
            detail: "connection failed".to_string(),
        },
    }
}

#[derive(Debug, Serialize)]
pub struct ReadinessReport {
    pub ready: bool,
    pub checks: Vec<ProbeResult>,
}

pub async fn readiness(pool: &PgPool, redis: &redis::Client) -> ReadinessReport {
    let (database, redis_result) = tokio::join!(probe_database(pool), probe_redis(redis));

    let checks = vec![database, redis_result];
    let ready = checks.iter().all(|check| check.ok);

    ReadinessReport { ready, checks }
}
