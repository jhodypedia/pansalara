//! Claiming a recipient and holding a lane lease.
//!
//! ## Two locks, two different jobs
//!
//! The **lane lease** answers "is any worker already servicing this lane". It is a
//! Redis `SET NX PX` with a CAS renew, so a worker that dies simply stops renewing
//! and the lane returns to the pool. There is no heartbeat table and no zombie
//! detection heuristic.
//!
//! The **recipient claim** answers "which row is next, and has anyone taken it".
//! It is a single `UPDATE ... WHERE id = (SELECT ... FOR UPDATE SKIP LOCKED)` so
//! two workers racing the same lane cannot claim the same recipient: the loser's
//! subquery skips the locked row and returns nothing.
//!
//! Neither replaces the other. The lease keeps two workers off one socket; the
//! claim keeps two workers off one recipient. A system with only one of them has a
//! hole, and the hole is a duplicate message.
//!
//! ## Every statement runs under the platform bypass
//!
//! The scheduler services every tenant in one pass, so it cannot set a tenant GUC.
//! `elena.platform_bypass` is the audited escape hatch the schema documents, and it
//! is set *inside* a transaction because `set_config(..., true)` is
//! transaction-local — setting it on a pooled connection and querying outside a
//! transaction silently does nothing.

use chrono::{DateTime, Utc};
use sqlx::{PgPool, Postgres, Transaction};
use uuid::Uuid;

/// A recipient this worker has taken ownership of.
#[derive(Debug, Clone)]
pub struct ClaimedRecipient {
    pub recipient_id: Uuid,
    pub tenant_id: Uuid,
    pub campaign_id: Uuid,
    pub campaign_run_id: Uuid,
    pub device_id: Uuid,
    pub phone_e164: String,
    pub position: i32,
    pub attempt_number: i32,
    pub max_attempts: i32,
    pub claim_token: Uuid,
}

/// Opens a transaction with the platform bypass set.
///
/// Every helper here goes through this, so the GUC can never be forgotten — and
/// forgetting it produces an empty result rather than an error, which is the kind
/// of bug that looks like "there is no work to do".
pub async fn platform_transaction(
    pool: &PgPool,
) -> Result<Transaction<'static, Postgres>, sqlx::Error> {
    let mut transaction = pool.begin().await?;

    sqlx::query("SELECT set_config('elena.platform_bypass', 'on', true)")
        .execute(&mut *transaction)
        .await?;

    Ok(transaction)
}

/// A lane that is due for a tick, as read from `device_queue_state`.
#[derive(Debug, Clone)]
pub struct DueLane {
    pub lane_id: Uuid,
    pub tenant_id: Uuid,
    pub campaign_id: Uuid,
    pub campaign_run_id: Uuid,
    pub device_id: Uuid,
    pub next_eligible_at: DateTime<Utc>,
    pub attempts_today: i32,
    pub quota_day: Option<chrono::NaiveDate>,
    pub last_completed_at: Option<DateTime<Utc>>,
    pub device_status: String,
    pub device_timezone: String,
    pub device_daily_quota: i32,
    pub run_status: String,
    pub lane_status: String,
    pub campaign_expires_at: Option<DateTime<Utc>>,
    pub delay_mode: String,
    pub delay_min_ms: i32,
    pub delay_max_ms: i32,
    pub delay_default_ms: i32,
    pub quiet_hours: serde_json::Value,
}

