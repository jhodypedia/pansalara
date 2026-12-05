# ARCHITECTURE.md

**Project:** Elena — Enterprise WhatsApp API & Automation Platform
**Status:** Design baseline (pre-implementation)
**Related:** `DEVELOPMENT_PLAN.md`, `DATABASE.md`, `docs/BAILEYS_API_REFERENCE.md`, `docs/BAILEYS_LIMITATIONS.md`

---

## 1. Scope and Design Principles

Elena is a multi-tenant SaaS control plane for WhatsApp messaging built on four runtimes:
Laravel (business control plane), Rust (scheduling/dispatch/webhooks), Node.js/TypeScript
(WhatsApp engine), Next.js (two dashboards).

Non-negotiable principles that shape every decision below:

1. **One owner per concern.** Laravel owns business truth (tenancy, RBAC, billing, quotas,
   campaign definition). Rust owns *time and movement* (scheduling, dispatch ordering,
   delivery, retries, webhooks). Node owns *the socket* (WhatsApp connections and nothing
   else). No business rule is duplicated across runtimes.
2. **Persisted scheduling truth.** No in-memory timer is ever the source of truth for when a
   message is allowed to be sent. Every scheduling decision is a function of persisted UTC
   timestamps + an atomic claim.
3. **At-most-once dispatch, at-least-once eventing.** Duplicate *sends* are a hard failure;
   duplicate *events* are expected and must be idempotent.
4. **Ambiguity is a state, not an error.** If a transmission outcome is unknown, the system
   records `UNKNOWN` and reconciles. It never auto-retries an ambiguous send.
5. **Documentation-only WhatsApp integration.** Only documented `@rexxhayanasi/elaina-baileys`
   surface is used, and only inside one adapter file. Everything unproven is marked
   `UNVERIFIED` and fails closed with an explicit capability error.
6. **Tenant isolation is enforced at three layers** (route/middleware, query scope, database
   constraint) — never by a client-supplied tenant id.

---

## 2. Service Topology

```
                          ┌──────────────────────────────┐
   Browser ──HTTPS──►     │  Nginx (TLS termination)     │
                          └───────┬───────────────┬──────┘
                                  │               │
                    ┌─────────────▼────┐   ┌──────▼─────────────┐
                    │ apps/dashboard   │   │ apps/admin         │
                    │ (Next.js, tenant)│   │ (Next.js, platform)│
                    └──┬────────────┬──┘   └───────┬────────────┘
                       │ REST       │ WS            │ REST
                       ▼            ▼               ▼
              ┌────────────────┐  ┌─────────────────────────┐
              │ laravel-core   │  │ realtime gateway        │
              │ (control plane)│  │ (Laravel Reverb)        │
              └───┬────────┬───┘  └───────────▲─────────────┘
                  │        │                  │ Redis pub/sub
                  │        │ job intents      │
                  │        ▼                  │
                  │  ┌───────────────────────────────────────┐
                  │  │ rust-gateway (Axum, HTTP+gRPC-ish)    │
                  │  │  - messaging gateway                 │
                  │  │  - campaign scheduler                │
                  │  │  - per-device queue engines          │
                  │  │  - event processor                   │
                  │  │  - webhook workers                   │
                  │  └───────┬───────────────────▲──────────┘
                  │          │ HTTP (internal)   │ events
                  │          ▼                   │
                  │  ┌────────────────────────────┴──────────┐
                  │  │ whatsapp-engine (Node 20+, TS, ESM)  │
                  │  │  adapters/elaina-baileys.adapter.ts   │
                  │  │  (ONLY file importing the package)   │
                  │  └───────┬──────────────────────────────┘
                  │          │ WA multi-device protocol
                  │          ▼
                  │      WhatsApp
                  │
        ┌─────────▼──────────┐   ┌──────────────┐   ┌──────────────────┐
        │ PostgreSQL 16      │   │ Redis 7      │   │ S3-compatible    │
        │ (system of record) │   │ (queues,     │   │ object storage   │
        │                    │   │  locks,     │   │ (media, exports) │
        └────────────────────┘   │  pub/sub)   │   └──────────────────┘
                                 └──────────────┘
```

### 2.1 Service responsibilities (explicit boundaries)

