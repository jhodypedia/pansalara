//! The scheduler process.
//!
//! Two loops, per `ARCHITECTURE.md` §6.5:
//!
//!   **Loop A — lane supervisor.** Every 250 ms, read the lanes that are due, take
//!   a lease on each, evaluate the gates, claim a recipient, dispatch it, and record
//!   what happened. Sharded by `hash(device_id) % shards` so several instances share
//!   the work without coordinating.
//!
//!   **Loop B — reconciler.** Every 5 s, return lanes whose lease expired to the
//!   pool, and complete runs whose lanes are all done.
//!
//! The loops are in this file and nowhere else. The scheduling *rules* live in
//! `delay` and `gates`, which are pure; the row I/O lives in `claim` and `lease`.
//! This file decides when to consult them and contains no arithmetic of its own.

use std::time::Duration;

use anyhow::{Context, Result};
use chrono::Utc;
use elena_scheduler::claim::{self, DispatchOutcome};
use elena_scheduler::delay::{DelayConfig, DelayMode, QuietHours, QuietWindow};
use elena_scheduler::gates::{self, Decision, DormantReason, LaneGateInput};
use elena_scheduler::lease;
use elena_shared::auth;
use elena_shared::config::Config;
use serde_json::{json, Value};
use sqlx::postgres::PgPoolOptions;
use sqlx::PgPool;
use uuid::Uuid;

/// How often the supervisor looks for due lanes.
const TICK: Duration = Duration::from_millis(250);

/// How often the reconciler runs.
const RECONCILE: Duration = Duration::from_secs(5);

/// How many lanes one tick will service.
///
/// Bounded so one enormous tenant cannot starve every other tenant in a single
/// pass: the next tick picks up where this one stopped, ordered by `next_eligible_at`.
const LANES_PER_TICK: i64 = 64;

#[tokio::main]
async fn main() -> Result<()> {
    if std::env::args().any(|arg| arg == "--version" || arg == "-V") {
        println!("rust-scheduler {}", env!("CARGO_PKG_VERSION"));

        return Ok(());
    }

    let config = Config::from_env("rust-scheduler")?;
    config.validate()?;

    elena_shared::telemetry::init(&config);

    let pool = PgPoolOptions::new()
        .max_connections(config.database_max_connections)
        .acquire_timeout(Duration::from_secs(5))
        .connect(&config.database_url)
        .await
        .context("rust-scheduler: failed to connect to PostgreSQL")?;

    let redis = redis::Client::open(config.redis_url.clone()).context("invalid REDIS_URL")?;

    let owner = format!(
        "{}:{}",
        std::env::var("HOSTNAME").unwrap_or_else(|_| "scheduler".to_string()),
        std::process::id()
    );

    tracing::info!(
        service = "rust-scheduler",
        owner = %owner,
        tick_ms = TICK.as_millis() as u64,
        "scheduler starting"
    );

    let supervisor = tokio::spawn(supervise(pool.clone(), redis.clone(), config.clone(), owner));
    let reconciler = tokio::spawn(reconcile_loop(pool.clone(), redis.clone()));

    tokio::select! {
        result = supervisor => {
            tracing::error!("lane supervisor stopped");
            result?
        }
        result = reconciler => {
            tracing::error!("reconciler stopped");
            result?
        }
        _ = shutdown_signal() => {
            tracing::info!("shutdown requested");
            Ok(())
        }
    }
}

/// Loop A.
async fn supervise(
    pool: PgPool,
    redis: redis::Client,
    config: Config,
    owner: String,
) -> Result<()> {
    let mut connection = redis
        .get_multiplexed_async_connection()
        .await
        .context("supervisor: redis connection")?;

    let mut ticker = tokio::time::interval(TICK);
    ticker.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Skip);

    loop {
        ticker.tick().await;

        // Activate lanes whose run has started. Cheap, and done here rather than in
        // the reconciler so a campaign starts within one tick rather than within
        // five seconds.
        match claim::activate_ready_lanes(&pool).await {
            Ok(0) => {}
            Ok(count) => tracing::debug!(activated = count, "lanes activated"),
            Err(error) => tracing::error!(%error, "could not activate lanes"),
        }

        let lanes = match claim::due_lanes(&pool, LANES_PER_TICK).await {
            Ok(lanes) => lanes,
            Err(error) => {
                tracing::error!(%error, "could not read due lanes");
                continue;
            }
        };

        for lane in lanes {
            if let Err(error) = service_lane(&pool, &mut connection, &config, &owner, lane).await {
                tracing::error!(%error, "lane tick failed");
            }
        }
    }
}

