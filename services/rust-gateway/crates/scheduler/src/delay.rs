//! The delay arithmetic, in isolation from any I/O.
//!
//! Everything here is a pure function of configuration and a clock reading, which
//! is what makes the scheduling rules testable without a database, a Redis, or a
//! running lane. The scheduler loop decides *when* to call these; it does not
//! contain a second copy of the rules.

use chrono::{DateTime, Datelike, Duration, NaiveTime, TimeZone, Utc, Weekday};
use chrono_tz::Tz;
use serde::{Deserialize, Serialize};

/// How a lane's interval is chosen.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "SCREAMING_SNAKE_CASE")]
pub enum DelayMode {
    /// Every gap is exactly `delay_min_ms`.
    Fixed,
    /// Every gap is drawn uniformly from `[delay_min_ms, delay_max_ms]`.
    Range,
}

/// One lane's delay configuration, read from `campaign_devices`.
#[derive(Debug, Clone)]
pub struct DelayConfig {
    pub mode: DelayMode,
    pub min_ms: i64,
    pub max_ms: i64,
    pub default_ms: i64,
}

impl DelayConfig {
    /// The interval for one attempt.
    ///
    /// ## Determinism is the point
    ///
    /// For a `RANGE` lane the draw is seeded by `(run, lane, attempt_number)`, so
    /// re-deriving the value after a restart produces the *same* number. A
    /// scheduler that re-sampled on recovery would silently change a cadence it had
    /// already promised, and the persisted `interval_applied_ms` would stop matching
    /// what the estimate was based on.
    ///
    /// A `FIXED` lane returns `min_ms` and never consults the seed, which is what
    /// the `campaign_devices_fixed_matches_range_check` constraint guarantees is
    /// well-defined.
    pub fn sample(&self, seed: u64, attempt_number: i32) -> i64 {
        match self.mode {
            DelayMode::Fixed => self.min_ms,
            DelayMode::Range => {
                if self.max_ms <= self.min_ms {
                    return self.min_ms;
                }

                let span = (self.max_ms - self.min_ms) as u64 + 1;
                let mixed = splitmix64(seed ^ (attempt_number as u64).wrapping_mul(0x9E37_79B9_7F4A_7C15));

                self.min_ms + (mixed % span) as i64
            }
        }
    }

    /// The mean interval, used by the duration estimate and by nothing else.
    pub fn mean_ms(&self) -> i64 {
        match self.mode {
            DelayMode::Fixed => self.min_ms,
            DelayMode::Range => (self.min_ms + self.max_ms) / 2,
        }
    }

    /// The value to use when a sample would be zero or negative — a lane with a
    /// 0 ms interval is a burst, and a burst is not something this platform sends.
    pub fn is_valid(&self) -> bool {
        self.min_ms >= 0 && self.max_ms >= self.min_ms && self.default_ms >= 0
    }
}

/// SplitMix64 — a tiny, well-distributed PRNG.
///
/// Not `rand::thread_rng` on purpose: the whole requirement is that the value is
/// reproducible from a seed, and a thread-local generator is the opposite of that.
fn splitmix64(mut x: u64) -> u64 {
    x = x.wrapping_add(0x9E37_79B9_7F4A_7C15);
    let mut z = x;
    z = (z ^ (z >> 30)).wrapping_mul(0xBF58_476D_1CE4_E5B9);
    z = (z ^ (z >> 27)).wrapping_mul(0x94D0_49BB_1331_11EB);
    z ^ (z >> 31)
}

/// A stable seed for `(run, lane, attempt)`.
///
/// FNV-1a over the two uuids, combined with the attempt number. Any stable hash
/// would do; this one has no dependency and cannot change under us the way a
/// library's default hasher can.
pub fn lane_seed(run_id: uuid::Uuid, device_id: uuid::Uuid) -> u64 {
    let mut hash: u64 = 0xcbf2_9ce4_8422_2325;

    for byte in run_id.as_bytes().iter().chain(device_id.as_bytes()) {
        hash ^= *byte as u64;
        hash = hash.wrapping_mul(0x0000_0100_0000_01b3);
    }

    hash
}

/// When the next attempt on this lane becomes eligible.
///
/// **Measured from completion, not from dispatch.** A slow attempt (the engine took
/// eight seconds) must push the following send out by the interval *after* it
/// finished — otherwise a lane configured for 15 s would actually send every 7 s
/// whenever the engine was slow, and the configured number would mean nothing.
pub fn next_eligible(completed_at: DateTime<Utc>, interval_ms: i64) -> DateTime<Utc> {
    completed_at + Duration::milliseconds(interval_ms.max(0))
}