| Service | Owns | Explicitly does NOT |
|---|---|---|
| `apps/dashboard` (Next.js) | Tenant UI, forms, tables, charts, realtime client, permission-aware nav | Business rules; direct DB access; WhatsApp calls |
| `apps/admin` (Next.js) | Platform admin UI, tenant/plan/monitoring screens | Tenant data reads without audit trail |
| `laravel-core` | Auth, tenancy, RBAC, billing, quotas, contacts, templates, campaign **definition**, API surface, audit log | Per-message timing; socket handling; retry scheduling |
| `rust-gateway` | Campaign scheduling, per-device queues, dispatch ordering, delays, rate limiting, retries, DLQ, event routing, webhook delivery | Tenant auth decisions; billing; message authoring |
| `whatsapp-engine` (Node) | Socket lifecycle, QR/pairing, session persistence, send execution, event emission | Business rules; retries; queueing policy; DB writes to domain tables |
| `realtime gateway` (Reverb) | Private channel fan-out, sequence numbers | Authority — clients re-sync from REST on reconnect |
| PostgreSQL | System of record for all domain state | Media blobs (object storage only) |
| Redis | Ephemeral coordination: queues, locks, leases, rate-limit counters, pub/sub | Durable scheduling state (Postgres owns that) |

**Why Rust owns scheduling and not Laravel:** the delay semantics in §6 require a
sub-100ms-resolution, per-device, persisted loop with atomic claims and monotonic timing. PHP
worker loops are the wrong shape for that; Laravel `schedule:work`/queue workers are a poor
fit for "next allowed dispatch at T+14.998s for device 7". Laravel therefore only *creates*
campaign intent and *reads* progress; it never computes dispatch times.

---

## 3. Monorepo Layout

```
elena/
├── apps/
│   ├── dashboard/                 # Next.js — tenant SaaS UI
│   └── admin/                     # Next.js — platform admin UI
├── services/
│   ├── laravel-core/              # Laravel 11+, PHP 8.3+
│   ├── rust-gateway/              # Cargo workspace member: gateway + scheduler + workers
│   │   └── crates/
│   │       ├── gateway/           # Axum HTTP surface (internal)
│   │       ├── scheduler/         # campaign scheduler + per-device queue engine
│   │       ├── events/            # event processor
│   │       ├── webhooks/          # webhook delivery workers
│   │       └── shared/            # config, telemetry, auth middleware, types
│   └── whatsapp-engine/           # Node 20+, TS, ESM
│       └── src/
│           ├── adapters/elaina-baileys.adapter.ts   # ONLY package importer
│           ├── services/          # device registry, connection manager
│           ├── events/            # normalizers → internal event bus
│           ├── sessions/          # auth-state provider, encrypted at rest
│           ├── controllers/       # internal HTTP API (engine-facing)
│           └── types/             # internal contracts
├── packages/
│   ├── api-contracts/             # OpenAPI 3.1 + generated clients
│   ├── shared-types/              # TS types + JSON Schema for events
│   └── sdk/                       # js/ts, php, python SDKs
├── infrastructure/
│   ├── docker/                    # Dockerfiles per service
│   ├── nginx/                     # vhosts, TLS
│   ├── scripts/                   # backup, restore, migrate, deploy
│   └── monitoring/                # Prometheus/Grafana/Loki config
├── docs/
├── tests/                         # cross-service e2e + contract tests
├── docker-compose.yml
├── docker-compose.dev.yml
└── .env.example
```

Adjustments vs. the prompt's suggested tree, and why:

- `rust-gateway/crates/*` — a Cargo workspace instead of four separate service directories.
  Same deployable count (one binary per crate), far less duplication of config/telemetry/auth.
- `apps/admin` separate from `apps/dashboard` — separate deployables, separate auth audience
  (platform staff vs tenant users). Sharing one Next app would leak the admin bundle to tenants.
- `packages/shared-types` carries the canonical event envelope consumed by Rust, Node, and TS.

---

## 4. Trust Boundaries and Internal Authentication