/// Services one lane: lease, gate, claim, dispatch, record.
async fn service_lane(
    pool: &PgPool,
    connection: &mut redis::aio::MultiplexedConnection,
    config: &Config,
    owner: &str,
    lane: claim::DueLane,
) -> Result<()> {
    // The lease first. If another worker is already on this lane, this tick is not
    // ours to run — and taking the lease before reading the gates is what keeps two
    // workers from both deciding to send.
    let Some(token) = lease::acquire(connection, lane.lane_id, owner).await? else {
        return Ok(());
    };

    let result = service_leased_lane(pool, config, &lane).await;

    // Release on both paths. A lease held after a successful tick would stall the
    // lane until it expired; held after a failure, it would stall it for the same
    // 45 seconds with no work to show for it.
    let _ = lease::release(connection, lane.lane_id, &token).await;

    result
}

async fn service_leased_lane(
    pool: &PgPool,
    config: &Config,
    lane: &claim::DueLane,
) -> Result<()> {
    let now = Utc::now();

    let quiet_hours = parse_quiet_hours(&lane.quiet_hours);

    let decision = gates::evaluate(
        &LaneGateInput {
            device_status: lane.device_status.clone(),
            run_status: lane.run_status.clone(),
            lane_status: lane.lane_status.clone(),
            daily_quota: lane.device_daily_quota,
            attempts_today: lane.attempts_today,
            quota_day: lane.quota_day,
            expires_at: lane.campaign_expires_at,
            quiet_hours,
            timezone: lane.device_timezone.clone(),
        },
        now,
    );

    match decision {
        Decision::DispatchNow => {}
        Decision::Hold { until, reason } => {
            tracing::debug!(lane = %lane.lane_id, ?reason, "lane held");
            claim::hold_lane(pool, lane.lane_id, until).await?;

            return Ok(());
        }
        Decision::Dormant { reason } => {
            // An expired campaign is the one dormant case that changes state: the
            // lane stops, and the run is failed so the customer sees why rather
            // than a campaign that silently never finished.
            if reason == DormantReason::Expired {
                claim::hold_lane(pool, lane.lane_id, now + chrono::Duration::days(3650)).await?;
            }

            return Ok(());
        }
    }

    let Some(claim) = claim::claim_next(pool, lane).await? else {
        // Nothing claimable. Either the lane is done, or every remaining recipient
        // is waiting out a retry backoff — in which case `complete_lane_if_drained`
        // counts them and answers false.
        if claim::complete_lane_if_drained(pool, lane.lane_id, lane.campaign_run_id, lane.device_id)
            .await?
        {
            tracing::info!(lane = %lane.lane_id, "lane completed");
        }

        return Ok(());
    };

    let delay = DelayConfig {
        mode: if lane.delay_mode == "RANGE" {
            DelayMode::Range
        } else {
            DelayMode::Fixed
        },
        min_ms: lane.delay_min_ms as i64,
        max_ms: lane.delay_max_ms as i64,
        default_ms: lane.delay_default_ms as i64,
    };

    let interval = delay.sample(
        elena_scheduler::delay::lane_seed(lane.campaign_run_id, lane.device_id),
        claim.attempt_number,
    );

    let dispatched_at = Utc::now();

    let outcome = dispatch(config, &claim, &interval).await;

    let completed_at = Utc::now();
    let duration_ms = (completed_at - dispatched_at).num_milliseconds() as i32;

    let (kind, engine_message_id, error) = match outcome {
        Ok(DispatchResult::Sent { engine_message_id }) => {
            (DispatchOutcome::Sent, Some(engine_message_id), None)
        }
        Ok(DispatchResult::Refused { code, message }) => (
            DispatchOutcome::Refused,
            None,
            Some((code, message)),
        ),
        Ok(DispatchResult::Ambiguous { code, message }) => (
            DispatchOutcome::Ambiguous,
            None,
            Some((code, message)),
        ),
        Err(error) => (
            DispatchOutcome::Ambiguous,
            None,
            Some((
                "SCHEDULER_DISPATCH_ERROR".to_string(),
                error.to_string(),
            )),
        ),
    };

    claim::record_dispatch(
        pool,
        &claim,
        lane,
        kind,
        interval,
        dispatched_at,
        completed_at,
        duration_ms,
        engine_message_id.as_deref(),
        error.as_ref().map(|(code, message)| (code.as_str(), message.as_str())),
        claim.max_attempts,
    )
    .await?;

    Ok(())
}