/// Reads the lanes that are due, with everything the gates need, in one query.
///
/// One query rather than N+1 lookups because the tick budget is 250 ms across all
/// tenants; three extra round trips per lane would make the interval meaningless.
///
/// `SKIP LOCKED` on the lane rows is what lets several scheduler instances share
/// the work: a second instance skips a lane another instance is already reading
/// rather than duplicating it.
pub async fn due_lanes(pool: &PgPool, limit: i64) -> Result<Vec<DueLane>, sqlx::Error> {
    let mut transaction = platform_transaction(pool).await?;

    let rows = sqlx::query_as::<_, DueLaneRow>(
        r#"
        SELECT
            dqs.id              AS lane_id,
            dqs.tenant_id       AS tenant_id,
            cr.campaign_id      AS campaign_id,
            dqs.campaign_run_id AS campaign_run_id,
            dqs.device_id       AS device_id,
            dqs.next_eligible_at AS next_eligible_at,
            dqs.attempts_today  AS attempts_today,
            dqs.quota_day       AS quota_day,
            dqs.last_completed_at AS last_completed_at,
            dqs.status          AS lane_status,
            d.status            AS device_status,
            d.timezone          AS device_timezone,
            d.daily_quota       AS device_daily_quota,
            cr.status           AS run_status,
            c.expires_at        AS campaign_expires_at,
            cd.delay_mode       AS delay_mode,
            cd.delay_min_ms     AS delay_min_ms,
            cd.delay_max_ms     AS delay_max_ms,
            cd.delay_default_ms AS delay_default_ms,
            cd.quiet_hours      AS quiet_hours
          FROM device_queue_state dqs
          JOIN campaign_runs cr   ON cr.id = dqs.campaign_run_id
          JOIN campaigns c        ON c.id = cr.campaign_id
          JOIN whatsapp_devices d ON d.id = dqs.device_id
          JOIN campaign_devices cd
               ON cd.campaign_id = cr.campaign_id AND cd.device_id = dqs.device_id
         WHERE dqs.status = 'RUNNING'
           AND dqs.next_eligible_at <= now()
           AND (dqs.lease_expires_at IS NULL OR dqs.lease_expires_at < now())
           AND d.deleted_at IS NULL
         ORDER BY dqs.next_eligible_at
         LIMIT $1
           FOR UPDATE OF dqs SKIP LOCKED
        "#,
    )
    .bind(limit)
    .fetch_all(&mut *transaction)
    .await?;

    transaction.commit().await?;

    Ok(rows.into_iter().map(DueLane::from).collect())
}

/// Claims the next recipient on a lane, atomically.
///
/// Returns `None` when the lane has nothing left to send — which is the signal to
/// complete the lane, not an error.
///
/// ## Why one statement
///
/// The subquery selects the next row by `position` with `FOR UPDATE SKIP LOCKED`,
/// and the outer `UPDATE` takes it. Splitting this into a `SELECT` followed by an
/// `UPDATE` would open a window in which two workers both see the same row; the
/// single statement is what makes C11 (two workers racing one lane) pass rather
/// than merely usually pass.
///
/// ## `attempt_number` is computed inside the statement
///
/// A retry must get number *n+1*. Computing it in PHP and writing it back would
/// let two concurrent retries both claim number two and then collide on the unique
/// index — which is safe, but it turns a normal race into a 500.
pub async fn claim_next(
    pool: &PgPool,
    lane: &DueLane,
) -> Result<Option<ClaimedRecipient>, sqlx::Error> {
    let mut transaction = platform_transaction(pool).await?;

    let claim_token = Uuid::now_v7();

    let row = sqlx::query_as::<_, ClaimRow>(
        r#"
        UPDATE campaign_recipients
           SET status = 'PROCESSING',
               claim_token = $3,
               claimed_at = now(),
               last_attempt_at = now(),
               attempt_count = attempt_count + 1,
               updated_at = now()
         WHERE id = (
                 SELECT r.id
                   FROM campaign_recipients r
                  WHERE r.campaign_run_id = $1
                    AND r.device_id = $2
                    AND r.status IN ('QUEUED','RETRY_READY')
                    AND (r.retry_ready_at IS NULL OR r.retry_ready_at <= now())
                  ORDER BY r.position
                  LIMIT 1
                    FOR UPDATE SKIP LOCKED
               )
        RETURNING id, tenant_id, campaign_id, campaign_run_id, device_id,
                  phone_e164, position, attempt_count, max_attempts
        "#,
    )
    .bind(lane.campaign_run_id)
    .bind(lane.device_id)
    .bind(claim_token)
    .fetch_optional(&mut *transaction)
    .await?;

    transaction.commit().await?;

    Ok(row.map(|row| ClaimedRecipient {
        recipient_id: row.id,
        tenant_id: row.tenant_id,
        campaign_id: row.campaign_id,
        campaign_run_id: row.campaign_run_id,
        device_id: row.device_id,
        phone_e164: row.phone_e164,
        position: row.position,
        attempt_number: row.attempt_count as i32,
        max_attempts: row.max_attempts as i32,
        claim_token,
    }))
}