| Boundary | Mechanism |
|---|---|
| Browser → Laravel | Sanctum SPA cookie session (tenant) / separate admin guard (platform) |
| Browser → Reverb | Sanctum-authenticated private channels, channel name embeds tenant id, authorizer checks membership |
| Laravel → rust-gateway | HMAC-SHA256 signed request (`X-Internal-Key-Id`, `X-Internal-Timestamp`, `X-Internal-Signature`) + mTLS on the internal network |
| rust-gateway → whatsapp-engine | Same HMAC scheme, separate key pair, per-device scoping |
| whatsapp-engine → rust-gateway (events) | Same HMAC scheme, monotonic `event_seq` per device |
| Customer → public API | Bearer API key (hashed at rest) or Sanctum token; rate limited per key + per tenant |
| Webhook out → customer | HMAC-SHA256 signature over `timestamp.body` with per-endpoint secret |

Rules:

- Internal services bind only to the Docker network; **no port for Postgres, Redis, Rust, or
  Node is published to the host.** Only Nginx publishes 80/443.
- Every internal request carries `X-Request-Id` (client-generated) and `X-Correlation-Id`
  (propagated from the originating user request / campaign run). Both are persisted on
  message and campaign-event rows and included in structured logs.
- Internal auth uses **key ids + rotation**, not a single shared secret: `INTERNAL_KEY_ID` +
  `INTERNAL_KEY_SECRET`, with the verifier accepting the previous key for a grace window.
- Tenant context is *never* accepted from the caller on the public API. `tenant_id` is derived
  from the authenticated principal (user membership or API key owner) and injected server-side.

---

## 5. Communication Contracts (internal)

All internal endpoints are versioned (`/internal/v1/...`) and typed in
`packages/shared-types`. Only the minimum needed surface exists.

### 5.1 Laravel → Rust (message intents)

`POST /internal/v1/messages` — a single queued message intent.
`POST /internal/v1/campaigns/{id}/enqueue` — materialized recipient set for a campaign run.
`POST /internal/v1/campaigns/{id}/{pause|resume|cancel|retry-failed}`.
`POST /internal/v1/devices/{id}/{connect|disconnect|reconnect|reset-session}`.

Idempotency: every intent carries `Idempotency-Key` (a ULID generated by Laravel and stored in
`idempotency_records`). Rust stores the key with the resulting resource id and returns the
same response on replay. This is what makes "Laravel retried the HTTP call after a timeout"
safe.

### 5.2 Rust → Node (dispatch commands)

`POST /engine/v1/devices/{deviceId}/send` with a `SendCommand`:

```json
{
  "command_id": "01J...",          // ULID; engine is idempotent on this
  "device_id": "01J...",
  "tenant_id": "01J...",
  "campaign_id": "01J...|null",
  "recipient_id": "01J...|null",
  "attempt": 1,
  "to": "6281234567890",
  "payload": { "type": "text", "text": "…" },
  "media_ref": { "bucket": "…", "key": "…", "mime": "image/jpeg", "sha256": "…" },
  "request_id": "req_…",
  "correlation_id": "cor_…",
  "deadline_ms": 45000
}
```

Response is **not** the delivery result. It is one of:

- `202 { command_id, engine_message_id, accepted: true }` — engine took ownership of the
  transmission attempt and will emit the outcome as an event.
- `409 { reason: "duplicate_command" }` — already processed (safe replay).
- `422 { reason: "unsupported_capability", capability: "send_media_sticker" }` — documented
  limitation; Rust classifies as `SKIPPED_UNSUPPORTED`, never retries.
- `503 { reason: "device_not_connected" }` — Rust applies the disconnect policy (§6.9).

The critical property: `accepted: true` means *the engine has durably recorded the attempt
before touching the socket*. The engine writes its attempt record, then sends. If the process
dies between accept and send, the attempt is `UNKNOWN` on restart — reconciled, not retried.

### 5.3 Node → Rust (events)

`POST /internal/v1/engine/events` with a batch:

```json
{
  "device_id": "01J...",
  "event_seq": 18422,
  "events": [
    { "event_id": "01J...", "type": "message.status", "command_id": "01J...",
      "engine_message_id": "3EB0…", "status": "DELIVERED", "at": "2026-12-04T10:00:03Z",
      "raw_ref": "s3://…" }
  ]
}
```

`event_seq` is a per-device monotonic counter persisted by the engine. Rust rejects a batch
whose `event_seq` is lower than the last applied value for that device (replay protection)
but still records the batch in the raw event log for audit.

### 5.4 Rust → Laravel (state changes)