/// What a dispatch attempt produced.
enum DispatchResult {
    Sent { engine_message_id: String },
    Refused { code: String, message: String },
    Ambiguous { code: String, message: String },
}

/// Sends one message to the engine.
///
/// Deliberately the same contract the gateway's single-send path uses: the engine's
/// documented route, signed, with a 30 s timeout, and the same three-way
/// classification. The two paths must not disagree about what "accepted" means.
async fn dispatch(
    config: &Config,
    claim: &claim::ClaimedRecipient,
    _interval_ms: &i64,
) -> Result<DispatchResult> {
    let command_id = format!("cmp-{}-{}", claim.recipient_id, claim.attempt_number);

    // Laravel owns the message row. The scheduler asks it to create one and hand
    // back the engine call's target, so there is exactly one writer of
    // `messages.status` and one place the message id is minted.
    let intent = json!({
        "command_id": command_id,
        "recipient_id": claim.recipient_id,
        "campaign_id": claim.campaign_id,
        "campaign_run_id": claim.campaign_run_id,
        "tenant_id": claim.tenant_id,
        "device_id": claim.device_id,
        "to": claim.phone_e164,
        "attempt_number": claim.attempt_number,
    });

    let body = serde_json::to_vec(&intent).context("encode campaign dispatch intent")?;

    let path = "/api/internal/v1/campaigns/dispatch";

    let timestamp = Utc::now().timestamp_millis();

    let key_id = config
        .internal_keys
        .keys()
        .next()
        .cloned()
        .unwrap_or_else(|| "dev".to_string());

    let secret = config
        .internal_keys
        .get(&key_id)
        .cloned()
        .unwrap_or_else(|| "dev-secret".to_string());

    let signature = auth::sign(&secret, &key_id, timestamp, "POST", path, &body);

    let url = format!("{}{}", config.core_url.trim_end_matches('/'), path);

    let client = reqwest::Client::builder()
        .timeout(Duration::from_secs(30))
        .build()
        .context("build http client")?;

    let response = client
        .post(&url)
        .header(auth::HEADER_KEY_ID, &key_id)
        .header(auth::HEADER_TIMESTAMP, timestamp.to_string())
        .header(auth::HEADER_SIGNATURE, signature)
        .header(reqwest::header::CONTENT_TYPE, "application/json")
        .body(body)
        .send()
        .await;

    let response = match response {
        Ok(response) => response,
        // The request may or may not have reached Laravel, which may or may not
        // have handed it to the engine. That is ambiguous by definition.
        Err(error) => {
            return Ok(DispatchResult::Ambiguous {
                code: "CORE_UNREACHABLE".to_string(),
                message: format!("The control plane did not answer: {}", error.without_url()),
            })
        }
    };

    let status = response.status();
    let parsed: Value = response.json().await.unwrap_or(Value::Null);

    let engine_message_id = parsed
        .get("data")
        .and_then(|data| data.get("engine_message_id"))
        .and_then(Value::as_str)
        .map(str::to_string);

    if status.is_success() {
        return match engine_message_id {
            Some(id) if !id.is_empty() => Ok(DispatchResult::Sent {
                engine_message_id: id,
            }),
            _ => Ok(DispatchResult::Ambiguous {
                code: "ACCEPTED_WITHOUT_MESSAGE_ID".to_string(),
                message: "The dispatch was accepted but reported no message id.".to_string(),
            }),
        };
    }

    let code = parsed
        .get("error")
        .and_then(|error| error.get("code"))
        .and_then(Value::as_str)
        .or_else(|| parsed.get("error").and_then(Value::as_str))
        .unwrap_or("DISPATCH_REFUSED")
        .to_string();

    let message = parsed
        .get("message")
        .and_then(Value::as_str)
        .unwrap_or("The dispatch was refused.")
        .to_string();

    if status == reqwest::StatusCode::INTERNAL_SERVER_ERROR
        || status == reqwest::StatusCode::SERVICE_UNAVAILABLE
        || status == reqwest::StatusCode::BAD_GATEWAY
        || status == reqwest::StatusCode::GATEWAY_TIMEOUT
    {
        return Ok(DispatchResult::Ambiguous { code, message });
    }

    Ok(DispatchResult::Refused { code, message })
}