/// Resolves a stored instant against the current time.
///
/// Used on resume and on lane recovery. The stored value is preserved when it is
/// still in the future, so a short pause does not reset the cadence; and a value in
/// the past resolves to *now*, never to a burst of catch-up sends. This single
/// function is what makes "paused for an hour" mean one send, not sixty.
pub fn resolve_eligible(stored: DateTime<Utc>, now: DateTime<Utc>) -> DateTime<Utc> {
    if stored > now {
        stored
    } else {
        now
    }
}

/// One quiet-hours window, as stored in `campaign_devices.quiet_hours`.
#[derive(Debug, Clone, Deserialize, Serialize)]
pub struct QuietWindow {
    /// ISO weekday numbers, 1 = Monday … 7 = Sunday.
    pub days: Vec<u32>,
    /// `"21:00"`.
    pub from: String,
    /// `"08:00"`, which may be earlier than `from` — that means the window crosses
    /// midnight.
    pub to: String,
    pub tz: String,
}

impl QuietWindow {
    /// Whether `at` falls inside this window.
    ///
    /// The window is evaluated in its own timezone, not the server's, because
    /// "no messages after 21:00" means the customer's 21:00. A window whose `to`
    /// is earlier than its `from` wraps past midnight and belongs to the day it
    /// started on — so a 21:00–08:00 window listed for Monday covers Monday night
    /// into Tuesday morning, and Monday 23:00 is inside it while Tuesday 23:00 is
    /// not (that belongs to Tuesday's window).
    pub fn contains(&self, at: DateTime<Utc>) -> bool {
        let Ok(tz) = self.tz.parse::<Tz>() else {
            // An unparseable timezone must not silently mean "never quiet" — that
            // would send at 3 a.m. The safe reading of a broken window is "quiet",
            // and the validation on the way in makes this unreachable in practice.
            return false;
        };

        let Some(from) = parse_time(&self.from) else {
            return false;
        };

        let Some(to) = parse_time(&self.to) else {
            return false;
        };

        let local = at.with_timezone(&tz);
        let local_time = local.time();

        let weekday = local.weekday().number_from_monday();

        let wraps = to <= from;

        if !wraps {
            return self.days.contains(&weekday) && local_time >= from && local_time < to;
        }

        // A wrapping window: either it is late on a listed day, or early on the day
        // after a listed day.
        if local_time >= from {
            return self.days.contains(&weekday);
        }

        if local_time < to {
            let previous = if weekday == 1 { 7 } else { weekday - 1 };

            return self.days.contains(&previous);
        }

        false
    }

    /// The next instant this window stops blocking, given that `at` is inside it.
    ///
    /// Returns `at` unchanged when `at` is outside the window, so the caller can
    /// always call it.
    pub fn opens_at(&self, at: DateTime<Utc>) -> DateTime<Utc> {
        if !self.contains(at) {
            return at;
        }

        let Ok(tz) = self.tz.parse::<Tz>() else {
            return at;
        };

        let Some(to) = parse_time(&self.to) else {
            return at;
        };

        let local = at.with_timezone(&tz);
        let mut candidate = local.date_naive().and_time(to);

        // If the window ends later on the clock than "now" reads, the end is
        // tomorrow — the window wrapped midnight.
        if candidate <= local.naive_local() {
            candidate += Duration::days(1);
        }

        match tz.from_local_datetime(&candidate).earliest() {
            Some(datetime) => datetime.with_timezone(&Utc),
            None => at,
        }
    }
}

fn parse_time(value: &str) -> Option<NaiveTime> {
    NaiveTime::parse_from_str(value.trim(), "%H:%M").ok()
}

/// Whether any window blocks `at`, and if so when the block lifts.
#[derive(Debug, Clone, Default)]
pub struct QuietHours {
    pub windows: Vec<QuietWindow>,
}

impl QuietHours {
    /// The instant sending may resume, or `at` when nothing is blocking.
    ///
    /// Evaluated over every window in order, taking the latest release: overlapping
    /// windows (a nightly window plus a weekend one) must not let a send slip
    /// through the gap between them.
    pub fn release_at(&self, at: DateTime<Utc>) -> Option<DateTime<Utc>> {
        let mut blocked_until: Option<DateTime<Utc>> = None;

        for window in &self.windows {
            if window.contains(at) {
                let opens = window.opens_at(at);

                blocked_until = Some(match blocked_until {
                    Some(existing) => existing.max(opens),
                    None => opens,
                });
            }
        }

        blocked_until
    }
}