Rust does not write Laravel's domain tables. It writes to **Rust-owned operational tables**
(`dispatch_attempts`, `device_queue_state`, `webhook_deliveries`) in the same PostgreSQL, and
emits `POST /internal/v1/events` to Laravel for anything the control plane must reflect
(message status transitions, campaign counters, device state). Laravel applies those
transitions idempotently, keyed by `event_id`.

Rationale: two writers to `messages.status` would be a race. Rust is authoritative for
*transmission facts*; Laravel is authoritative for the *message row's current status*, derived
only from Rust-confirmed facts. One writer per column.

---

## 6. Campaign Scheduling Architecture (core of this document)

This section is normative. Every scheduler test in `DEVELOPMENT_PLAN.md` derives from it.

### 6.1 Terminology

- **Campaign run** — one execution of a campaign. A campaign may be resumed/re-run, producing
  multiple runs (`campaign_runs`). All scheduling state is per run.
- **Device lane** — the unit of independent scheduling. Exactly one lane per
  `(campaign_run_id, device_id)`. A lane is a sequential queue with its own delay, own cursor,
  own lease, own counters.
- **Recipient unit** — a `campaign_recipient` assigned to exactly one device (and therefore
  exactly one lane).
- **Dispatch attempt** — one concrete try to transmit one recipient unit through one device.
  Rows in `dispatch_attempts`.
- **Slot** — the right to perform one dispatch on a lane. Acquired atomically; holds a lease.

### 6.2 The delay semantics (normative)

The configured interval is a **gap between consecutive dispatch attempts on the same lane**,
measured from *completion of the previous attempt*, not from campaign start.

```
t0 = lane becomes READY (device connected, campaign RUNNING, no quiet-hours block)

attempt #1  : dispatch at t0                      (immediately — no pre-delay)
              completes at t0 + d1 (transmission attempt finished: success or failure)
attempt #2  : earliest = (t0 + d1) + interval
              actual    = max(earliest, now) when the lane is next serviced
attempt #3  : earliest = (attempt2_complete) + interval
...
```

Formally, for lane `L` with interval `I` (sampled per §6.4):

```
next_eligible_at(n+1) = completed_at(n) + I(n+1)
dispatch_at(n+1)      = max(next_eligible_at(n+1), lane_ready_at, quiet_hours_open_at,
                            daily_quota_reset_at, now)
```

and `dispatch_at(1) = max(lane_ready_at, quiet_hours_open_at, now)` — **no interval before the
first recipient**.

Three properties this buys, each explicitly tested:

1. A 15s interval on 1,000 recipients does **not** delay the campaign by 15s before the first
   send. First send is immediate.
2. The interval is measured from *attempt completion*, so slow transmissions push the schedule
   out (no overlapping sends, no burst catch-up). "Catch-up" is explicitly forbidden: if the
   worker was down for 10 minutes, the lane does **not** fire 40 queued sends in a burst. It
   resumes at `max(completed_at(n) + I, now)` — one send, then continue at the normal cadence.
3. Failure does not skip the delay. A failed attempt is still an attempt: its completion time
   anchors the next eligible time. Retries re-enter the same lane and consume their own slot
   (unless the retry policy explicitly classifies the failure as *pre-transmission*, see §6.8).

### 6.3 Delay configuration model

Per `(campaign, device)` configuration, stored in `campaign_devices`:

| Field | Type | Meaning |
|---|---|---|
| `delay_mode` | enum | `FIXED` \| `RANGE` |
| `delay_min_ms` | int | lower bound |
| `delay_max_ms` | int | upper bound (== min for FIXED) |
| `delay_default_ms` | int | used when mode is RANGE and no sample can be drawn |
| `delay_unit` | enum | `MS` \| `S` \| `MIN` — UI-only; stored normalized to ms |
| `concurrency` | int | 1 by default. >1 requires explicit opt-in and per-device support |
| `daily_quota` | int | max attempts per calendar day per lane |
| `quiet_hours` | jsonb | `[{days:[1..7], from:"21:00", to:"08:00", tz:"Asia/Jakarta"}]` |

Storage is always milliseconds (integers). The UI unit is presentation only — this prevents
float drift and unit-mix bugs.

For `RANGE`, the delay for attempt *n* is drawn as
`uniform_int(delay_min_ms, delay_max_ms)` using a deterministic PRNG seeded by
`(campaign_run_id, lane_id, n)` so that **recovery replays the same delay**. This is
important: after a restart, recomputing `next_eligible_at` must yield the same value, not a
new random one. The drawn value is persisted on the attempt row anyway
(`interval_applied_ms`), and the persisted value wins on recovery — the PRNG is a
belt-and-braces guarantee for rows that were never written.