/// How a dispatch ended, as far as the scheduler records it.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum DispatchOutcome {
    /// The engine produced a message id.
    Sent,
    /// A documented refusal before transmission. Retryable.
    Refused,
    /// The call was made and no outcome was established. Never retried.
    Ambiguous,
}

impl DispatchOutcome {
    /// The attempt row's status for this outcome.
    ///
    /// `COMPLETED` rather than `SENT`: the attempt table records *attempts*, and
    /// "this attempt finished successfully" is what it knows. The message's own
    /// status lives on `messages`, written by Laravel.
    pub fn attempt_status(self) -> &'static str {
        match self {
            DispatchOutcome::Sent => "COMPLETED",
            DispatchOutcome::Refused => "FAILED",
            DispatchOutcome::Ambiguous => "UNKNOWN",
        }
    }

    /// The recipient status this outcome implies.
    ///
    /// A refusal becomes `RETRY_READY` when attempts remain, and `FAILED` when they
    /// do not — the caller decides, because only it knows the attempt budget.
    pub fn recipient_status(self, attempts_remaining: bool) -> &'static str {
        match self {
            DispatchOutcome::Sent => "SENT",
            DispatchOutcome::Refused => {
                if attempts_remaining {
                    "RETRY_READY"
                } else {
                    "FAILED"
                }
            }
            DispatchOutcome::Ambiguous => "UNKNOWN",
        }
    }

    pub fn failure_class(self) -> Option<&'static str> {
        match self {
            DispatchOutcome::Sent => None,
            DispatchOutcome::Refused => Some("PRE_TRANSMISSION"),
            DispatchOutcome::Ambiguous => Some("AMBIGUOUS"),
        }
    }
}