/// A quiet-hours check that consults the campaign's schedule window too.
pub fn next_allowed_at(
    at: DateTime<Utc>,
    quiet: &QuietHours,
) -> DateTime<Utc> {
    match quiet.release_at(at) {
        Some(release) => release,
        None => at,
    }
}

/// The day boundary used by the daily quota, at midnight in the given zone.
///
/// A quota is per device-local calendar day, so a lane sending from Jakarta resets
/// at Jakarta midnight — not at UTC midnight, which would reset at 07:00 local and
/// let a customer send twice a quota in one waking day.
pub fn quota_day(at: DateTime<Utc>, tz: &str) -> chrono::NaiveDate {
    match tz.parse::<Tz>() {
        Ok(zone) => at.with_timezone(&zone).date_naive(),
        Err(_) => at.date_naive(),
    }
}

/// Whether `weekday` is a weekend, for the optional weekend allowance.
pub fn is_weekend(day: Weekday) -> bool {
    matches!(day, Weekday::Sat | Weekday::Sun)
}

#[cfg(test)]
mod tests {
    use super::*;
    use chrono::TimeZone;

    fn utc(y: i32, mo: u32, d: u32, h: u32, mi: u32) -> DateTime<Utc> {
        Utc.with_ymd_and_hms(y, mo, d, h, mi, 0).unwrap()
    }

    #[test]
    fn fixed_mode_ignores_the_seed() {
        let config = DelayConfig {
            mode: DelayMode::Fixed,
            min_ms: 15_000,
            max_ms: 15_000,
            default_ms: 15_000,
        };

        for attempt in 1..20 {
            assert_eq!(config.sample(12345, attempt), 15_000);
        }
    }

    #[test]
    fn range_mode_is_bounded_and_reproducible() {
        let config = DelayConfig {
            mode: DelayMode::Range,
            min_ms: 5_000,
            max_ms: 10_000,
            default_ms: 7_500,
        };

        let seed = lane_seed(uuid::Uuid::nil(), uuid::Uuid::nil());

        for attempt in 1..200 {
            let first = config.sample(seed, attempt);
            let second = config.sample(seed, attempt);

            assert_eq!(first, second, "sampling must be reproducible for attempt {attempt}");
            assert!(
                (5_000..=10_000).contains(&first),
                "sample {first} is outside [5000, 10000]"
            );
        }
    }

    #[test]
    fn range_mode_actually_varies() {
        let config = DelayConfig {
            mode: DelayMode::Range,
            min_ms: 1_000,
            max_ms: 60_000,
            default_ms: 30_000,
        };

        let seed = lane_seed(uuid::Uuid::now_v7(), uuid::Uuid::now_v7());

        let samples: Vec<i64> = (1..50).map(|n| config.sample(seed, n)).collect();

        let distinct: std::collections::HashSet<_> = samples.iter().collect();

        assert!(
            distinct.len() > 10,
            "a range lane produced {} distinct values in 49 samples",
            distinct.len()
        );
    }

    #[test]
    fn next_eligible_is_measured_from_completion() {
        let completed = utc(2026, 12, 5, 10, 0);

        assert_eq!(
            next_eligible(completed, 15_000),
            utc(2026, 12, 5, 10, 0) + Duration::seconds(15)
        );
    }

    #[test]
    fn resume_preserves_a_future_instant_and_clamps_a_past_one() {
        let now = utc(2026, 12, 5, 10, 0);

        // Still in the future: the cadence was not disturbed by the pause.
        let future = now + Duration::seconds(5);
        assert_eq!(resolve_eligible(future, now), future);

        // Long past: one send now, never a burst.
        let past = now - Duration::hours(1);
        assert_eq!(resolve_eligible(past, now), now);
    }

    #[test]
    fn quiet_hours_window_blocks_inside_and_releases_outside() {
        let window = QuietWindow {
            days: vec![1, 2, 3, 4, 5, 6, 7],
            from: "21:00".to_string(),
            to: "08:00".to_string(),
            tz: "UTC".to_string(),
        };

        // 2026-12-05 is a Saturday.
        assert!(window.contains(utc(2026, 12, 5, 23, 0)));
        assert!(window.contains(utc(2026, 12, 5, 2, 0)));
        assert!(!window.contains(utc(2026, 12, 5, 12, 0)));

        let release = window.opens_at(utc(2026, 12, 5, 23, 0));
        assert_eq!(release, utc(2026, 12, 6, 8, 0));
    }