### 6.4 Per-device independence (normative)

Every lane is fully isolated:

| Isolated per lane | Stored in |
|---|---|
| Delay configuration | `campaign_devices` |
| Cursor (next recipient to claim) | `device_queue_state.cursor_recipient_id` |
| Last completed attempt time | `device_queue_state.last_completed_at` |
| Next eligible dispatch time | `device_queue_state.next_eligible_at` |
| Concurrency limit | `campaign_devices.concurrency` |
| In-flight slot count | Redis `lane:inflight:{run}:{device}` + `dispatch_attempts` |
| Daily usage counter | `device_queue_state.attempts_today`, reset on device-local day boundary |
| Connection state gate | `whatsapp_devices.status` |
| Lease owner | `device_queue_state.lease_owner`, `lease_expires_at` |
| Retry queue | separate priority band within the lane (see §6.6) |

Hard rules:

- A lane's delay is **never** read from the campaign, the tenant, another device, or a global
  default at dispatch time. It is read from that lane's own row.
- Lane A's slowness cannot stall lane B: lanes are independent rows, independently leased,
  independently claimed. There is no global "campaign tick".
- Two campaigns on the same device **do not** run in parallel lanes. A device has at most one
  active lane at a time across all campaigns; additional campaigns queue behind it
  (`device_queue_state.active_campaign_run_id`). This is the only cross-campaign coupling, and
  it is deliberate: one device has one socket and one human-visible sending cadence.

Lane multiplexing across a campaign's devices:

```
Campaign "March Promo" (run R)
  ├── lane(R, DeviceA) interval 10s  cursor → recipients 1..500
  ├── lane(R, DeviceB) interval 20s  cursor → recipients 501..800
  └── lane(R, DeviceC) interval 30s  cursor → recipients 801..1000
```

Recipient-to-device assignment is **explicit and stable**, decided once at campaign
materialization (`campaign_recipients.device_id`), so that:
- each recipient appears in exactly one lane (no double-send across devices),
- the duration estimate is computable per lane and summed,
- resuming after a restart re-derives the same assignment.

Automatic distribution (round-robin/least-loaded) is an **opt-in** feature that the user must
enable and configure; when enabled it still writes a concrete `device_id` per recipient at
materialization. It never happens at dispatch time.

### 6.5 Scheduler process model

Two loops per Rust scheduler instance, both stateless across restarts:

**Loop A — lane supervisor (1 tick / 250ms, sharded by `hash(device_id) % shards`).**

1. Select candidate lanes: `status='RUNNING'` AND `next_eligible_at <= now()` AND
   (`lease_expires_at IS NULL` OR `lease_expires_at < now()`), ordered by
   `next_eligible_at`, `LIMIT n`.
2. For each candidate, attempt lease acquisition (§6.7). Skip on failure (another worker won).
3. Validate gates in order (fail fast, cheapest first):
   `device.status == CONNECTED` → `campaign_run.status == RUNNING` →
   `attempts_today < daily_quota` → `within quiet hours == false` →
   `campaign.expires_at > now()`.
   On gate failure: set `next_eligible_at` to the gate's re-open time (or clear the lease and
   sleep, for transient gates) and release. No attempt row is created.
4. Claim the next recipient unit atomically (§6.7).
5. Insert `dispatch_attempts` row with `status='DISPATCHING'` and the sampled
   `interval_applied_ms`, **committing before** any network call.
6. Call the engine. Await the acceptance response (not the outcome).
7. On accept: mark attempt `DISPATCHED`, set `completed_at = now_monotonic_epoch`, compute
   `next_eligible_at = completed_at + next_interval`, advance cursor, release lease.
8. On reject/error: classify (§6.8) and apply the corresponding transition.

**Loop B — reconciler (1 tick / 5s).**

- Finds `dispatch_attempts` in `DISPATCHING` older than `accept_deadline` → mark `UNKNOWN`,
  open a reconciliation record. Never auto-retry.
- Finds lanes whose `lease_expires_at` passed → return to the pool (worker died mid-slot).
- Finds attempts in `DISPATCHED` past `outcome_deadline` (default 120s) with no status event →
  `UNKNOWN`, reconciliation required.