/// Records the attempt, settles the recipient, and advances the lane — in one
/// transaction.
///
/// ## All three or none
///
/// If the attempt were written and the lane not advanced, the lane would
/// immediately re-dispatch the same recipient. If the lane advanced and the
/// attempt were not written, the attempt log would have a hole exactly where a
/// message was sent. The transaction is what makes "one recipient, one attempt, one
/// cadence step" true rather than approximately true.
///
/// ## `next_eligible_at` is computed from completion
///
/// `completed_at` is passed in rather than read from `now()` so that the interval
/// is measured from when the engine answered, not from when this statement ran. The
/// difference is the dispatch latency, and it is exactly what C15 asserts.
#[allow(clippy::too_many_arguments)]
pub async fn record_dispatch(
    pool: &PgPool,
    claim: &ClaimedRecipient,
    lane: &DueLane,
    outcome: DispatchOutcome,
    interval_applied_ms: i64,
    dispatched_at: DateTime<Utc>,
    completed_at: DateTime<Utc>,
    duration_ms: i32,
    engine_message_id: Option<&str>,
    error: Option<(&str, &str)>,
    max_attempts: i32,
) -> Result<(), sqlx::Error> {
    let mut transaction = platform_transaction(pool).await?;

    let attempts_remaining = claim.attempt_number < max_attempts;

    sqlx::query(
        r#"
        INSERT INTO campaign_recipient_attempts (
            id, tenant_id, campaign_run_id, campaign_recipient_id, device_id,
            attempt_number, status, interval_applied_ms, dispatch_at, dispatched_at,
            completed_at, duration_ms, engine_message_id, failure_class,
            error_code, error_message, correlation_id, created_at
        ) VALUES (
            $1, $2, $3, $4, $5, $6, $7, $8, $9, $10, $11, $12, $13, $14, $15, $16, $17, now()
        )
        ON CONFLICT (campaign_recipient_id, attempt_number) DO NOTHING
        "#,
    )
    .bind(Uuid::now_v7())
    .bind(claim.tenant_id)
    .bind(claim.campaign_run_id)
    .bind(claim.recipient_id)
    .bind(claim.device_id)
    .bind(claim.attempt_number as i16)
    .bind(outcome.attempt_status())
    .bind(interval_applied_ms as i32)
    .bind(dispatched_at)
    .bind(dispatched_at)
    .bind(completed_at)
    .bind(duration_ms)
    .bind(engine_message_id)
    .bind(outcome.failure_class())
    .bind(error.map(|(code, _)| code))
    .bind(error.map(|(_, message)| message))
    .bind(format!("lane-{}", lane.lane_id))
    .execute(&mut *transaction)
    .await?;

    // Settle the recipient. The `claim_token` predicate is the guard: a recipient
    // re-claimed by a recovering worker after a lease expiry must not have its
    // status overwritten by the worker that lost it.
    sqlx::query(
        r#"
        UPDATE campaign_recipients
           SET status = $2,
               failure_class = $3,
               failure_reason = $4,
               claim_token = NULL,
               claimed_at = NULL,
               retry_ready_at = CASE WHEN $2 = 'RETRY_READY' THEN now() + interval '30 seconds' ELSE NULL END,
               sent_at = CASE WHEN $2 = 'SENT' THEN $5::timestamptz ELSE sent_at END,
               completed_at = CASE WHEN $2 IN ('SENT','FAILED','UNKNOWN','SKIPPED') THEN $5::timestamptz ELSE completed_at END,
               updated_at = now()
         WHERE id = $1
           AND claim_token = $6
        "#,
    )
    .bind(claim.recipient_id)
    .bind(outcome.recipient_status(attempts_remaining))
    .bind(outcome.failure_class())
    .bind(error.map(|(_, message)| message))
    .bind(completed_at)
    .bind(claim.claim_token)
    .execute(&mut *transaction)
    .await?;

    // Advance the lane. `attempts_today` is reset when the stored day is not the
    // current one, so the counter never needs a separate midnight job.
    sqlx::query(
        r#"
        UPDATE device_queue_state
           SET next_eligible_at = $2,
               last_completed_at = $3,
               last_dispatch_at = $3,
               cursor_recipient_id = $4,
               current_recipient_id = NULL,
               attempts_today = CASE WHEN quota_day IS DISTINCT FROM $5::date THEN 1 ELSE attempts_today + 1 END,
               quota_day = $5::date,
               updated_at = now()
         WHERE id = $1
        "#,
    )
    .bind(lane.lane_id)
    .bind(crate::delay::next_eligible(completed_at, interval_applied_ms))
    .bind(completed_at)
    .bind(claim.recipient_id)
    .bind(crate::delay::quota_day(completed_at, &lane.device_timezone))
    .execute(&mut *transaction)
    .await?;

    transaction.commit().await?;

    Ok(())
}

/// Holds a lane until an instant without recording an attempt.
///
/// Used when a gate refused. The recipient is *not* consumed: a disconnected phone
/// must not shrink the audience.
pub async fn hold_lane(
    pool: &PgPool,
    lane_id: Uuid,
    until: DateTime<Utc>,
) -> Result<(), sqlx::Error> {
    let mut transaction = platform_transaction(pool).await?;

    sqlx::query("UPDATE device_queue_state SET next_eligible_at = $2, updated_at = now() WHERE id = $1")
        .bind(lane_id)
        .bind(until)
        .execute(&mut *transaction)
        .await?;

    transaction.commit().await?;

    Ok(())
}

/// Marks a lane complete once it has no claimable recipients left.
///
/// Guarded on the recipient count rather than on "the last claim returned nothing",
/// because a retryable failure puts a recipient back into `RETRY_READY` and the
/// lane must not complete underneath it.
pub async fn complete_lane_if_drained(
    pool: &PgPool,
    lane_id: Uuid,
    run_id: Uuid,
    device_id: Uuid,
) -> Result<bool, sqlx::Error> {
    let mut transaction = platform_transaction(pool).await?;

    let remaining: i64 = sqlx::query_scalar(
        r#"
        SELECT count(*)
          FROM campaign_recipients
         WHERE campaign_run_id = $1
           AND device_id = $2
           AND status IN ('QUEUED','PROCESSING','RETRY_READY')
        "#,
    )
    .bind(run_id)
    .bind(device_id)
    .fetch_one(&mut *transaction)
    .await?;

    if remaining > 0 {
        transaction.commit().await?;

        return Ok(false);
    }

    // `COMPLETED` is not in `lane_one_active_per_device_uq`, so this also releases
    // the device for whichever campaign is queued behind it.
    sqlx::query(
        "UPDATE device_queue_state SET status = 'COMPLETED', lease_owner = NULL, lease_expires_at = NULL, updated_at = now() WHERE id = $1",
    )
    .bind(lane_id)
    .execute(&mut *transaction)
    .await?;

    transaction.commit().await?;

    Ok(true)
}

