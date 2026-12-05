//! Elena scheduler service.
//!
//! Phase 1 establishes the process: real config validation, real Postgres and
//! Redis connections, real probes, clean shutdown. The scheduler work loop and its
//! authenticated routes arrive in their own phase and are never stubbed with a
//! success response beforehand.

use anyhow::Result;

#[tokio::main]
async fn main() -> Result<()> {
    elena_shared::service::run("rust-scheduler", |router| router).await
}