- Recomputes `campaign_statistics` from `campaign_recipients` (derived, never incremented
  blindly).

Loop A is an **optimizer**; Loop B is the **correctness guarantee**. If Loop A never ran, the
system would be slow but never wrong.

### 6.6 Queue structure inside a lane

A lane is not one FIFO. It has priority bands, evaluated in order:

1. **Retry band** — recipients eligible for retry (`attempts < max_attempts`, failure class
   retryable, backoff elapsed). Ordered by `retry_ready_at`.
2. **Main band** — untouched recipients, ordered by `campaign_recipients.position` (the
   deterministic order fixed at materialization; gives users a stable "who's next").
3. **Tail band** — reserved for future use (e.g. operator-triggered single resend).

Retries consuming a slot in the same lane is intentional: it preserves the device's cadence
and prevents retries from becoming an unbounded parallel flood. A retry is subject to the same
interval as a fresh send.

Why a Redis list *and* Postgres: Postgres holds the durable ordered state
(`campaign_recipients.status`, `position`, `retry_ready_at`). Redis holds only a
**materialized cursor window** (the next ~200 recipient ids per lane) to keep claim latency
low. Redis is rebuildable from Postgres at any time; losing it costs one rebuild, never
correctness. This satisfies "no fragile in-memory scheduling truth" while keeping the hot path
fast.

### 6.7 Atomic claiming and locking

Two-level, both in Postgres, both `FOR UPDATE SKIP LOCKED`:

**Lane lease** (prevents two scheduler workers on the same lane):

```sql
UPDATE device_queue_state
   SET lease_owner = $worker, lease_expires_at = now() + interval '30 seconds'
 WHERE id = $lane
   AND status = 'RUNNING'
   AND next_eligible_at <= now()
   AND (lease_expires_at IS NULL OR lease_expires_at < now())
RETURNING *;
```

Zero rows ⇒ another worker owns it, or it isn't eligible. Both are fine; move on.

**Recipient claim** (prevents double-dispatch of one recipient):

```sql
WITH candidate AS (
  SELECT id FROM campaign_recipients
   WHERE campaign_run_id = $run
     AND device_id = $device
     AND status IN ('QUEUED','RETRY_READY')
     AND (retry_ready_at IS NULL OR retry_ready_at <= now())
   ORDER BY (status = 'RETRY_READY') DESC, position
   LIMIT 1
   FOR UPDATE SKIP LOCKED
)
UPDATE campaign_recipients c
   SET status = 'PROCESSING', claimed_at = now(), claim_token = $token
  FROM candidate WHERE c.id = candidate.id
RETURNING c.*;
```

`claim_token` is carried on the attempt row. If the worker dies, the reconciler finds
`PROCESSING` rows whose claim token has no corresponding non-terminal attempt and returns them
to `QUEUED` (or `UNKNOWN` if an attempt exists).

The combination `lease (coarse, per lane) + claim (fine, per recipient) + unique index on
(campaign_recipient_id, attempt_number)` makes duplicate dispatch structurally impossible
rather than merely unlikely.

### 6.8 Failure classification and retry

| Class | Examples | Retry? | Delay effect |
|---|---|---|---|
| `PRE_TRANSMISSION` | device not connected, quota gate, validation rejected locally, unsupported capability | Yes if capability-transient; `SKIPPED_UNSUPPORTED` if not | Attempt row still created; anchors interval |
| `TRANSMISSION_REJECTED` | engine returned an explicit error before the socket accepted the message | Yes, per backoff | Anchors interval |
| `TRANSMISSION_FAILED` | socket-level error with a definitive failure | Yes, per backoff, up to `max_attempts` | Anchors interval |
| `AMBIGUOUS` | accepted by engine, no outcome within deadline; worker died mid-call; connection dropped after write | **No automatic retry** | Anchors interval; requires reconciliation |
| `PERMANENT` | invalid number, blocked by recipient, logged out session | No | Anchors interval |

Backoff for retryable classes: `backoff(n) = min(base * 2^(n-1), cap)` with jitter, all
persisted as `retry_ready_at`. Retries are capped by `campaign.max_attempts` (default 3) and
by `campaign_recipients.attempt_count`.

**Ambiguous handling (normative):**