/// Promotes `QUEUED` lanes to `RUNNING` for runs that have started.
///
/// A separate pass rather than part of the tick, because it is about *starting*
/// work and the tick is about doing it. The unique index on holding statuses means
/// a second campaign for the same device stays `QUEUED` here rather than erroring:
/// the insert is skipped, not retried.
pub async fn activate_ready_lanes(pool: &PgPool) -> Result<u64, sqlx::Error> {
    let mut transaction = platform_transaction(pool).await?;

    // Lanes whose run is running, whose device has no other holding lane, and which
    // have not been activated yet.
    let result = sqlx::query(
        r#"
        UPDATE device_queue_state dqs
           SET status = 'RUNNING',
               next_eligible_at = GREATEST(dqs.next_eligible_at, now()),
               updated_at = now()
         WHERE dqs.status = 'QUEUED'
           AND EXISTS (
                 SELECT 1 FROM campaign_runs cr
                  WHERE cr.id = dqs.campaign_run_id AND cr.status = 'RUNNING'
               )
           AND NOT EXISTS (
                 SELECT 1 FROM device_queue_state other
                  WHERE other.device_id = dqs.device_id
                    AND other.id <> dqs.id
                    AND other.status IN ('RUNNING','PAUSED','PAUSED_DEVICE','PAUSED_ENGINE')
               )
        "#,
    )
    .execute(&mut *transaction)
    .await?;

    transaction.commit().await?;

    Ok(result.rows_affected())
}

#[derive(sqlx::FromRow)]
struct DueLaneRow {
    lane_id: Uuid,
    tenant_id: Uuid,
    campaign_id: Uuid,
    campaign_run_id: Uuid,
    device_id: Uuid,
    next_eligible_at: DateTime<Utc>,
    attempts_today: i32,
    quota_day: Option<chrono::NaiveDate>,
    last_completed_at: Option<DateTime<Utc>>,
    lane_status: String,
    device_status: String,
    device_timezone: String,
    device_daily_quota: i32,
    run_status: String,
    campaign_expires_at: Option<DateTime<Utc>>,
    delay_mode: String,
    delay_min_ms: i32,
    delay_max_ms: i32,
    delay_default_ms: i32,
    quiet_hours: serde_json::Value,
}

impl From<DueLaneRow> for DueLane {
    fn from(row: DueLaneRow) -> Self {
        Self {
            lane_id: row.lane_id,
            tenant_id: row.tenant_id,
            campaign_id: row.campaign_id,
            campaign_run_id: row.campaign_run_id,
            device_id: row.device_id,
            next_eligible_at: row.next_eligible_at,
            attempts_today: row.attempts_today,
            quota_day: row.quota_day,
            last_completed_at: row.last_completed_at,
            device_status: row.device_status,
            device_timezone: row.device_timezone,
            device_daily_quota: row.device_daily_quota,
            run_status: row.run_status,
            lane_status: row.lane_status,
            campaign_expires_at: row.campaign_expires_at,
            delay_mode: row.delay_mode,
            delay_min_ms: row.delay_min_ms,
            delay_max_ms: row.delay_max_ms,
            delay_default_ms: row.delay_default_ms,
            quiet_hours: row.quiet_hours,
        }
    }
}

#[derive(sqlx::FromRow)]
struct ClaimRow {
    id: Uuid,
    tenant_id: Uuid,
    campaign_id: Uuid,
    campaign_run_id: Uuid,
    device_id: Uuid,
    phone_e164: String,
    position: i32,
    attempt_count: i16,
    max_attempts: i16,
}
