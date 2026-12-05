//! The gates a lane must pass before it may dispatch, in order.
//!
//! ## Why the order is normative
//!
//! The gates are ordered cheapest-and-most-decisive first. A disconnected device
//! makes every other question irrelevant, so it is asked first. Expiry is asked
//! near the end because it is the least likely to change between ticks.
//!
//! The order matters for behaviour, not just performance: a gate failure sets
//! `next_eligible_at` to that gate's re-open time, so asking the wrong gate first
//! means a lane wakes up for a reason that is already stale.
//!
//! ## A gate failure is never an attempt
//!
//! If a gate refuses, no `campaign_recipient_attempts` row is created and the
//! recipient is not consumed. Consuming a recipient because a phone happened to be
//! offline would silently shrink the audience.

use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};

use crate::delay::{self, QuietHours};

/// The state a single lane is in with respect to its dependencies.
#[derive(Debug, Clone)]
pub struct LaneGateInput {
    /// `whatsapp_devices.status`.
    pub device_status: String,
    /// `campaign_runs.status`.
    pub run_status: String,
    /// The lane's `status` in `device_queue_state`.
    pub lane_status: String,
    /// `whatsapp_devices.daily_quota`.
    pub daily_quota: i32,
    /// The lane's `attempts_today`, as stored.
    pub attempts_today: i32,
    /// The calendar day `attempts_today` refers to, in the device's zone.
    ///
    /// Stored alongside the counter because a counter without its day is not a
    /// daily counter: `attempts_today = 100` means "this lane is done" only if it
    /// refers to *today*. A lane that has not run since yesterday has
    /// `attempts_today = 100` and a full budget, and treating those the same would
    /// silence a lane for hours for no reason.
    pub quota_day: Option<chrono::NaiveDate>,
    /// `campaigns.expires_at`.
    pub expires_at: Option<DateTime<Utc>>,
    pub quiet_hours: QuietHours,
    /// The device's timezone, for the daily quota boundary.
    pub timezone: String,
}

/// The decision for one candidate lane this tick.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Decision {
    /// Send: the lane may claim the next recipient immediately.
    DispatchNow,
    /// Hold until the given instant, for the given reason. No attempt is made.
    Hold { until: DateTime<Utc>, reason: HoldReason },
    /// Stop servicing this lane: its run or the lane itself is not live.
    Dormant { reason: DormantReason },
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "SCREAMING_SNAKE_CASE")]
pub enum HoldReason {
    DeviceDisconnected,
    DailyQuotaReached,
    QuietHours,
    NotYetEligible,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "SCREAMING_SNAKE_CASE")]
pub enum DormantReason {
    RunNotRunning,
    LaneNotRunning,
    Expired,
}

