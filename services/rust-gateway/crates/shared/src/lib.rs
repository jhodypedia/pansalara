//! Shared infrastructure for every Elena Rust service.
//!
//! This crate holds the pieces that must behave identically across the gateway,
//! scheduler, event processor and webhook workers: configuration, structured
//! logging, internal HMAC authentication, error shapes, and dependency health.

pub mod auth;
pub mod config;
pub mod error;
pub mod health;
pub mod service;
pub mod telemetry;
