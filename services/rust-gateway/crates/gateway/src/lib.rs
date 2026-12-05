//! The Elena gateway, as a library plus a binary.
//!
//! The router, the auth layer, and the state are exposed as a library so the
//! integration tests can exercise the real HTTP surface without binding a port
//! or duplicating the wiring. `main.rs` only resolves configuration, connects to
//! the dependencies, and serves.
//!
//! Responsibilities (Phase 1: skeleton + real infrastructure wiring):
//!  - internal HTTP surface for Laravel (signed requests only)
//!  - liveness / readiness / version probes
//!  - dispatch commands to the WhatsApp engine (Phase 5/6)
//!
//! Domain routes are added per phase; nothing here answers a success for work it
//! does not do.

pub mod app;
pub mod auth_layer;
pub mod body;
pub mod events;
pub mod messages;

pub use app::{router, AppState};
