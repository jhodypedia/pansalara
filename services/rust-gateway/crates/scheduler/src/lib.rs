//! The Elena campaign scheduler.
//!
//! ## What this service owns
//!
//! The *scheduling truth*: which lane may send next, when, and through which
//! device. It writes `device_queue_state`, `campaign_recipient_attempts` and the
//! recipient status transitions that follow a dispatch.
//!
//! ## What this service does not own
//!
//! `messages.status`. Laravel is the only writer of that column, and it applies
//! engine events idempotently. A second writer here would eventually disagree with
//! the first, and the customer would see two different answers for one message.
//!
//! ## Structure
//!
//! `delay` is pure arithmetic with no I/O: the interval, the quiet-hours clock, the
//! resume rule. It is where the scheduling semantics live, and it is unit-tested
//! without a database. The loop in `main` is the part that reads and writes rows,
//! and it is deliberately thin — it decides *when* to consult `delay`, and contains
//! no second copy of the rules.

pub mod claim;
pub mod delay;
pub mod gates;
pub mod lease;