1. Mark `campaign_recipients.status = 'UNKNOWN'`, `dispatch_attempts.status = 'UNKNOWN'`.
2. Create a `reconciliation_tasks` row with the engine message id (if known) and the recipient.
3. The reconciler asks the engine `GET /engine/v1/devices/{id}/messages/{engineMessageId}` —
   which, per `docs/BAILEYS_LIMITATIONS.md`, may answer `NOT_VERIFIABLE`.
4. Resolution options: `CONFIRMED_SENT` (advance to SENT, do not resend), `CONFIRMED_NOT_SENT`
   (return to `RETRY_READY`), `NOT_VERIFIABLE` (leave `UNKNOWN`, surface in UI as
   "needs operator decision", offer explicit "resend anyway" which records an
   `operator_override` audit entry).
5. Never: silently retry an ambiguous send.

### 6.9 Device disconnect, pause, cancel, restart semantics

| Event | Effect on lane |
|---|---|
| Device disconnects | Lane `status='PAUSED_DEVICE'`, lease released, `next_eligible_at` untouched. In-flight attempt (if any) → reconciled. On reconnect: lane returns to `RUNNING`, and `next_eligible_at = max(persisted_next_eligible_at, now)`. **Progress is not reset; the cursor is not rewound.** |
| Campaign pause | All lanes for the run → `PAUSED`. No new claims. In-flight attempt is allowed to complete and is recorded. |
| Campaign resume | Lanes → `RUNNING`, `next_eligible_at = max(persisted_next_eligible_at, now)`. The persisted value is preserved so a pause does not silently reset the cadence; but if the pause was long, `max(...)` prevents burst catch-up. |
| Campaign cancel | Lanes → `CANCELLED`. Remaining recipients → `CANCELLED`. In-flight attempt completes and is recorded (it is not aborted mid-flight; aborting produces ambiguity). |
| Quiet hours begin | Lanes hold; `next_eligible_at = quiet_hours_end`. No attempt rows created during hold. |
| Scheduler process restart | All state re-read from Postgres. Loop B reconciles `DISPATCHING`/`DISPATCHED` orphans. Cursor, counters, and `next_eligible_at` are exactly what they were. |
| Engine process restart | Engine reloads its own attempt journal, emits `UNKNOWN` for any attempt it recorded but never resolved, and reconnects devices. |
| Dashboard refresh | No effect on any scheduling state. Progress is read-only derived data. |

### 6.10 Scheduling preview / duration estimate

Computed at campaign preview time and re-computed on start, entirely from persisted config:

```
for each lane L:
    n_L       = eligible recipients assigned to L
    I_L       = mean interval for L (FIXED: min==max; RANGE: (min+max)/2)
    A_L       = observed mean attempt completion latency for L (device EMA, default 1.2s)
    span_L    = (n_L - 1) * (I_L + A_L)          // first send at t=0, then gaps
    span_L   += daily_quota_windows(L, n_L)       // + one day per quota rollover
    span_L   += quiet_hours_overlap(L, span_L)    // iterative expansion until stable

estimated_end = max(start_time, lane_ready_times) + max(span_L)
```

Presented as **approximate**, with the assumptions listed in the UI (per-device interval,
mean transmission latency, quiet hours, quotas, excluded contacts). Never presented as a
guaranteed completion time.

### 6.11 Concurrency policy

Default `concurrency = 1` per lane. This is what the prompt's semantics require ("never
dispatch two recipients simultaneously through a sequential device queue unless explicit
concurrency is configured"). If `concurrency > 1`:

- The lane may hold up to `concurrency` in-flight slots.
- `next_eligible_at` advances by `interval / concurrency` (so throughput scales, cadence per
  slot is preserved).
- Each slot is an independent `dispatch_attempts` row with its own claim token.
- The UI must display a warning; the API requires `concurrency_acknowledged: true`.

### 6.12 Backpressure

- Per-lane in-flight cap (`concurrency`), enforced by counting non-terminal attempts.
- Per-device Redis token bucket mirroring the lane cadence — a second, cheaper gate so the
  scheduler never even builds a command it will not be allowed to send.
- Per-tenant global cap (`tenant_rate_limits`) checked at intent creation (Laravel) and at
  dispatch (Rust, cheap Redis read).
- When the engine is unhealthy, Rust opens a circuit breaker per device: no new dispatches,
  lanes marked `PAUSED_ENGINE`, retried with backoff on the breaker.