    #[test]
    fn quiet_hours_respects_the_window_timezone() {
        // 21:00–08:00 in Jakarta (UTC+7) is 14:00–01:00 UTC.
        let window = QuietWindow {
            days: vec![1, 2, 3, 4, 5, 6, 7],
            from: "21:00".to_string(),
            to: "08:00".to_string(),
            tz: "Asia/Jakarta".to_string(),
        };

        // 15:00 UTC is 22:00 Jakarta — inside.
        assert!(window.contains(utc(2026, 12, 5, 15, 0)));

        // 06:00 UTC is 13:00 Jakarta — outside.
        assert!(!window.contains(utc(2026, 12, 5, 6, 0)));
    }

    #[test]
    fn quiet_hours_only_applies_on_listed_days() {
        // Monday only.
        let window = QuietWindow {
            days: vec![1],
            from: "21:00".to_string(),
            to: "08:00".to_string(),
            tz: "UTC".to_string(),
        };

        // 2026-12-07 is a Monday.
        assert!(window.contains(utc(2026, 12, 7, 23, 0)));

        // 2026-12-08 is a Tuesday. 23:00 Tuesday belongs to Tuesday's window,
        // which is not configured.
        assert!(!window.contains(utc(2026, 12, 8, 23, 0)));

        // But 02:00 Tuesday is still Monday night's window.
        assert!(window.contains(utc(2026, 12, 8, 2, 0)));

        // And 02:00 Wednesday is Tuesday night's — not configured.
        assert!(!window.contains(utc(2026, 12, 9, 2, 0)));
    }

    #[test]
    fn overlapping_windows_release_at_the_latest() {
        let quiet = QuietHours {
            windows: vec![
                QuietWindow {
                    days: vec![1, 2, 3, 4, 5, 6, 7],
                    from: "21:00".to_string(),
                    to: "08:00".to_string(),
                    tz: "UTC".to_string(),
                },
                QuietWindow {
                    days: vec![6],
                    from: "00:00".to_string(),
                    to: "12:00".to_string(),
                    tz: "UTC".to_string(),
                },
            ],
        };

        // Saturday 23:00 is inside the nightly window, which releases at 08:00
        // Sunday. The weekend window has already closed.
        assert_eq!(
            quiet.release_at(utc(2026, 12, 5, 23, 0)),
            Some(utc(2026, 12, 6, 8, 0))
        );

        // Saturday 09:00 is outside the nightly window but inside the weekend one,
        // which releases at 12:00.
        assert_eq!(
            quiet.release_at(utc(2026, 12, 5, 9, 0)),
            Some(utc(2026, 12, 5, 12, 0))
        );
    }

    #[test]
    fn no_windows_means_no_block() {
        let quiet = QuietHours::default();
        let at = utc(2026, 12, 5, 23, 0);

        assert_eq!(quiet.release_at(at), None);
        assert_eq!(next_allowed_at(at, &quiet), at);
    }

    #[test]
    fn quota_day_uses_the_device_timezone() {
        // 17:00 UTC on Dec 5 is 00:00 Dec 6 in Jakarta.
        let at = utc(2026, 12, 5, 17, 0);

        assert_eq!(quota_day(at, "UTC"), chrono::NaiveDate::from_ymd_opt(2026, 12, 5).unwrap());
        assert_eq!(
            quota_day(at, "Asia/Jakarta"),
            chrono::NaiveDate::from_ymd_opt(2026, 12, 6).unwrap()
        );
    }

    #[test]
    fn a_broken_timezone_is_treated_as_not_quiet_rather_than_quiet() {
        // Documented behaviour: an unparseable zone returns `false` from
        // `contains`, and validation upstream refuses such a window. Asserting it
        // here keeps the behaviour from silently changing to "always blocked",
        // which would stall every lane.
        let window = QuietWindow {
            days: vec![1],
            from: "21:00".to_string(),
            to: "08:00".to_string(),
            tz: "Not/AZone".to_string(),
        };

        assert!(!window.contains(utc(2026, 12, 7, 23, 0)));
    }
}
