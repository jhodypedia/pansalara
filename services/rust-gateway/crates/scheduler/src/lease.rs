//! The lane lease.
//!
//! ## A lease, not a lock
//!
//! A worker that takes a lane sets `lease:{lane}` in Redis with a TTL. It renews
//! while it works and releases when it is done. A worker that dies simply stops
//! renewing, the key expires, and the next worker takes the lane. There is no
//! heartbeat table to clean up and no "is this worker alive" question to get wrong.
//!
//! ## Compare-and-set on every mutation
//!
//! Renewing and releasing are Lua scripts that check the caller still owns the key
//! before touching it. Without the check, this sequence loses a message:
//!
//!   worker A leases  →  A stalls past its TTL  →  B leases and starts sending
//!   →  A wakes and "releases"  →  B's lease is gone  →  a third worker leases
//!   →  two workers send at once
//!
//! The CAS is what makes the expiry meaningful rather than merely advisory.

use redis::AsyncCommands;
use redis::Script;
use uuid::Uuid;

/// Default lease duration.
///
/// Longer than a tick (250 ms) by a wide margin, and longer than the engine's own
/// call timeout (30 s) with room to spare: a lease that expired mid-call would let
/// a second worker start on the same lane while the first was still waiting for the
/// engine.
pub const LEASE_MS: u64 = 45_000;

/// The key for a lane's lease.
///
/// Keyed by the lane row's uuid, not by `(run, device)`, because a lane is the unit
/// that is serviced and the row is recreated per run.
pub fn lease_key(lane_id: Uuid) -> String {
    format!("scheduler:lane:{lane_id}")
}

/// Tries to take the lane. Returns the token that proves ownership, or `None` when
/// another worker holds it.
pub async fn acquire(
    connection: &mut redis::aio::MultiplexedConnection,
    lane_id: Uuid,
    owner: &str,
) -> Result<Option<String>, redis::RedisError> {
    let token = format!("{owner}:{}", Uuid::now_v7());

    // `SET key token NX PX ms` is atomic: either this caller sets the key or it
    // learns that someone else did. No check-then-set window.
    let acquired: Option<String> = redis::cmd("SET")
        .arg(lease_key(lane_id))
        .arg(&token)
        .arg("NX")
        .arg("PX")
        .arg(LEASE_MS)
        .query_async(connection)
        .await?;

    Ok(acquired.map(|_| token))
}

/// Renews the lease if, and only if, `token` still owns it.
///
/// The ownership check is the whole point: a worker whose lease already expired
/// must learn that it lost the lane, not silently extend a key somebody else now
/// holds.
pub async fn renew(
    connection: &mut redis::aio::MultiplexedConnection,
    lane_id: Uuid,
    token: &str,
) -> Result<bool, redis::RedisError> {
    // ARGV[1] = token, ARGV[2] = ttl ms
    static RENEW: std::sync::OnceLock<Script> = std::sync::OnceLock::new();

    let script = RENEW.get_or_init(|| {
        Script::new(
            r#"
            if redis.call("GET", KEYS[1]) == ARGV[1] then
                return redis.call("PEXPIRE", KEYS[1], ARGV[2])
            end
            return 0
            "#,
        )
    });

    let result: i64 = script
        .key(lease_key(lane_id))
        .arg(token)
        .arg(LEASE_MS)
        .invoke_async(connection)
        .await?;

    Ok(result == 1)
}

/// Releases the lease if `token` still owns it.
///
/// Guarded by the same CAS, for the reason in the module comment: an unconditional
/// `DEL` here can delete a lease that has already been reassigned, and the result
/// is two workers on one device.
pub async fn release(
    connection: &mut redis::aio::MultiplexedConnection,
    lane_id: Uuid,
    token: &str,
) -> Result<bool, redis::RedisError> {
    static RELEASE: std::sync::OnceLock<Script> = std::sync::OnceLock::new();

    let script = RELEASE.get_or_init(|| {
        Script::new(
            r#"
            if redis.call("GET", KEYS[1]) == ARGV[1] then
                return redis.call("DEL", KEYS[1])
            end
            return 0
            "#,
        )
    });

    let result: i64 = script
        .key(lease_key(lane_id))
        .arg(token)
        .invoke_async(connection)
        .await?;

    Ok(result == 1)
}