### 6.13 Clock discipline

- **Persisted timestamps:** UTC, `timestamptz`, from Postgres `now()` or the Rust process clock,
  whichever is used consistently per column. `next_eligible_at` is written by Rust.
- **In-process durations:** `std::time::Instant` (monotonic) for measuring "how long did this
  attempt take". Never `SystemTime` deltas for durations.
- **Cross-process recovery:** persisted `timestamptz` only. A duration measured with `Instant`
  is converted to an absolute UTC instant before persistence.
- Clock skew between Rust workers is bounded by NTP; the lane lease (30s) tolerates skew up to
  its own margin, and `next_eligible_at` comparisons are always against the DB's `now()` when
  correctness matters (claim SQL), against process time when only latency matters.

---

## 7. Realtime Architecture

- Laravel broadcasts domain events to Reverb on private channels:
  `tenant.{tenantId}.campaigns`, `tenant.{tenantId}.devices`, `tenant.{tenantId}.messages`,
  `tenant.{tenantId}.api`, `tenant.{tenantId}.webhooks`, `platform.ops`.
- Channel authorization is a Laravel callback checking tenant membership (or platform role) —
  the channel name alone is never sufficient.
- Every event carries `{ event_id, event_type, event_version, tenant_id, seq, occurred_at, payload }`.
  `seq` is a per-channel monotonic counter from Redis `INCR`.
- Clients detect gaps (`seq` not contiguous) and **re-sync from REST**, then apply the
  authoritative snapshot. WebSocket events are notifications; REST is truth.
- Reconnect: client sends `last_seq`; server replays from a short Redis stream buffer if
  available, otherwise instructs a full re-sync.

---

## 8. Webhook Architecture

- Rust webhook workers consume `webhook_outbox` (transactional outbox written by the event
  processor, in the same transaction as the state change that produced the event).
- Delivery: signed with `X-Webhook-Signature: sha256=<hmac(secret, timestamp + "." + body)>`,
  plus `X-Webhook-ID`, `X-Webhook-Timestamp`. Replay window enforced by the receiver-side docs
  we publish (5 minutes).
- Retries: exponential backoff `1s, 5s, 30s, 5m, 30m, 2h, 6h` (configurable), then DLQ.
- SSRF: URL validated at creation **and** at each delivery — scheme allowlist (`https` only by
  default), DNS resolution pinned and re-checked, private/reserved/loopback/link-local/
  multicast ranges rejected, redirects followed only after re-validation (max 2), no
  `file://`, `gopher://`, `ftp://`. Egress proxy enforces the same at the network layer.
- Delivery records persisted with request/response metadata (headers redacted for
  `authorization`/`cookie`), latency, attempt count, next attempt time.

---

## 9. Observability

- Structured JSON logs everywhere; every line carries `service`, `env`, `request_id`,
  `correlation_id`, `tenant_id` (where applicable), `device_id` (where applicable).
- Prometheus metrics: `elena_dispatch_total{device,outcome}`, `elena_lane_next_eligible_seconds`,
  `elena_lane_inflight`, `elena_queue_depth{queue}`, `elena_attempt_latency_seconds` (histogram),
  `elena_webhook_delivery_total{status}`, `elena_engine_connected_devices`,
  `elena_reconcile_open_total`.
- `/healthz` (liveness), `/readyz` (readiness: DB + Redis reachable, migrations current),
  `/metrics` (internal only).
- Health surfaces in the admin dashboard read these endpoints server-side; tenant-facing health
  shows only their own devices/campaigns.

---

## 10. Explicit Non-Goals / Refusals

Documented here so they are not reintroduced later:

- No spam-evasion, detection bypass, artificial account rotation, or "warm-up" heuristics
  designed to evade WhatsApp enforcement. The platform surfaces the *documented* account-health
  signals (`fetchNewChatMessageCap`, `fetchAccountReachoutTimelock`) as **safety stops**, and
  the UI states plainly that unofficial mass messaging is outside WhatsApp's Terms of Service.
- No claiming DELIVERED from a SENT event, or READ from DELIVERED.
- No fabricated statistics, no seeded fake data in production paths.
- No capability exposed in the API or UI that the installed package does not document.
- No gradient in any interface (solid colors only, per design tokens).