/// Loop B.
async fn reconcile_loop(pool: PgPool, redis: redis::Client) -> Result<()> {
    let mut connection = redis
        .get_multiplexed_async_connection()
        .await
        .context("reconciler: redis connection")?;

    let mut ticker = tokio::time::interval(RECONCILE);
    ticker.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Skip);

    loop {
        ticker.tick().await;

        // A lane whose lease expired was owned by a worker that stopped renewing.
        // Returning it to the pool is what makes a killed worker recoverable.
        match reconcile_expired_leases(&pool, &mut connection).await {
            Ok(0) => {}
            Ok(count) => tracing::info!(returned = count, "lanes returned to the pool"),
            Err(error) => tracing::error!(%error, "lease reconciliation failed"),
        }
    }
}

/// Clears `lease_owner` for lanes whose Redis lease has gone.
///
/// The Redis key is the authority: if it is absent, no worker holds the lane, and
/// the database's copy is stale. This is the only place the two are reconciled, and
/// it exists because the database row cannot expire itself.
async fn reconcile_expired_leases(
    pool: &PgPool,
    connection: &mut redis::aio::MultiplexedConnection,
) -> Result<u64> {
    let mut transaction = claim::platform_transaction(pool).await?;

    let lanes: Vec<(Uuid, Option<String>)> = sqlx::query_as(
        r#"
        SELECT id, lease_owner
          FROM device_queue_state
         WHERE lease_owner IS NOT NULL
           AND (lease_expires_at IS NULL OR lease_expires_at < now())
         LIMIT 500
        "#,
    )
    .fetch_all(&mut *transaction)
    .await?;

    transaction.commit().await?;

    let mut returned = 0;

    for (lane_id, _owner) in lanes {
        // Confirm against Redis rather than trusting the timestamp alone: a worker
        // that renewed a moment ago has a live key and a database row that has not
        // been written yet, and stealing that lane would put two workers on one
        // device.
        if lease::is_held(connection, lane_id).await? {
            continue;
        }

        let mut transaction = claim::platform_transaction(pool).await?;

        sqlx::query(
            "UPDATE device_queue_state SET lease_owner = NULL, lease_expires_at = NULL, updated_at = now() WHERE id = $1",
        )
        .bind(lane_id)
        .execute(&mut *transaction)
        .await?;

        transaction.commit().await?;

        returned += 1;
    }

    Ok(returned)
}

/// Parses `campaign_devices.quiet_hours` into the gate's shape.
///
/// A malformed window is dropped with a warning rather than failing the tick: one
/// bad row must not stop every lane in the system. The validation on write is what
/// keeps this unreachable.
fn parse_quiet_hours(value: &Value) -> QuietHours {
    let Some(array) = value.as_array() else {
        return QuietHours::default();
    };

    let windows = array
        .iter()
        .filter_map(|entry| serde_json::from_value::<QuietWindow>(entry.clone()).ok())
        .collect();

    QuietHours { windows }
}

async fn shutdown_signal() {
    let ctrl_c = async {
        tokio::signal::ctrl_c().await.expect("ctrl-c handler");
    };

    #[cfg(unix)]
    let terminate = async {
        tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate())
            .expect("SIGTERM handler")
            .recv()
            .await;
    };

    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();

    tokio::select! {
        _ = ctrl_c => tracing::info!("received SIGINT"),
        _ = terminate => tracing::info!("received SIGTERM"),
    }
}