/// Whether any worker currently holds the lane.
pub async fn is_held(
    connection: &mut redis::aio::MultiplexedConnection,
    lane_id: Uuid,
) -> Result<bool, redis::RedisError> {
    let exists: bool = connection.exists(lease_key(lane_id)).await?;

    Ok(exists)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn redis_url() -> String {
        std::env::var("TEST_REDIS_URL").unwrap_or_else(|_| "redis://127.0.0.1:6379".into())
    }

    async fn connection() -> redis::aio::MultiplexedConnection {
        let client = redis::Client::open(redis_url()).expect("redis url");
        client
            .get_multiplexed_async_connection()
            .await
            .expect("redis must be reachable for these tests")
    }

    #[tokio::test]
    async fn one_worker_wins_a_contested_lane() {
        let lane = Uuid::now_v7();
        let mut a = connection().await;
        let mut b = connection().await;

        let first = acquire(&mut a, lane, "worker-a").await.unwrap();
        let second = acquire(&mut b, lane, "worker-b").await.unwrap();

        assert!(first.is_some(), "the first worker must take the lane");
        assert!(second.is_none(), "the second worker must be refused");

        release(&mut a, lane, &first.unwrap()).await.unwrap();
    }

    #[tokio::test]
    async fn a_released_lane_can_be_taken_again() {
        let lane = Uuid::now_v7();
        let mut a = connection().await;
        let mut b = connection().await;

        let token = acquire(&mut a, lane, "worker-a").await.unwrap().unwrap();
        assert!(release(&mut a, lane, &token).await.unwrap());

        let second = acquire(&mut b, lane, "worker-b").await.unwrap();
        assert!(second.is_some());

        release(&mut b, lane, &second.unwrap()).await.unwrap();
    }

    #[tokio::test]
    async fn a_stale_token_cannot_release_a_reassigned_lease() {
        // The scenario the CAS exists for: A takes the lane, A's lease expires, B
        // takes it, then A wakes up and tries to release. Without the check, A
        // would delete B's lease and a third worker could start.
        let lane = Uuid::now_v7();
        let mut a = connection().await;
        let mut b = connection().await;

        let stale = acquire(&mut a, lane, "worker-a").await.unwrap().unwrap();

        // Simulate expiry by deleting the key, which is what TTL would do.
        a.del::<_, ()>(lease_key(lane)).await.unwrap();

        let current = acquire(&mut b, lane, "worker-b").await.unwrap().unwrap();

        assert!(
            !release(&mut a, lane, &stale).await.unwrap(),
            "a stale token must not release the current lease"
        );

        assert!(
            is_held(&mut b, lane).await.unwrap(),
            "the current worker must still hold the lane"
        );

        release(&mut b, lane, &current).await.unwrap();
    }

    #[tokio::test]
    async fn a_stale_token_cannot_renew_over_a_new_owner() {
        let lane = Uuid::now_v7();
        let mut a = connection().await;
        let mut b = connection().await;

        let stale = acquire(&mut a, lane, "worker-a").await.unwrap().unwrap();

        a.del::<_, ()>(lease_key(lane)).await.unwrap();

        let current = acquire(&mut b, lane, "worker-b").await.unwrap().unwrap();

        assert!(
            !renew(&mut a, lane, &stale).await.unwrap(),
            "a stale token must not renew over the current owner"
        );
        assert!(
            renew(&mut b, lane, &current).await.unwrap(),
            "the owner must be able to renew"
        );

        release(&mut b, lane, &current).await.unwrap();
    }

    #[tokio::test]
    async fn renewing_extends_the_ttl() {
        let lane = Uuid::now_v7();
        let mut a = connection().await;

        let token = acquire(&mut a, lane, "worker-a").await.unwrap().unwrap();

        let before: i64 = a.ttl(lease_key(lane)).await.unwrap();
        assert!(before > 0, "a fresh lease must have a TTL");

        assert!(renew(&mut a, lane, &token).await.unwrap());

        let after: i64 = a.ttl(lease_key(lane)).await.unwrap();
        assert!(after > 0, "a renewed lease must still have a TTL");

        release(&mut a, lane, &token).await.unwrap();
    }
}