/// Evaluates the gates in their normative order.
///
/// `now` is passed in rather than read so the behaviour is testable and so a whole
/// tick is evaluated against one clock reading.
pub fn evaluate(input: &LaneGateInput, now: DateTime<Utc>) -> Decision {
    // 1. The lane itself must be runnable. A paused or cancelled lane is not
    //    serviced at all — this is what makes pause take effect immediately rather
    //    than after the current interval.
    if input.lane_status != "RUNNING" {
        return Decision::Dormant {
            reason: DormantReason::LaneNotRunning,
        };
    }

    // 2. The run must be running. Checking the run as well as the lane is not
    //    redundant: a cancel updates both, but a crash between the two writes must
    //    not let a cancelled campaign keep sending.
    if input.run_status != "RUNNING" {
        return Decision::Dormant {
            reason: DormantReason::RunNotRunning,
        };
    }

    // 3. Expiry. An expired campaign stops where it is; the remaining recipients
    //    stay QUEUED and are visible as such rather than quietly cancelled.
    if let Some(expires_at) = input.expires_at {
        if expires_at <= now {
            return Decision::Dormant {
                reason: DormantReason::Expired,
            };
        }
    }

    // 4. The device must be connected. A disconnected device is a transient,
    //    recoverable hold: the lane keeps its place, and resumes at
    //    max(next_eligible_at, now) when the phone comes back.
    if input.device_status != "CONNECTED" {
        return Decision::Hold {
            until: now,
            reason: HoldReason::DeviceDisconnected,
        };
    }

    // 5. Daily quota, per device-local calendar day.
    //
    //    The stored counter only binds if it belongs to the current local day. A
    //    counter from yesterday is not a quota that has been spent; it is a number
    //    that has expired, and the first send of the new day resets it.
    let today = delay::quota_day(now, &input.timezone);

    let spent_today = match input.quota_day {
        Some(day) if day == today => input.attempts_today,
        _ => 0,
    };

    if spent_today >= input.daily_quota {
        let tomorrow = delay::quota_day(now, &input.timezone)
            .succ_opt()
            .and_then(|day| day.and_hms_opt(0, 0, 0));

        let until = match tomorrow {
            Some(local) => {
                // Midnight in the device's zone, converted back to UTC. Falling
                // back to `now + 1h` on a conversion failure is deliberate: a hold
                // that is too short is recovered on the next tick, whereas a hold
                // that is too long silences the lane.
                use chrono::TimeZone;
                match input.timezone.parse::<chrono_tz::Tz>() {
                    Ok(tz) => tz
                        .from_local_datetime(&local)
                        .earliest()
                        .map(|dt| dt.with_timezone(&Utc))
                        .unwrap_or_else(|| now + chrono::Duration::hours(1)),
                    Err(_) => now + chrono::Duration::hours(1),
                }
            }
            None => now + chrono::Duration::hours(1),
        };

        return Decision::Hold {
            until,
            reason: HoldReason::DailyQuotaReached,
        };
    }

    // 6. Quiet hours, evaluated in the device's own zone.
    if let Some(release) = input.quiet_hours.release_at(now) {
        return Decision::Hold {
            until: release,
            reason: HoldReason::QuietHours,
        };
    }

    Decision::DispatchNow
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::delay::QuietWindow;
    use chrono::TimeZone;

    fn utc(y: i32, mo: u32, d: u32, h: u32, mi: u32) -> DateTime<Utc> {
        Utc.with_ymd_and_hms(y, mo, d, h, mi, 0).unwrap()
    }

    fn input() -> LaneGateInput {
        LaneGateInput {
            device_status: "CONNECTED".to_string(),
            run_status: "RUNNING".to_string(),
            lane_status: "RUNNING".to_string(),
            daily_quota: 100,
            attempts_today: 0,
            quota_day: None,
            expires_at: None,
            quiet_hours: QuietHours::default(),
            timezone: "UTC".to_string(),
        }
    }

    #[test]
    fn a_healthy_lane_dispatches() {
        assert_eq!(evaluate(&input(), utc(2026, 12, 5, 12, 0)), Decision::DispatchNow);
    }

    #[test]
    fn a_paused_lane_is_dormant_not_held() {
        let mut lane = input();
        lane.lane_status = "PAUSED".to_string();

        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 12, 0)),
            Decision::Dormant {
                reason: DormantReason::LaneNotRunning
            }
        );
    }

    #[test]
    fn lane_status_is_checked_before_run_status() {
        // Both wrong: the lane is the closer answer to "can anything happen here".
        let mut lane = input();
        lane.lane_status = "CANCELLED".to_string();
        lane.run_status = "CANCELLED".to_string();

        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 12, 0)),
            Decision::Dormant {
                reason: DormantReason::LaneNotRunning
            }
        );
    }

    #[test]
    fn a_disconnected_device_holds_without_consuming_a_recipient() {
        let mut lane = input();
        lane.device_status = "DISCONNECTED".to_string();

        let now = utc(2026, 12, 5, 12, 0);

        assert_eq!(
            evaluate(&lane, now),
            Decision::Hold {
                until: now,
                reason: HoldReason::DeviceDisconnected
            }
        );
    }

    #[test]
    fn an_expired_campaign_is_dormant() {
        let mut lane = input();
        lane.expires_at = Some(utc(2026, 12, 5, 11, 0));

        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 12, 0)),
            Decision::Dormant {
                reason: DormantReason::Expired
            }
        );
    }

    #[test]
    fn expiry_is_checked_before_the_device_gate() {
        // An expired campaign on a disconnected device is finished, not waiting.
        let mut lane = input();
        lane.expires_at = Some(utc(2026, 12, 5, 11, 0));
        lane.device_status = "DISCONNECTED".to_string();

        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 12, 0)),
            Decision::Dormant {
                reason: DormantReason::Expired
            }
        );
    }

    #[test]
    fn a_full_quota_holds_until_local_midnight() {
        let mut lane = input();
        lane.daily_quota = 100;
        lane.attempts_today = 100;
        lane.quota_day = chrono::NaiveDate::from_ymd_opt(2026, 12, 5);

        // 2026-12-05 23:30 UTC in UTC: resets at 00:00 on the 6th.
        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 23, 30)),
            Decision::Hold {
                until: utc(2026, 12, 6, 0, 0),
                reason: HoldReason::DailyQuotaReached
            }
        );
    }

    #[test]
    fn a_stale_counter_does_not_hold_the_lane() {
        // The counter says 100, but it refers to yesterday. The budget is full,
        // not spent — a lane must not be silenced because it was busy last week.
        let mut lane = input();
        lane.daily_quota = 100;
        lane.attempts_today = 100;
        lane.quota_day = chrono::NaiveDate::from_ymd_opt(2026, 12, 4);

        assert_eq!(evaluate(&lane, utc(2026, 12, 5, 12, 0)), Decision::DispatchNow);
    }

    #[test]
    fn a_counter_with_no_day_does_not_hold_the_lane() {
        // Legacy or freshly created rows have no day recorded. The safe reading is
        // "this counter does not apply yet", which the first dispatch fixes by
        // stamping the day.
        let mut lane = input();
        lane.daily_quota = 100;
        lane.attempts_today = 100;
        lane.quota_day = None;

        assert_eq!(evaluate(&lane, utc(2026, 12, 5, 12, 0)), Decision::DispatchNow);
    }

    #[test]
    fn quota_resets_at_device_local_midnight_not_utc() {
        let mut lane = input();
        lane.daily_quota = 100;
        lane.attempts_today = 100;
        lane.quota_day = chrono::NaiveDate::from_ymd_opt(2026, 12, 5);
        lane.timezone = "Asia/Jakarta".to_string();

        // 2026-12-05 18:00 UTC is 01:00 on the 6th in Jakarta, so the quota day has
        // already rolled and the lane is not held.
        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 18, 0)),
            Decision::DispatchNow
        );

        // 2026-12-05 16:00 UTC is 23:00 on the 5th in Jakarta: still the same day,
        // and midnight is one hour later (17:00 UTC).
        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 16, 0)),
            Decision::Hold {
                until: utc(2026, 12, 5, 17, 0),
                reason: HoldReason::DailyQuotaReached
            }
        );
    }

    #[test]
    fn quota_is_checked_before_quiet_hours() {
        // A lane both out of quota and inside quiet hours reports the quota, whose
        // release is sooner. The next tick then reports quiet hours, which is the
        // correct and later answer — so no time is lost and no send is made early.
        let mut lane = input();
        lane.daily_quota = 10;
        lane.attempts_today = 10;
        lane.quota_day = chrono::NaiveDate::from_ymd_opt(2026, 12, 5);
        lane.quiet_hours = QuietHours {
            windows: vec![QuietWindow {
                days: vec![1, 2, 3, 4, 5, 6, 7],
                from: "21:00".to_string(),
                to: "08:00".to_string(),
                tz: "UTC".to_string(),
            }],
        };

        // 23:30 UTC: quota releases at 00:00, quiet hours at 08:00.
        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 23, 30)),
            Decision::Hold {
                until: utc(2026, 12, 6, 0, 0),
                reason: HoldReason::DailyQuotaReached
            }
        );
        // The next tick, at 00:01, then reports quiet hours until 08:00.
        assert_eq!(
            evaluate(&lane, utc(2026, 12, 6, 0, 1)),
            Decision::Hold {
                until: utc(2026, 12, 6, 8, 0),
                reason: HoldReason::QuietHours
            }
        );
    }

    #[test]
    fn quiet_hours_hold_names_the_release_instant() {
        let mut lane = input();
        lane.quiet_hours = QuietHours {
            windows: vec![QuietWindow {
                days: vec![6],
                from: "22:00".to_string(),
                to: "06:00".to_string(),
                tz: "UTC".to_string(),
            }],
        };

        // 2026-12-05 is a Saturday.
        assert_eq!(
            evaluate(&lane, utc(2026, 12, 5, 23, 0)),
            Decision::Hold {
                until: utc(2026, 12, 6, 6, 0),
                reason: HoldReason::QuietHours
            }
        );
    }

    #[test]
    fn a_device_below_quota_is_not_held() {
        let mut lane = input();
        lane.daily_quota = 100;
        lane.attempts_today = 99;

        assert_eq!(evaluate(&lane, utc(2026, 12, 5, 12, 0)), Decision::DispatchNow);
    }
}
