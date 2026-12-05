# DEVELOPMENT_PLAN.md

**Project:** Elena — Enterprise WhatsApp API & Automation Platform
**Status:** Phase 6 complete (campaign lifecycle, audience materialisation, per-device
scheduling, imports, progress feed; real-device dispatch blocked by environment). 466 automated
tests green. See §8 for the verified report; Phases 7–14 remain.
**Companions:** `ARCHITECTURE.md`, `DATABASE.md`, `docs/BAILEYS_API_REFERENCE.md`, `docs/BAILEYS_LIMITATIONS.md`

---

## 0. Repository state at planning time

Inspected before writing anything:

```
/home/boxd/laravel/
└── PROMPT.md          (53 KB, the master engineering prompt — read in full, 2 770 lines)
```

There is no existing application code, no `composer.json`, no `package.json`, no migrations,
no Docker configuration. **Greenfield.** Therefore Phase 1 starts from an empty monorepo, and
no existing work needs preserving or migrating.

No `node_modules` exists, so nothing in this plan is based on package internals. Every WhatsApp
capability claim traces to S1/S2/S3 (see `docs/BAILEYS_API_REFERENCE.md` §0).

---

## 1. Phase 0 deliverables (this pass)

| Deliverable | Status |
|---|---|
| Repository inspected | Done — greenfield, `PROMPT.md` only |
| Official Elaina Baileys documentation reviewed (S1, S2, S3) | Done |
| `ARCHITECTURE.md` — service boundaries, contracts, scheduling model | Done |
| `DATABASE.md` — full schema, indexes, RLS, retention, migration order | Done |
| `docs/BAILEYS_API_REFERENCE.md` — documented surface + verification status | Done |
| `docs/BAILEYS_LIMITATIONS.md` — gaps and safe alternatives | Done |
| `DEVELOPMENT_PLAN.md` — this file | Done |
| Campaign scheduling semantics defined | Done (`ARCHITECTURE.md` §6, normative) |
| Per-recipient delay defined | Done (§6.2) |
| Independent per-device queues defined | Done (§6.4) |
| Realtime event contract defined | Done (§7) |
| Security boundaries defined | Done (§4, `DATABASE.md` §1.1) |
| API contracts defined at the shape level | Done (§5); full OpenAPI is Phase 8 |

**Explicitly not done, per instruction:** no implementation.

---

## 2. Non-negotiable engineering constraints (carried into every phase)

1. **Documentation-only WhatsApp integration.** One file —
   `services/whatsapp-engine/src/adapters/elaina-baileys.adapter.ts` — may import
   `@rexxhayanasi/elaina-baileys`. Enforced by ESLint `no-restricted-imports` + a CI grep that
   fails on any other importer.
2. **No `node_modules` inspection.** Prohibited: reading package source, `grep`/`rg`/`find`/
   `sed` over the package, IDE navigation into it, sub-agents doing any of the above, copying
   implementation, patching, using undocumented methods. Permitted: `npm install`, `npm ls`,
   type checking, and the published README/EXPERIMENTAL.
3. **No invented APIs.** Anything not in the API reference is `UNVERIFIED` and must return a
   capability error.
4. **No fake anything.** No fake QR, no fake delivery status, no seeded production data, no
   inert buttons, no placeholder pages, no TODO implementations.
5. **No gradient.** Solid colors only, in both themes, everywhere.
6. **Persisted scheduling truth.** No in-memory timer is authoritative. Enforced by review and by
   the recovery tests in §7.
7. **One writer per column.** Rust owns transmission facts; Laravel derives message status.
8. **Tenant isolation at three layers** (scope, RLS, composite constraints) with an adversarial
   test suite.
9. **Ambiguity is `UNKNOWN`, never auto-retried.**
10. **No spam evasion.** Consent, suppression, and documented health signals as hard stops.

---

## 3. Phase plan

Each phase ends with: tests run → failures fixed → security review → docs updated → this file
updated with completed/remaining → **no unresolved critical failure carried forward**.

---

### PHASE 1 — Foundation (monorepo + infra skeleton)

**Goal:** every service boots, talks to Postgres and Redis, and has health endpoints. No domain
logic.

Tasks:

1. Monorepo scaffold per `ARCHITECTURE.md` §3 (`apps/`, `services/`, `packages/`,
   `infrastructure/`), root `package.json` workspaces + `Makefile` targets.
2. `services/laravel-core`: Laravel 11 (latest stable), PHP 8.3+, Sanctum installed,
   `.env.example`, `config/elena.php`, structured JSON logging, `healthz`/`readyz`.
3. `services/rust-gateway`: Cargo workspace with `gateway`, `scheduler`, `events`, `webhooks`,
   `shared` crates; Tokio + Axum + Serde + SQLx + Reqwest + Tracing + Redis; `healthz`/`readyz`/
   `metrics`.
4. `services/whatsapp-engine`: Node 22, TS strict, ESM (`"type": "module"`, `module: nodenext`),
   Fastify internal HTTP server, `adapters/elaina-baileys.adapter.ts` created with the interface
   from `ARCHITECTURE.md` §5.2 and **no implementation** — every method returns
   `UnsupportedCapability` until its phase.
5. `apps/dashboard`, `apps/admin`: Next.js (App Router) + TS + Tailwind + Lucide; design tokens
   for the exact palette in the prompt (light `#F8FAFC`/`#FFFFFF`/`#F1F5F9`/`#111827`/`#64748B`/
   `#E5E7EB`/`#2563EB`/`#16A34A`/`#D97706`/`#DC2626`; dark `#09090B`/`#18181B`/`#202024`/
   `#FAFAFA`/`#A1A1AA`/`#303036`); **a lint rule that fails on any `gradient` utility class**.
6. `docker-compose.dev.yml` + `docker-compose.yml` (Postgres 16, Redis 7, MinIO, Reverb, all
   services). Only Nginx publishes ports. Health checks + restart policies on every service.
7. `packages/shared-types` with the canonical event envelope and internal request/response types;
   `packages/api-contracts` skeleton.
8. CI: lint, typecheck, unit tests, migration dry-run, the adapter-import grep, the gradient grep.

Exit criteria: `docker compose up` brings all services healthy; `make test` green; no service
port except 80/443 published; `curl /readyz` on each service reports DB+Redis reachable.

---

### PHASE 2 — WhatsApp documentation, adapter, and the observation ledger

**Goal:** a real device can be paired and can send a real text message, using only documented
APIs. This is the highest-risk phase and is deliberately early.

Tasks:

1. Finalize `docs/BAILEYS_API_REFERENCE.md` against the installed version; record the exact
   version and integrity hash in the engine's `package.json` + lockfile.
2. Implement `ElainaBaileysAdapter`:
   - `initialize` — per-device SQLite auth store directory, `hasOptionalMedia('sharp')` probe,
     pino logger at `silent`/`warn` per env, capability document.
   - `connect` — `makeWASocket` with the documented option subset from the API reference §2.1;
     `ev.on('creds.update', saveCreds)`; `ev.process` for everything else.
   - `disconnect` → `sock.end()`; `destroy` → `sock.logout()` + `clearAuth()`/directory delete.
   - `requestPairingCode` → documented call with all documented error mappings.
   - `sendText`, `sendMedia` (path-based), `sendLocation`, `sendInteractive` (via `MB`).
   - `checkNumbers` → `onWhatsApp`; `getAccountHealth` → the two documented health calls.
   - Explicit `UnsupportedCapability` for: QR (pending O1), sticker/audio/contact/reaction sends,
     view-once text.
3. Connection supervisor: exponential backoff + jitter, max attempts, circuit breaker, Redis
   per-device lease so two workers cannot own one socket, graceful drain before `end()`.
4. Event normalizer: documented events → internal event vocabulary (§12 of the API reference),
   with `normalizeMessageContent` applied to every inbound message.
5. **Observation ledger** (`BAILEYS_API_REFERENCE.md` §11): run one controlled, explicitly
   authorized session against a real device and close O1 (QR shape), O2 (pairing-code field),
   O8 (send-ack timing). Record findings. Nothing is enabled before it is recorded.
6. Adapter contract tests with a **mock engine** (never a mocked package): the adapter is tested
   through its own interface; the package is exercised only in the authorized manual session.
7. `docs/BAILEYS_LIMITATIONS.md` updated with anything discovered.

Exit criteria: pairing works end-to-end on a real device; a real text message is sent and its
`SENT` status recorded; every unsupported capability returns a typed error; adapter is the only
importer; O1/O2/O8 recorded or still explicitly blocking their features.

**Risk:** if O1 cannot be closed, QR stays disabled and pairing-code is the only flow. That is an
acceptable, documented outcome — not a reason to guess.

---

### PHASE 3 — Core backend (auth, tenancy, RBAC, audit)

Tasks:

1. Migrations for `users`, `tenants`, `tenant_members`, RBAC tables, `plans`, `subscriptions`
   (schema only at this phase), `audit_logs`, `system_settings`.
2. Auth: register, login, logout, email verification, password reset, password change, session
   management, optional 2FA (TOTP), login history, account suspension/deletion. Argon2id.
3. Tenancy resolution middleware: derive tenant from authenticated membership or API key; set
   `elena.tenant_id` for RLS; reject any client-supplied tenant id.
4. RBAC: permission catalogue seeder, platform roles (`super_admin`, `platform_support`), tenant
   roles (`owner`, `admin`, `developer`, `operator`, `viewer`), custom roles, Gates/Policies,
   `permission:` middleware, permission-aware navigation payload for the dashboard.
5. Audit logging on every sensitive mutation (actor, action, resource, before/after, request id).
6. API envelope (`success`/`message`/`data`/`meta.request_id`), exception handler, request-id
   middleware, standard error codes.
7. Tenant isolation test suite: cross-tenant read/write attempts on every route + raw SQL with a
   forged `elena.tenant_id`.

Exit criteria: auth flows pass; RBAC matrix test passes for every role × every sensitive route;
isolation suite passes; audit rows exist for every mutation.

---

### PHASE 4 — Device management

Tasks:

1. `whatsapp_devices`, `whatsapp_sessions`, `whatsapp_connections`, `whatsapp_device_events`
   migrations + RLS.
2. Device CRUD with plan-based device limits; `engine_device_key` issuance.
3. Connection orchestration: Laravel → Rust → Node; the documented state machine
   (`CREATED → INITIALIZING → WAITING_FOR_PAIRING|WAITING_FOR_QR → CONNECTED → …`) with
   `CONNECTED` set **only** from a documented `'open'` event.
4. QR/pairing surface: pairing-code flow first (documented); QR only if O1 is closed.
5. Session security: encrypted-at-rest SQLite per device, no plaintext anywhere, `reset session`
   with explicit confirmation + audit entry, no session data in any API response or log.
6. Realtime device events (`tenant.{id}.devices`) + reconnect re-sync.
7. Device detail UI: status, last connected/disconnected, daily usage, queue size, current
   campaign, connection log.

Exit criteria: pair a real device; disconnect/reconnect; session survives an engine restart;
reset session requires confirmation and clears credentials; no credential appears in logs
(verified by a log-scrubbing test).

---

### PHASE 5 — Messaging engine (single sends) — **complete** (delivery evidence blocked by environment)

Tasks:

1. Message intent API: `POST /api/v1/messages/send-{text,image,video,document,location}` with the
   full validation chain from the prompt §19 steps 1–13 (auth → key → permission → subscription
   → quota → device ownership → consent/suppression → payload → id → persist → dispatch →
   `QUEUED` response).
2. `messages`, `message_status_history`, `message_media` migrations; media to object storage with
   magic-byte + MIME + size validation.
3. Rust gateway: intent ingestion, idempotency, device gate, dispatch to engine, event
   application, `SENT` on documented evidence only.
4. Inbound pipeline: `messages.upsert` → normalizer → Rust → Laravel → conversation/message rows
   → realtime → webhook outbox.
5. Status ladder enforcement: `SENT` only; `DELIVERED`/`READ` only if O3/O4 closed, otherwise
   `null` + `delivered_supported: false`.
6. Message list/detail/retry endpoints; retry only for non-ambiguous failures.

Exit criteria: every documented message type sends; inbound messages appear in the inbox in
under 2s; a rejected send produces `FAILED` with a documented reason; ambiguous outcomes produce
`UNKNOWN` and a reconciliation task, never a retry.

---

### PHASE 6 — Campaign system (the core feature)

Tasks in order — each depends on the previous:

**6.1 Campaign CRUD + lifecycle**
`campaigns`, `campaign_devices`, `campaign_schedules`, `campaign_runs`, `campaign_events`
migrations. States: `DRAFT → SCHEDULED → PREPARING → QUEUED → RUNNING → (PAUSING) → PAUSED →
COMPLETED | CANCELLED | FAILED`. Duplicate, archive, delete-draft. Every transition audited and
emitted as an event.

**6.2 Audience + materialization**
Contact/group/segment/manual/CSV/XLSX import with the full validation list (phone format,
normalization, size, MIME, duplicate detection, rejected-row review, import summary).
Materialization writes one `campaign_recipients` row per recipient with a **fixed `device_id`**
and a deterministic `position`, enforcing `UNIQUE (campaign_run_id, phone_e164)`. Opt-out and
suppression filtering is applied by the same SQL view used by the preview count, so preview and
materialization cannot disagree. Auto-distribution is opt-in and still writes a concrete
`device_id`.

**6.3 Composer + personalization**
Type list generated from `BAILEYS_API_REFERENCE.md` §6.1 (so unsupported types cannot appear).
Variables `{{name}}`, `{{first_name}}`, `{{phone}}`, `{{company}}`, `{{custom}}` with
preview-against-a-real-sample-contact. Unresolved placeholders **block** the send with a
per-recipient `SKIPPED` reason; never sent literally.

**6.4 Scheduler + per-device lanes** (`ARCHITECTURE.md` §6, normative)
- `device_queue_state` with the one-active-lane-per-device unique index.
- Lane supervisor loop (250ms, sharded) + reconciler loop (5s).
- Lease acquisition and recipient claim, both `FOR UPDATE SKIP LOCKED`.
- Delay sampling for `FIXED`/`RANGE`, persisted per attempt, deterministic on replay.
- `next_eligible_at = completed_at + interval`, first recipient immediate.
- Priority bands: retry band → main band.
- Gate order: device connected → run running → daily quota → quiet hours → expiration → account
  health.
- Backpressure: per-lane in-flight cap, per-device token bucket, per-tenant cap, engine circuit
  breaker.

**6.5 Controls**
Pause, resume, cancel, retry-eligible-failures — all operating on the real queue (never
frontend-only). `PAUSING` is a real state: no new claims, in-flight attempts complete and are
recorded. Cancel leaves in-flight attempts to finish (aborting mid-flight creates ambiguity).

**6.6 Recipient tracking + statistics**
`campaign_recipient_attempts`, `campaign_statistics` (recomputed, never blindly incremented),
recipient log with the full field list and every filter, CSV export.

**6.7 Preview + estimate**
Eligible count, devices, per-device interval, per-lane span, summed estimate, quiet hours, daily
limits, excluded contacts, new-chat quota impact. Labelled approximate, never a guarantee.

**6.8 Realtime campaign progress**
`tenant.{id}.campaigns` events with `seq`; progress computed from persisted rows.

Exit criteria: every item in §7 below passes.

---

### PHASE 7 — Realtime infrastructure

Tasks: Reverb setup; private channel authorization per tenant/platform; event envelope with
`event_id`/`seq`/`version`; gap detection + REST re-sync; reconnect replay from a short Redis
stream; realtime surfaces for devices, campaigns, messages, API monitoring, webhook monitoring,
infrastructure health.

Exit criteria: a client that disconnects for 30s reconnects and converges to the authoritative
state; a forged channel subscription is rejected; no tenant sees another tenant's channel.

---

### PHASE 8 — Public REST API

Tasks: all endpoints in the prompt's list (devices, messages, campaigns, contacts, webhooks,
api-keys, analytics); API key generation/revocation/rotation/permissions/expiry/IP allowlist/
last-used/usage; hashed secrets with one-time display; rate limiting; pagination/filter/sort;
idempotency; OpenAPI 3.1 generated from the actual contract; interactive explorer in the
dashboard.

Exit criteria: every documented endpoint has a passing contract test; OpenAPI validates and
matches responses; a revoked key gets 401; an out-of-scope key gets 403; replaying an
idempotency key returns the original response.

---

### PHASE 9 — Webhooks

Tasks: subscription CRUD + test endpoint; HMAC-SHA256 signing (`X-Webhook-ID`,
`X-Webhook-Timestamp`, `X-Webhook-Signature`); transactional outbox; delivery workers with
exponential backoff; delivery history; manual retry; DLQ; duplicate-event protection; SSRF
defence (scheme allowlist, DNS pinning + re-validation, private/reserved range blocking,
redirect re-validation, egress-proxy enforcement).

Exit criteria: signature verifies with the published algorithm; SSRF test suite blocks
`127.0.0.1`, `10/8`, `169.254/16`, `::1`, `file://`, and a redirect-to-private; a failed
endpoint lands in the DLQ after the backoff ladder.

---

### PHASE 10 — Customer dashboard

Tasks: overview, device manager, campaign manager (wizard: info → devices → audience → composer →
sending config → review), contact manager, inbox, templates, webhooks, API keys, API logs,
analytics, settings, team management, billing. Every control wired to a real endpoint. Dark/light,
responsive, no horizontal overflow, no gradient.

Exit criteria: every page has real data or a real empty state; every button performs a real
action; mobile pass at 375px; `gradient` lint clean.

---

### PHASE 11 — Admin dashboard

Tasks: platform overview (real metrics), tenant management (create/edit/suspend/reactivate),
plan management, subscription/billing views, usage inspection, platform monitoring (real service
health), system settings, maintenance mode, global quotas/rate limits, announcements, audit log
browser. `platform_support` sees no customer secrets; every admin read of tenant data is audited.

---

### PHASE 12 — Automation builder + SDKs

Tasks: workflow CRUD with versioning; triggers (inbound, keyword, contact created, campaign event,
webhook event, schedule); actions (send text/media, tag, update attribute, webhook, assign
conversation, wait, route); visual builder with drag-drop; execution history; loop prevention
(max depth + visited-set); execution limits; pause/resume. SDKs: TypeScript, PHP, Python with
auth, devices, messages, campaigns, contacts, webhooks, error handling, request ids, timeouts.

---

### PHASE 13 — Security hardening + full test sweep

Tasks: OWASP review per surface; dependency audit; secret scanning in CI; rate-limit verification;
CSRF/XSS/SQLi/SSRF regression suites; session-credential log scrub test; permission matrix test
across every role; tenant isolation re-run with new endpoints; performance tests (lane throughput,
API latency p95, DB under 1M recipients); queue stress (10k recipients, 5 devices, restart
mid-run); scheduler recovery tests; end-to-end run of the prompt's 18-step workflow with mocked
WhatsApp.

---

### PHASE 14 — Production deployment

Tasks: production Dockerfiles (multi-stage, non-root, read-only rootfs where possible), production
compose, Nginx vhosts + TLS (Let's Encrypt, auto-renew), env templates with no secrets committed,
migration/rollback scripts, backup + restore scripts (DB, engine volume, object storage) with a
tested restore, log rotation, monitoring stack, restart-policy verification, VPS reboot recovery
test, deployment + rollback documentation.

Exit criteria: a fresh VPS deploys from scratch in one documented sequence; reboot recovery
verified; a restore from backup verified; no internal port published; TLS A-grade.

---

## 4. Campaign scheduling test matrix (Phase 6 gate)

The prompt's 14 critical tests, plus the ones this design adds. Each is an automated test that
fails the build.

| # | Test | Asserts |
|---|---|---|
| C1 | First recipient immediate | With a 15s interval and 10 recipients, attempt #1's `dispatch_at` is within 1s of lane ready time |
| C2 | Next recipient respects interval | attempt #2 `dispatch_at - attempt #1 completed_at >= 15000ms - tolerance` |
| C3 | No pre-start delay | Campaign start → first dispatch latency < 2s, i.e. the interval is **not** applied before the campaign |
| C4 | Devices independent | 3 devices with 10s/20s/30s: each lane's observed inter-attempt gaps match its own config ±5%; lane A never influences lane B |
| C5 | No shared state across campaigns | Two campaigns on disjoint devices: pausing one leaves the other's cadence untouched; the second's counters are its own |
| C6 | Pause prevents dispatch | After pause, zero new attempt rows for 2× interval |
| C7 | Resume restores state | After resume, next dispatch = `max(persisted_next_eligible_at, now)`; cursor is unchanged; no duplicate recipients |
| C8 | Cancel prevents dispatch | After cancel, zero new attempts; remaining recipients `CANCELLED`; in-flight attempt completes and is recorded |
| C9 | Restart preserves progress | Kill the scheduler mid-run, restart: no duplicate send, cursor preserved, `next_eligible_at` honored, no burst catch-up |
| C10 | Duplicate recipients prevented | Import with duplicates → one `campaign_recipients` row per number (`UNIQUE` violation caught and reported, not silently merged) |
| C11 | Duplicate dispatch prevented | Two scheduler workers race the same lane: exactly one attempt row per `(recipient, attempt_number)`; the loser skips |
| C12 | Retry follows safe rules | Retryable failure → `RETRY_READY` with backoff; ambiguous → `UNKNOWN` + reconciliation task, **zero** automatic retries |
| C13 | Opt-out excluded | Opted-out/suppressed contacts never enter `campaign_recipients`; preview count equals materialized count |
| C14 | Realtime matches persisted | Broadcast progress equals a fresh `GROUP BY` over `campaign_recipients` at every checkpoint |
| C15 | Interval measured from completion | A deliberately slow attempt (simulated 8s) pushes the next dispatch to `completed_at + interval`, not `dispatch_at + interval` |
| C16 | Fixed vs range | `FIXED` → every `interval_applied_ms` equals config; `RANGE` → every value within bounds, and replay after restart reproduces the persisted values |
| C17 | Millisecond precision | A 250ms interval yields observed gaps ≥ 250ms and ≤ 250ms + dispatch latency |
| C18 | Daily quota | Quota of 100 with 150 recipients: exactly 100 attempts on day 1, lane holds, 50 on day 2 |
| C19 | Quiet hours | With a quiet window starting in 30s, no attempt row is created inside the window; the lane resumes at window end |
| C20 | One lane per device | Two campaigns targeting the same device: the second waits (`QUEUED`) until the first's lane releases; the unique index holds under concurrency |
| C21 | Disconnect mid-run | Device disconnects: lane → `PAUSED_DEVICE`, no dispatch, reconnect → resumes at `max(next_eligible_at, now)`, progress intact |
| C22 | Ambiguous outcome | Simulated "accepted, no outcome": `UNKNOWN` + reconciliation, and the operator override is audited |
| C23 | Dashboard refresh | Repeated progress reads (1000×) change no scheduling column |
| C24 | Lease expiry | A worker killed holding a lease: the reconciler returns the lane to the pool within one lease period, without duplicating the in-flight attempt |

Tolerance policy: timing assertions allow `+50ms` scheduling jitter plus measured dispatch
latency; they never allow a *shortfall* (a gap shorter than configured).

---

## 5. Test strategy summary

| Layer | Tooling | Coverage target |
|---|---|---|
| Laravel unit + feature | Pest/PHPUnit | auth, RBAC, tenancy, campaigns, billing, webhooks, API |
| Laravel tenant isolation | dedicated suite | every route × cross-tenant attempt |
| Rust unit | `cargo test` | delay math, classification, backoff, claim SQL |
| Rust integration | `tokio::test` + real Postgres/Redis (testcontainers) | lanes, leases, recovery, idempotency, C1–C24 |
| Node adapter | Vitest against the adapter interface | state machine, event normalization, capability errors |
| Node ↔ engine | mock WhatsApp server | full send/inbound lifecycle without a real account |
| Frontend | Vitest + Testing Library + Playwright | forms, tables, permissions, responsive, realtime sync, no-gradient |
| E2E | Playwright + mocked WhatsApp | the prompt's 18-step workflow |

**Real WhatsApp integration tests** are manual, explicitly authorized, run against a dedicated
test number, and recorded in the observation ledger. They are never part of CI.

---

## 6. Risk register

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| QR payload shape never documented | High | QR login blocked | Pairing-code is primary; QR gated behind O1; no fake QR |
| Delivery/read receipt shapes never documented | High | `DELIVERED`/`READ` unavailable | Stop at `SENT`; report `null` with `delivered_supported: false`; never infer |
| Account limitation/ban during testing | Medium | Test device lost | Dedicated test number, conservative intervals, health-signal stops, no bulk tests on real accounts |
| Package upgrade breaks the adapter | Medium | Build failure | Exact version pin, lockfile, contract tests, upgrade checklist |
| Rust scheduler correctness under crash | Medium | Duplicate/lost sends | Lease + claim + unique attempt index + reconciler + C9/C11/C24 |
| Two workers on one socket | Medium | Session corruption | Redis device lease; worker refuses a second socket |
| Campaign volume overwhelms Postgres | Medium | Slow claims | Cursor window in Redis, `FOR UPDATE SKIP LOCKED`, partial indexes, hash partitioning for huge runs |
| Tenant data leak | Low | Critical | Three-layer isolation + adversarial suite + audit |
| Webhook SSRF | Low | Critical | DNS pinning, range blocking, redirect re-validation, egress proxy |
| Scope creep into unproven features | High | Fake functionality | Capability list generated from the API reference; unsupported → typed error |

---

## 7. Definition of done (project level)

Mirrors the prompt's §30, restated as verifiable gates:

- **Infrastructure:** all services start; migrations run; compose deployment works; health and
  readiness endpoints report truthfully; reboot recovery verified.
- **Auth:** registration, login, RBAC, and tenant isolation all pass automated tests.
- **WhatsApp:** documented authentication works on a real device; documented sends work; inbound
  events work; every unsupported capability returns a typed error and is documented.
- **Campaign:** C1–C24 pass; the 18-step E2E workflow passes with a mocked engine.
- **Realtime:** device, campaign, message, API, and webhook updates arrive; reconnect converges.
- **API:** every endpoint works; OpenAPI matches; keys, scopes, rate limits, idempotency verified.
- **Security:** OWASP suites pass; no secret in any log or response; SSRF blocked; consent
  enforced.
- **Dashboard:** every page real; mobile pass; dark mode; no gradient; no inert control.

Until every gate is verified, this file must not claim production readiness.

---

## 8. Progress log

### Phase 0 — Design baseline (complete)

Completed: repository inspection; official documentation review; architecture; database schema;
Baileys API reference; Baileys limitations; scheduling semantics; test matrix; risk register.

Implemented files: `ARCHITECTURE.md`, `DATABASE.md`, `DEVELOPMENT_PLAN.md`,
`docs/BAILEYS_API_REFERENCE.md`, `docs/BAILEYS_LIMITATIONS.md`.

Database changes: none (design only).
API changes: none (shapes designed only).
Tests executed: none (no code).
Known limitations: the two documentation gaps in `BAILEYS_LIMITATIONS.md` L1.1 (QR shape) and
L4 (delivery/read receipt shapes) block those features until the observation ledger entries close.
Remaining work: Phases 1–14.
Next phase: **Phase 1 — Foundation.**

### PHASE 1 — Foundation (monorepo + infra skeleton) — **complete**

```
PHASE 1 — Foundation
Completed features:
  Monorepo scaffold per ARCHITECTURE.md §3 with npm workspaces; four Rust crates in a
  Cargo workspace; Laravel 13 + Sanctum; two Next.js apps; compose for dev and prod;
  CI with eight gates. Every service boots, connects to Postgres and Redis, and reports
  truthful probes. Verified live, not assumed (see Tests executed).

  The cross-service HMAC scheme is implemented three times — PHP, Rust, Node — and all
  three assert the same published vector, so a drift fails a suite instead of failing
  in production.

Implemented files:
  Root: package.json (workspaces), Makefile (21 targets), .env.example, .gitignore,
    .dockerignore, README.md, docker-compose.yml, docker-compose.dev.yml
  infrastructure/docker/: laravel-core.Dockerfile, laravel-core.dev.Dockerfile,
    whatsapp-engine.Dockerfile, rust-service.Dockerfile, frontend.Dockerfile,
    php-production.ini, php-development.ini
  infrastructure/nginx/: default.conf.template, dev.conf.template
  infrastructure/postgres/: init-dev.sql
  .github/workflows/ci.yml
  scripts/no-gradient.mjs                       (gradient gate, verified to catch a violation)
  packages/shared-types/                        (canonical cross-service contract)
  packages/design-tokens/                       (exact palette, light + dark, no gradient token)
  packages/api-contracts/                       (OpenAPI 3.1 assembled from fragments)
  services/laravel-core/: config/elena.php, config/logging.php (json channel),
    app/Support/{ApiResponse,ErrorCode,HealthProbe,InternalSigner}.php,
    app/Exceptions/{ApiException,UnsupportedCapabilityException,ApiExceptionRenderer}.php,
    app/Http/Middleware/AssignRequestId.php, app/Http/Controllers/HealthController.php,
    routes/api.php, bootstrap/app.php
  services/rust-gateway/crates/shared/src/: config.rs, auth.rs, error.rs, health.rs,
    telemetry.rs, service.rs, lib.rs
  services/rust-gateway/crates/gateway/src/: main.rs, lib.rs, app.rs, auth_layer.rs, body.rs
  services/rust-gateway/crates/{scheduler,events,webhooks}/src/main.rs
  services/whatsapp-engine/: src/{config,logger,server,health,version}.ts,
    src/auth/internal.ts, src/types/adapter.ts, src/adapters/elaina-baileys.adapter.ts
    (interface only — every method returns UnsupportedCapability), eslint.config.mjs,
    scripts/check-adapter-imports.mjs
  apps/dashboard/: app/{layout,page}.tsx, app/globals.css, lib/api.ts, components/{ui,system-status}.tsx
  apps/admin/: app/{layout,page}.tsx, lib/api.ts, components/{ui,platform-status}.tsx

Database changes:
  None. The four Laravel framework migrations (users, cache, jobs, personal_access_tokens)
  exist; the schema probe reports them. Domain tables arrive in Phases 3–6.

API changes:
  GET /api/v1/health    — liveness, no dependency access
  GET /api/v1/ready     — real DB, cache, Redis, and schema round trips; 503 when any fails
  GET /api/v1/version   — service, version, PHP, Laravel, environment
  Rust services: GET /healthz, /readyz, /version on each of the four binaries
  Engine: GET /healthz, /readyz, /version, plus typed-refusal stubs for every device route
  Internal: GET /internal/v1/whoami on the gateway (proves the signed auth boundary end to end)
  OpenAPI 3.1 document generated at packages/api-contracts/openapi.json and CI-checked for drift.

Tests executed:
  Node (Vitest)     4 files, 32 tests — config resolution, HMAC verify, server routing,
                    cross-language signature vector
  PHP (PHPUnit)     3 files, 31 tests — health probes, error envelope, request-id middleware,
                    InternalSigner, signature parity
  Rust (cargo test) 4 files, 36 tests — HMAC + tamper/replay/rotation, cross-language vector,
                    config resolution/validation, gateway HTTP surface over Tower oneshot
  Guards            no-gradient (20 files), adapter-imports (9 files), OpenAPI validation
  Linters           ESLint (engine), Pint (PHP), rustfmt + clippy -D warnings
  Live verification every service started against real Postgres 16 and Redis 7 and probed:
                    Laravel /ready reported database, redis, cache, schema (4 migrations)
                    all four Rust services returned 200 with both dependencies ok
                    a Docker-built gateway image ran and probed both dependencies
                    PHP-signed -> Node-verified call returned a typed capability refusal
                    (404/422, not 401), proving the signature verified across languages

Test results:
  All green. 99 automated tests (32 + 31 + 36), 0 failures, 0 ignored, 0 flakes.
  Three real defects were found and fixed during the phase, each by a test or a probe:
    1. The auth middleware wrapped the router fallback, so an unknown path answered 401
       instead of 404 — a caller could not distinguish "no such route" from "authenticate".
       Fixed by using `route_layer`, which applies only to routes that exist.
    2. The Rust Docker image silently shipped the `fn main() {}` placeholder: Docker
       preserves copy timestamps, so the real sources were older than the stubs and cargo
       concluded nothing had changed. The image looked healthy at 404 KB. Fixed by touching
       the sources and adding a `--version` build gate that fails on a placeholder binary.
    3. The Dockerfile pinned rust:1.83 while the dependency graph needs edition-2024
       support (Cargo 1.85+); `--locked` plus a pinned rust-toolchain.toml now make the
       image and the host agree exactly.

Known limitations:
  - The engine reports zero WhatsApp capabilities: every adapter method returns
    UNSUPPORTED_CAPABILITY. This is correct for Phase 1 — the package is not yet a
    dependency and no capability is claimed before it is implemented and observed.
  - QR login, delivery receipts, read receipts, and account-health signals are false in
    the capability document (BAILEYS_LIMITATIONS.md L1.1, L4; ledger O1/O3/O4).
  - BROADCAST_CONNECTION is `log`: Reverb is configured in compose but the realtime
    transport is wired in Phase 7.
  - `packages/sdk` and `packages/api-contracts` path coverage beyond the health surface
    are Phase 8/12.

Remaining work:
  Phase 2 onward. Nothing from Phase 1 is deferred.

Next phase: PHASE 2 — WhatsApp documentation, adapter, and the observation ledger.
```

### PHASE 2 — WhatsApp documentation, adapter, and observation ledger — **complete**

```
PHASE 2 — WhatsApp documentation and adapter
Completed features:
  The adapter is real. `@rexxhayanasi/elaina-baileys@1.4.7` is a pinned dependency and the
  adapter opens a documented session, requests a pairing code, sends text/media/location,
  checks numbers, reads account health, normalizes inbound messages, reconnects with backoff,
  and seals sessions at rest. Everything is implemented against the published README and
  EXPERIMENTAL.md; nothing was inferred from package source.

  The adapter surface is decomposed so policy is testable without a socket:
    connection/lease.ts        per-device Redis lease (engine:device:{id}), CAS renew/release
    connection/supervisor.ts   exponential backoff + full jitter, circuit breaker, legal edges
    events/normalizer.ts       documented events -> ENGINE_EVENT_TYPES, normalizeMessageContent
    session/vault.ts           AES-256-GCM at-rest sealing of the auth DB *and* its SQLite
                               WAL/SHM sidecars, per-device HKDF key
    session/journal.ts         bounded getMessage journal (replaces makeInMemoryStore)
    adapters/elaina-baileys.adapter.ts  the only importer; PackageDriver is the only code that
                               calls the package

  Refusals, each naming its evidence and, importantly, its *reason class*:
    QR login        -> unsupported_capability: qr_login (L1.1 / ledger O1). No QR rendered.
    sticker/contact/reaction/view_once_text -> unsupportedSendTypes: S2 documents no send
                       shape for these, so sending would be a guess (L3.2).
    poll/album/audio/interactive -> deferredSendTypes: S2 *does* document send shapes for
                       these; they are withheld for documented recipient-side reasons (L3.3)
                       — poll settings are gated per receiving account, album-level caption is
                       a wire fingerprint, voice notes must be opus/Ogg with nothing
                       transcoding, and the `song` variant rides on `externalAdReply` which can
                       discard the whole audio message on some receivers.
    DELIVERED/READ  -> never emitted; the ladder stops at SENT (L4.1/L4.2/L4.3, O3/O4).
  A send that is outstanding when the socket closes is recorded UNKNOWN/AMBIGUOUS and is
  never retried.

Implemented files:
  services/whatsapp-engine/src/types/wa-driver.ts        (documented package surface, no import)
  services/whatsapp-engine/src/types/errors.ts           (typed engine errors -> HTTP mapping)
  services/whatsapp-engine/src/connection/lease.ts       (Memory + Redis lease stores)
  services/whatsapp-engine/src/connection/supervisor.ts  (backoff, circuit breaker, transitions)
  services/whatsapp-engine/src/events/normalizer.ts      (event vocabulary + text extraction)
  services/whatsapp-engine/src/session/vault.ts          (seal/unseal/purge)
  services/whatsapp-engine/src/session/journal.ts        (bounded message journal)
  services/whatsapp-engine/src/adapters/elaina-baileys.adapter.ts (rewritten: full adapter)
  services/whatsapp-engine/src/index.ts                  (composition root, graceful shutdown)
  services/whatsapp-engine/src/server.ts                 (new error mapping + /observations)
  services/whatsapp-engine/src/config.ts                 (Redis lease + stable dev session key)
  services/whatsapp-engine/src/logger.ts                 (DefaultDeviceLogger sink)
  services/whatsapp-engine/tests/support/fake-driver.ts  (WaDriver fake — not a module mock)
  services/whatsapp-engine/tests/adapter.test.ts         (59 adapter contract tests)
  services/whatsapp-engine/package.json                  (elaina-baileys, sharp, better-sqlite3,
                                                          redis — all pinned exact)
  packages/shared-types/src/index.ts                     (INITIALIZING -> DISCONNECTED edge)
  docs/BAILEYS_API_REFERENCE.md                          (§11 status + instrumentation, §12 real)
  docs/BAILEYS_LIMITATIONS.md                            (new L1.6: plaintext while connected)
  .env.example, docker-compose.yml, docker-compose.dev.yml (lease + max-device config)

Database changes:
  None. Device sessions live on the engine's own volume, encrypted at rest; the domain tables
  are Phases 3–6. The engine deliberately does not persist auth state in Postgres, because the
  documented store is file-backed and the README documents no Postgres-backed key store
  contract for it beyond the named helper (see L1.6).

API changes:
  GET  /engine/v1/devices/:deviceId/observations   new: ledger diagnostics (counts + stored flag)
  Existing routes keep their shapes; the error envelope gained typed codes:
    device_not_connected (409), device_leased (409), pairing_pending (409, seconds_left),
    rate_limited (429), forbidden (403), quota_exceeded (429), send_rejected (502),
    dependency_unavailable (503), unsupported_capability (422), validation_error (400)
  Capability document now reports pairingCodeLogin, numberVerification, accountHealthSignals
  and the five documented send types; qrLogin/deliveryReceipts/readReceipts stay false.

Tests executed:
  Node (Vitest)     5 files, 94 tests (was 32). New: 62 adapter + config tests covering the
                    capability document, live-connection gate, QR refusal, connection lifecycle,
                    lease contention, every send shape, UNKNOWN-on-close, pairing error mapping,
                    content normalization, receipt counting, number verification, account
                    health, destroy, the session vault, and shutdown.
  PHP (PHPUnit)     31 tests, unchanged and green.
  Rust (cargo)      36 tests, unchanged and green.
  Guards            adapter-imports (16 files: exactly one importer), no-gradient (20 files),
                    OpenAPI drift, Pint, ESLint, rustfmt, clippy -D warnings.
  Live verification (each command was run; results are what they returned)
    PackageDriver against the installed package: version 1.4.7, loggedOut 401,
    hasOptionalMedia('sharp') true, normalizeMessageContent unwrapped
    {ephemeralMessage:{message:{extendedTextMessage:{text}}}} to {extendedTextMessage:{text}},
    getContentType returned extendedTextMessage.
    Real `useSqliteAuthState` round trip: open -> saveCreds -> close -> seal -> unseal ->
    reopen. The restored database reopened cleanly (creds.registered read back). This is what
    exposed the WAL/SHM defect below.
    Engine started for real on 127.0.0.1:7199 with ENGINE_REDIS_URL set, signed every route:
      /healthz 200, /version 200 (truthful capability document), /readyz 200
      send to an unpaired device        409 device_not_connected
      connect with live disabled        503 dependency_unavailable
      connect method=qr                 422 unsupported_capability, limitation_ref names O1
      observations / status             200 with honest empty values
      unsigned request                  401; wrong signature 401 (signature did not match)
    Redis lease exercised with two independent clients: A acquires, B is refused, B cannot
    renew or release A's lease, A renews, A releases, B then acquires, and an expired lease
    frees the device (a crashed worker must not lock it out forever).
    SIGTERM against the real process: logged "shutting down" then "shutdown complete", exit 0.

Test results:
  All green. 161 automated tests (94 Node + 31 PHP + 36 Rust), 0 failures, 0 flakes.
  Six real defects were found and fixed during the phase, each by a test or a probe:
    1. The SQLite store writes `session.db-wal` and `session.db-shm` beside the database
       (observed directly). Sealing only `session.db` left the most recent credential writes
       in plaintext. The vault now archives every artefact in one authenticated container and
       restores them together; tests assert no plaintext survives and a flipped byte is
       rejected rather than partially restored.
    2. The close path jumped CONNECTED -> RECONNECTING, an edge the shared state machine does
       not have. The device now passes through DISCONNECTED first, so the API sees the real
       intermediate state.
    3. INITIALIZING -> DISCONNECTED (operator cancels a connect before `open`) was missing from
       the shared transition table. Added to packages/shared-types.
    4. In-flight sends were never registered, so a socket closing mid-send produced no UNKNOWN
       record and the caller could believe the send succeeded. Sends now register before the
       await and are resolved or cleared deterministically.
    5. The development session key was generated per process, which would have made every
       sealed session unopenable after a restart — indistinguishable from a logged-out device.
       It is now persisted in the engine data directory (0700) and read back on boot.
    6. The capability document listed `audio`, `poll` and `album` as "no documented send shape".
       They are documented in S2. The document now separates `unsupportedSendTypes` (no shape —
       sending is a guess) from `deferredSendTypes` (shape documented, withheld by policy), so a
       reader is not told the package cannot do something it can.

Known limitations:
  - `sendInteractive` (the plan's task 2) is **not** implemented, and this is deliberate. The
    documented builders (`new MB.Button(sock).…send(jid)`) return a value S2 does not specify for
    every builder, and `AIRich` is marked mostly DERIVED with the README stating rich cards depend
    on app version, protocol, account rollout and message-type compatibility. A send path whose
    success signal is undocumented would have to report `SENT` on an unknown return, which is
    exactly the fabrication the policy forbids. It is listed under `deferredSendTypes` so the gap
    is visible rather than hidden.
  - No observation-ledger entry is closed. O1–O9 all require a controlled session against a
    real WhatsApp account, which this environment does not have. They are recorded as BLOCKED
    with the exact evidence needed to close each, and the instrumentation that will collect it
    is already live (GET .../observations, plus structured logs of unshaped events).
    Consequences, unchanged from Phase 1: no QR login, no DELIVERED/READ status.
  - A connected device necessarily has a plaintext SQLite file while it runs; the documented
    store owns the file handle and offers no encryption hook (L1.6). Idle sessions are sealed.
  - L2.5 (concurrent sockets) is mitigated structurally by the lease, not proven safe by the
    package's documentation.
  - The lease is in-process only unless ENGINE_REDIS_URL is set; the engine logs a warning and
    production compose sets it.

Remaining work:
  None from Phase 2. The QR/receipt capabilities remain blocked on O1/O3/O4 by design, not by
  unfinished work.

Next phase: PHASE 3 — Database schema and domain models.
```

### PHASE 3 — Core backend (auth, tenancy, RBAC, audit) — **complete**

```
PHASE 3 — Core backend (auth, tenancy, RBAC, audit)
Completed features:
  Authentication is real and complete: register (creates a workspace and an owner membership),
  login, logout, TOTP two-factor (enrol, confirm, challenge, replay refusal, recovery codes),
  password change, password reset, email verification, session listing and revocation, login
  history, account deletion, and suspension. Argon2id throughout.

  TOTP is implemented in-house (`App\Support\Auth\Totp`, RFC 4226/6238, SHA-1, 6 digits, 30s,
  ±1 window) and verified against both RFC test vector sets rather than eyeballed. Replay is
  prevented by persisting the accepted counter (`two_factor_last_counter`), so a code captured
  over a shoulder is useless for the rest of its window.

  Tenancy has three layers that are tested independently, because they fail differently:
    1. routing/middleware   a tenant is derived from the caller's ACTIVE membership, never from
                            request input; naming another tenant is a 403, never a fallback
    2. model scope          `TenantScope` adds `where tenant_id = …`; a create with no context
                            throws rather than guessing a tenant
    3. row-level security   ENABLE + FORCE, so the owning connection is filtered too; a raw
                            `DB::table()` query is still confined

  RBAC is a static catalogue of 61 permissions in 14 groups with an exhaustive role matrix
  (owner/admin/developer/operator/viewer + super_admin/platform_support). Tenants may compose
  custom roles but cannot invent permission keys — the matrix test asserts the seeder and the
  catalogue agree in both directions, so a UI check and an enforcement check can never disagree.

  Audit logging records the *diff*, not the row, and redacts by attribute-name fragment. Every
  sensitive mutation writes a row carrying the request id, so a customer-quoted request id finds
  the exact audit entry it produced.

Implemented files:
  app/Support/Tenancy/TenantSession.php        sole owner of the three GUCs; activate/focusUser/
                                               clear/withoutIsolation/asSystem
  app/Support/Tenancy/{TenantContext,TenantResolver,Principal}.php
  app/Support/Rbac/{PermissionCatalogue,PermissionResolver,NavigationBuilder}.php
  app/Support/Audit/AuditLogger.php            diff + fragment redaction
  app/Support/Auth/{Totp,AuthService,TwoFactorService,AuthEventLogger}.php
  app/Support/{PublicId,ErrorCode,ApiResponse}.php
  app/Http/Middleware/{EstablishTenantContext,ResolveAccountContext,EnsurePermission,
                       EnsurePlatformPermission,AssignRequestId}.php
  app/Http/Controllers/Auth/{AuthController,AccountController,PasswordResetController}.php
  app/Http/Controllers/{NavigationController,Platform/PlatformController}.php
  app/Notifications/{ResetPasswordNotification,VerifyEmailNotification}.php
  app/Models/Concerns/{HasUuidV7,BelongsToTenant,TenantScope}.php
  app/Models/{User,Tenant,TenantMember,Role,Permission,ModelHasRole,ModelHasPermission,
              Subscription,Plan,AuthEvent,AuditLog,NotificationRecord,TwoFactorRecoveryCode}.php
  database/seeders/{RbacSeeder,PlanSeeder,SuperAdminSeeder}.php
  database/migrations/2026_12_05_010{0,1,2,3,4,5}_*.php   (10 migrations)
  routes/api.php, bootstrap/app.php, config/{elena,hashing}.php

Database changes:
  10 migrations, applied clean with `migrate:fresh`:
    users (uuid pk, password_hash, two_factor_last_counter), tenants, tenant_members,
    roles/permissions/role_permissions/model_has_roles/model_has_permissions,
    plans/subscriptions, auth_events/two_factor_recovery_codes/password_reset_tokens,
    audit_logs/notifications/system_settings, and the RLS migration.
  Every tenant-owned table carries ENABLE + FORCE ROW LEVEL SECURITY. `tenants` gets a split
  policy (SELECT via membership, write only from inside the tenant or under bypass) because a
  single FOR ALL policy cannot express both and one of them is required for signup to work.
  `personal_access_tokens` was rewritten from `morphs()` to `uuidMorphs()`: the stock shape makes
  `tokenable_id` a bigint and the first token issuance fails against uuid users.

API changes:
  POST   /api/v1/auth/register|login|logout|two-factor-challenge|password
  POST   /api/v1/auth/forgot-password|reset-password|email/verify/resend
  GET    /api/v1/auth/verify-email/{id}/{hash}         (signed URL, no session)
  GET    /api/v1/auth/me|sessions|login-history
  DELETE /api/v1/auth/sessions/{id}|account
  POST   /api/v1/auth/two-factor/enable|confirm|recovery-codes ; DELETE /api/v1/auth/two-factor
  GET    /api/v1/navigation                             (tenant-scoped, permission-aware)
  GET    /api/v1/platform/tenants|audit-logs|system-status   (platform permissions, audited)
  Two token kinds, mutually exclusive by ability: `session` for normal use, and a 5-minute
  `two-factor-challenge` token that only the challenge route accepts.

Tests executed:
  PHP (PHPUnit)  120 tests, 721 assertions (was 31). Suites: Auth (registration, login, 2FA,
                 password reset, account), Tenancy (isolation), Rbac (catalogue matrix and the
                 role × route matrix), Audit (trail).
  Node (Vitest)  94 tests, unchanged and green.
  Rust (cargo)   36 tests, unchanged and green.
  Guards         adapter-imports (16 files, exactly one importer), no-gradient (20 files),
                 OpenAPI drift (3 operations / 3 paths), Pint, ESLint, Next builds.
  Live verification (each command was run; results are what they returned)
    Real server on 127.0.0.1:7316 against the dev database:
      register -> 201 with a workspace; login -> token; /auth/me -> tenant + 55 permissions,
      roles ["owner"]; /navigation -> 12 sections. A second workspace registered, and the first
      user naming its public id received 403 tenant_not_accessible while its own returned 200.
      Super admin seeded from env, then /platform/tenants returned all 3 workspaces with free
      plan limits, /platform/system-status returned real counts, /platform/audit-logs returned
      the platform reads that had just been made.

Test results:
  All green. 250 automated tests (120 PHP + 94 Node + 36 Rust), 0 failures, 0 flakes.
  Eight real defects were found and fixed during the phase, each by a test or a live probe:
    1. **Tenant resolution was impossible.** Reading `tenant_members` is RLS-protected, and
       nothing set `elena.user_id` before the resolver ran, so every authenticated user read as
       "no membership" and the entire workspace surface was unreachable. The middleware now sets
       the user GUC first, and resolution activates the tenant before computing permissions —
       without that, every principal resolved with an empty permission set while every request
       returned 403.
    2. **`tenants` had no RLS at all**, so tenant rows were globally readable and writable. It
       now has a split read/write policy; signup works because the insert policy admits an
       authenticated caller, and cross-tenant writes are refused.
    3. **A tenant-less audit row could not be written.** A platform read produces an audit row
       with `tenant_id = NULL`, which no tenant policy admits. The logger now writes such rows
       under the bypass, decided by the *row's* tenant rather than the actor's — a platform
       administrator has a workspace of their own.
    4. **`withoutIsolation` destroyed the caller's tenant.** It restored the GUCs to empty
       instead of their previous values, so a platform read followed by any tenant-scoped write
       in the same request failed with `new row violates row-level security policy`.
    5. **`clear()` left the model layer scoped.** It reset the GUCs but not `TenantContext`, so
       the next unit of work on a warm worker would have silently queried the previous tenant.
    6. **The platform tenant listing only worked by accident.** It built its payload with
       tenant-scoped relations *outside* the bypass, relying on a stale tenant context; with
       that fixed it threw. The payload is now built inside the bypass.
    7. **No reset or verification email could ever be sent.** Both used Laravel's default
       notifications, which link to routes this API does not define, so requesting a reset threw
       `Route [password.reset] not defined`. Both notifications are now explicit and point the
       reset link at the dashboard.
    8. **The audit redactor missed recovery codes.** TOTP recovery codes are bearer credentials
       that are not named "token" or "secret", so they reached the log. `recovery` and `code` are
       now redacted fragments; a test feeds real secrets through and asserts none survive.
    Two smaller shape bugs: `personal_access_tokens` keyed on a bigint (defect noted above), and
    `audit_logs.resource_id` is a uuid, so recording a bigint session id aborted the transaction
    and turned a successful revocation into a 500 — it is recorded in `after` instead.

Known limitations:
  - No observation-ledger entry is closed. O1–O9 need a controlled session against a real
    WhatsApp account, which this environment does not have; QR login and DELIVERED/READ remain
    disabled by design, exactly as in Phase 2.
  - Roles are **not** a strict privilege ladder, and this is deliberate. `developer` and
    `operator` are a separation of duties: a developer builds integrations and reads logs but
    cannot connect a device or start a campaign; an operator runs devices and campaigns but
    cannot mint API keys. A test asserts each has something the other lacks, so the distinction
    cannot be quietly collapsed later.
  - `owner` does not hold `platform.*` permissions. Platform capability is disjoint from tenant
    capability by design, and a test asserts the two vocabularies do not intersect.
  - RLS does not defend against a compromised application process — nothing at the SQL layer
    can. It defends against application *bugs*: a forgotten `where`, a new model without the
    scope, a hand-written query. Those all still fail closed unless the code explicitly raises
    the bypass.
  - Email delivery is not wired to a real transport in this environment (the `log` mailer is
    used); the notification classes are real and tested, the transport is configuration.

Remaining work:
  None from Phase 3.

Next phase: PHASE 4 — Device management.
```

### PHASE 4 — Device management — **complete** (one exit criterion blocked by environment)

```
PHASE 4 — Device management
Completed features:
  Device CRUD with plan-based limits, pairing-code connection through Laravel → engine,
  disconnect/reconnect, confirmed session reset, connection history, event feed, and the
  observation-ledger passthrough. Four tenant-owned tables, all under row-level security.

  The rule this phase exists to enforce: **the platform never claims a connection state it
  does not know.** A `202` from `connect` means "the engine accepted the instruction", so the
  device moves to `INITIALIZING` — never `CONNECTED`. `CONNECTED` is written only from the
  engine's own report of the documented `connection.update` `open` signal, whether that arrives
  as an event or as a status read. A test asserts that an unreachable engine leaves the device
  exactly where it was, because an unreachable engine is not evidence of anything.

  Session handling keeps three things separate that are easy to conflate:
    disconnect   closes the socket, keeps credentials  -> DISCONNECTED, still AUTHENTICATED
    reset        purges credentials, forces re-pairing -> LOGGED_OUT, auth_state NONE
    delete       removes the record (refused while connected)

  Reset is destructive and is guarded twice: a `device.reset_session` permission and a typed
  `RESET SESSION` confirmation phrase (a boolean `confirm: true` is too easy to send by
  accident). It is audited with the previous auth state, so "who unlinked this number" is
  answerable afterwards.

Implemented files:
  app/Models/{WhatsAppDevice,WhatsAppConnection,WhatsAppDeviceEvent,WhatsAppSession}.php
  app/Support/Devices/DeviceService.php        create/connect/disconnect/reset/refresh, all
                                               status transitions and the audit trail
  app/Support/Engine/EngineClient.php          signed Laravel → engine transport, error mapping
  app/Http/Controllers/Devices/DeviceController.php
  app/Http/Requests/Devices/{Store,Connect,ResetDeviceSession}Request.php
  database/migrations/2026_12_05_020000_create_whatsapp_devices_tables.php
  database/migrations/2026_12_05_020100_enable_device_row_level_security.php
  database/factories/WhatsAppDeviceFactory.php
  tests/Support/FakeEngineClient.php           scriptable engine fake (no module mocking)
  tests/Feature/Devices/{DeviceLifecycleTest,DeviceCredentialScrubbingTest}.php

Database changes:
  whatsapp_devices      status/auth_state CHECK constraints in the database, not only in PHP;
                        partial unique index on (tenant_id, name) WHERE deleted_at IS NULL so a
                        deleted device frees its name; indexes on tenant+status and engine key.
  whatsapp_sessions     the DATABASE.md shape, **empty by design** — see limitations.
  whatsapp_connections  append-only lifecycle log; raw engine status codes kept as numbers so an
                        operator can correlate with the package's own documentation.
  whatsapp_device_events the feed a re-syncing client reads. No foreign key on tenant_id (events
                        must outlive an in-flight tenant deletion to explain a failure) but
                        fully RLS-protected regardless.

API changes:
  GET    /api/v1/devices                          list, filter by status, search name/phone
  POST   /api/v1/devices                          create (plan limit enforced here)
  GET    /api/v1/devices/{public_id}              detail; `?refresh=1` asks the engine
  PATCH  /api/v1/devices/{public_id}              rename / quota / delay
  DELETE /api/v1/devices/{public_id}              refused while connected
  POST   /api/v1/devices/{public_id}/connect      pairing code (QR refused until O1)
  POST   /api/v1/devices/{public_id}/disconnect
  POST   /api/v1/devices/{public_id}/reset-session requires {"confirm": "RESET SESSION"}
  GET    /api/v1/devices/{public_id}/connections
  GET    /api/v1/devices/{public_id}/events
  GET    /api/v1/devices/{public_id}/observations
  Devices bind on `public_id`, never the internal uuid, and resolve inside the tenant scope —
  a device id from another workspace is 404, not 403, so the endpoint cannot be used to confirm
  that an id exists.

Tests executed:
  PHP (PHPUnit)  155 tests, 888 assertions (was 120). New: DeviceLifecycle (35 assertions over
                 30 tests) and DeviceCredentialScrubbing (4).
  Node (Vitest)  97 tests (was 94). New: restart-survival suite.
  Rust (cargo)   36 tests, unchanged and green.
  Guards         adapter-imports, no-gradient, OpenAPI drift, Pint, ESLint, Next builds — all green.
  Live verification (real server on 127.0.0.1:7321, dev database, real HTTP)
    login -> create 201 (status CREATED) -> show 200 (queue_size null) -> rename 200 ->
    reset without the phrase 422 -> connect with the engine genuinely down 503
    DEPENDENCY_UNAVAILABLE and the device still CREATED -> delete 200.
    Cross-tenant: tenant B received 404 on GET, connect and DELETE for tenant A's device, B's
    list was empty, and A's device was untouched afterwards.

Test results:
  All green. 288 automated tests (155 PHP + 97 Node + 36 Rust), 0 failures.
  Four real defects found and fixed during the phase:
    1. **Route-model binding ran before tenant resolution**, so every device route threw
       `No tenant is active` and returned 500. Bindings are substituted before route middleware
       runs, which is the opposite of what the isolation design assumes. Devices now resolve
       explicitly inside the controller, after the tenant is active.
    2. **A restarted engine reported `auth_state: NONE` for a device whose sealed session was
       intact on disk.** `getConnectionStatus` only consulted the in-memory map, so after any
       restart the API would have told every customer to re-pair a perfectly good number. It
       now checks the sealed archive before answering, and still reports `CREATED` — restored
       credentials with no open socket is not a connection.
    3. **`device_id` was not fillable on the event and connection models**, so `create()` silently
       dropped it and the insert failed on the NOT NULL constraint. Caught by a test that wrote an
       event through the model rather than through the service.
    4. **No event was written on a status transition**, only connection-log rows. The event feed —
       the durable half of the realtime requirement, and what a client re-syncs from — would have
       been empty for any device that never showed a QR.
    Two smaller ones: `Blueprint::check()` does not exist in Laravel 13 (constraints are added as
    raw statements so their names are ours), and my own test asserted the wrong post-condition on
    a refused delete (it checked the row was deleted rather than that it survived).

Known limitations:
  - **"Pair a real device" is not met and cannot be met here.** It needs a phone with WhatsApp and
    an authorized session; this environment has neither. Everything up to and including the
    pairing-code request is exercised against a scriptable engine fake and against a genuinely
    down engine; the moment a real code is entered on a real phone is the one step untested. This
    is the same environment constraint that keeps O1–O9 open, and it is recorded rather than
    worked around with a fake.
  - **QR pairing stays disabled** (O1 open). `method: "qr"` is a 422, not a hidden option.
  - **`whatsapp_sessions` is empty by design.** The documented auth store is a single SQLite file
    and the engine seals that file whole. Writing per-key rows would mean re-implementing the
    package's storage contract from its internals, which the project forbids. The table exists for
    a future per-key backend and no code writes to it; the real session state is reported from the
    engine's sealed archive. This is the honest shape, not an oversight.
  - **Realtime transport is Phase 7.** Phase 4 writes the durable event feed (`status.changed`
    rows) that Phase 7 will push over the socket and that a re-syncing client reads after a gap.
    `queue_size`, `current_campaign` and `daily_usage` are `null`, not `0` — those arrive in
    Phases 5–6, and a zero would read as "nothing happening" rather than "not built".
  - Device deletion is soft. A device's audit rows and connection history outlive the row, which
    is the point of an audit trail.

Remaining work:
  None from Phase 4 except the blocked real-device pairing above.

Next phase: PHASE 5 — Messaging engine (single sends).
```

### PHASE 5 — Messaging engine (single sends) — **complete** (delivery evidence blocked by environment)

```
PHASE 5 — Messaging engine (single sends)
Completed features:
  The full single-send path from HTTP intent to a recorded, classified outcome, plus the
  inbound pipeline and the status pipeline that feed it back.

  Send path: POST /api/v1/messages/send-{text,image,video,document,location} validates in a
  fixed order and answers 202 with a QUEUED message — never 200, because the platform has
  observed nothing at that point. The gateway dispatches, the engine is called, and the
  result is classified as one of exactly three things: a definite refusal (FAILED, retryable),
  a documented send (SENT), or an outcome nobody established (UNKNOWN + an open reconciliation
  task). The third is never retried. That distinction is the core of this phase.

  Inbound: engine event -> gateway (signed batch, per-device sequence, deduplicated by
  event_id) -> Laravel internal endpoint -> contact, conversation and message rows. A
  redelivered event is a no-op; a group JID creates a conversation but not a contact.

  Status: forward-only application of message.status events. UNKNOWN is terminal — a late
  SENT for an ambiguous send does not silently declare success, because a human or a later
  observation resolves that, not an event.

  Reconciler: every minute, attempts stuck past their deadline become UNKNOWN with a task.
  This is the correctness backstop — the dispatcher is an optimiser.

Implemented files:
  Migrations (7)   contacts/consent/suppressions + the eligibility view; messages,
                   message_status_history, message_media, reconciliation_tasks,
                   idempotency_records; dispatch_attempts; conversations + notes; RLS for all
                   11 tables; event_id on whatsapp_device_events.
  Models (11)      Contact, ContactConsent, ContactSuppression, Message, MessageStatusHistory,
                   MessageMedia, ReconciliationTask, Conversation, ConversationNote,
                   IdempotencyRecord, DispatchAttempt.
  Support          MessageTypes, MediaInspector, ConsentGate, ConsentService, PhoneNumber,
                   Idempotency, MessageService, MessageStatusWriter, Dispatcher,
                   DispatchReconciler, MediaStore, InboundProcessor, StatusEventApplier.
  HTTP             MessageController (5 send verbs, index, show, retry, capabilities),
                   InternalMessagingController (inbound, status), VerifyInternalSignature.
  Requests         SendTextRequest, SendMediaRequest, SendLocationRequest.
  Rust             crates/gateway/src/messages.rs (dispatch), events.rs (event ingestion),
                   reconcile omitted on purpose — see below.
  Node             src/events/forwarder.ts (bounded per-device batching, clock-seeded
                   sequence, exponential backoff) wired into index.ts and server.ts.
  Ops              app/Console/Commands/ReconcileDispatches.php, routes/console.php schedule,
                   docker-compose scheduler service + the CORE_URL / ENGINE_GATEWAY_* wiring
                   the event path needs.

Database changes:
  messages                  status is a cache of the newest history row; engine_message_id is
                            the join key to engine events; command_id is the structural
                            duplicate-send guard.
  message_status_history    append-only. event_id is text, not uuid: the engine generates its
                            own ids and is not required to use this platform's format. A
                            unique partial index makes a redelivered event a no-op.
  dispatch_attempts         written by the gateway, read here. Partial index on the two open
                            statuses so the reconciler's scan is cheap.
  contact_suppressions      outranks contacts.consent_status, which is only ever written by
                            ConsentService.
  v_campaign_eligible_contacts  one eligibility predicate, security_invoker, shared by the send
                            gate now and the Phase 6 materialiser later.
  message_media             metadata only; bytes live in object storage under a
                            content-addressed key.
  RLS                       every table enabled + forced; cross-tenant reads need an
                            affirmative platform_bypass GUC.

API changes:
  POST /api/v1/messages/send-text         202 QUEUED | 402 quota | 409 consent/device | 422
  POST /api/v1/messages/send-image        202 (multipart) | same refusals
  POST /api/v1/messages/send-video        202 (multipart)
  POST /api/v1/messages/send-document     202 (multipart)
  POST /api/v1/messages/send-location     202
  GET  /api/v1/messages                   tenant-scoped, filterable
  GET  /api/v1/messages/{public_id}       detail + history + attempts + delivery_supported:false
  POST /api/v1/messages/{public_id}/retry retry from FAILED only
  GET  /api/v1/messages/capabilities      what can and cannot be sent, with the reason
  POST /api/internal/v1/messages/inbound  signed; engine -> gateway -> here
  POST /api/internal/v1/messages/status   signed; forward-only application
  Internal routes live outside v1 on purpose: they are not a customer contract, and mixing
  them into the versioned surface would promise them stability the platform does not intend.
  Idempotency-Key is honoured on every send: same key + same body replays the first answer,
  same key + different body is a 409.

Tests executed:
  PHP (PHPUnit)  201 tests, 1063 assertions (was 155). New: SendMessageTest (24),
                 InboundAndStatusTest (13), DispatchReconcilerTest (9).
  Node (Vitest)  106 tests (was 97). New: forwarder (6), config production-gate (3).
  Rust (cargo)   52 tests (was 36). New: events_test (8) — status forwarding, duplicate
                 event_id, stale sequence, inbound forwarding, QR scrubbing, unknown device,
                 mixed-device batch refusal, unsigned batch.
  Guards         adapter-imports (17 files), no-gradient (20 files), Pint, ESLint,
                 clippy -D warnings, OpenAPI drift — all green.

Test results:
  All green. 359 automated tests (201 PHP + 106 Node + 52 Rust), 0 failures.
  Real defects found and fixed during the phase:
    1. **The internal signature middleware hashed mixed-case header names.** `verify()`
       addresses headers by their lowercased form, so every signed request from the gateway
       would have been refused with `missing_headers` — a 401 that looks like a wrong secret.
       Found by the first signed test, which is why the test signs exactly as Rust does rather
       than calling the controller directly.
    2. **`message_status_history.event_id` was declared `uuid`.** Engine event ids are opaque
       strings; the first real one aborted the insert with `invalid input syntax for type
       uuid`, turning an ordinary status event into a 500. It is `text` now.
    3. **`Message` had no `public_id` generator.** Two writers already existed (the API and the
       inbound pipeline) and both relied on the factory; the inbound path hit the NOT NULL
       constraint. Generated in a `creating` hook so a third writer cannot forget.
    4. **`alreadyApplied()` ran outside any tenant context.** `message_status_history` is
       RLS-protected, so the duplicate check saw zero rows and always answered "not applied" —
       a deduplicator that silently never deduplicated. The message is now resolved first and
       the check runs inside its tenant.
    5. **`$device->tenant` / `$message->tenant` were read lazily after the scope closed.**
       `tenants` admits nothing without a tenant or user GUC, so the relation came back null
       and the write was skipped. Both now load the tenant inside the platform scope.
    6. **`Tenant::query()->find()` in the reconciler returned null for the same reason**, so
       the first version of the reconciler silently did nothing — the worst possible failure
       for a correctness backstop. Caught by a test that asserts a task is actually opened.
    7. **Conversation preview tied on second-precision timestamps.** Two messages in the same
       second could leave the earlier one as the preview. Ordered by `(created_at, id)` now,
       and the same fix applied to the status history reader.
    8. **`ON CONFLICT (event_id)` needed the partial index predicate** in the Rust event
       store; without it every batch failed with a constraint error rather than deduplicating.
    9. **The Node forwarder sent camelCase** while the wire contract is snake_case, so every
       forwarded event arrived with no usable `event_id`. Mapping is now explicit.
    Two process notes: `withHeaders()` does not apply to a bare `call()` (only `json()` merges
    default headers), and two new test classes were missing `RefreshDatabase`, which made
    assertions depend on execution order.

Known limitations:
  - **The exit criterion "every documented message type sends" is met against a mocked engine,
    not a real phone.** No authorized WhatsApp session exists in this environment, so O1–O9
    stay open and the same environment constraint as Phases 2 and 4 applies. What is tested is
    the platform's own contract: validation order, refusal classification, persistence, the
    gateway's dispatch and event ingestion, and the inbound/status pipelines.
  - **"Inbound messages appear in the inbox in under 2s" is unmeasured.** The path exists end
    to end and is tested in pieces, but latency needs a real device and a real delivery.
  - **The status ladder stops at SENT.** `delivered_supported` is `false` on every message
    detail response, and `delivered_at`/`read_at` are null — not because nothing was built, but
    because O3/O4 have not confirmed the receipt event shape. A platform that guessed would be
    lying to its customers.
  - **The reconciler is a Laravel command, not a Rust loop.** `messages.status` has one writer
    and that writer lives in this service; a second one in the gateway would eventually
    disagree with it. The gateway still owns the transmission facts in `dispatch_attempts`.
  - **`dispatch_attempts` is migrated from Laravel and written by Rust.** One migration path,
    two writers of different columns — deliberate, and the only place in the platform where
    that is true.
  - Media uploads are validated by magic bytes, declared MIME and a 16 MiB ceiling, but the
    bytes are never inspected for content safety beyond their type. That is Phase 9's job.

Remaining work:
  None from Phase 5 except the environment-blocked real-device verification above.

Next phase: PHASE 6 — Campaign system (the core feature).
```

### PHASE 6 — Campaign system (scheduling core) — **complete** (real-device dispatch blocked by environment)

```
PHASE 6 — Campaign system
Completed features:
  The campaign lifecycle, audience materialisation, personalisation, the per-device
  scheduling rails, and the observable surface a dashboard needs. The scheduling truth is
  persisted: every recipient gets a concrete `device_id`, a `position` and an absolute
  `next_eligible_at`, so "when does this send" is a row rather than a calculation — a
  restart resumes the schedule instead of recomputing a different one.

  Campaign CRUD, duplicate, archive, draft-only delete. Sixteen lifecycle/read routes plus a
  recipient-log CSV export and an internal dispatch endpoint. Audience preview and
  materialisation share one SQL view, so a preview of 1,000 and a run of 987 is not
  representable. Imports (CSV/XLSX) with rejected-row review, a rejections CSV and a
  template. Progress events with a database-assigned monotonic `seq` and a throttled
  broadcast.

Implemented files:
  Migrations: 2026_12_05_040000_create_campaign_tables.php (9 tables + RLS on all 9),
    2026_12_05_040100_enable_campaign_row_level_security.php,
    2026_12_05_040200_create_contact_import_tables.php (contact_imports, contact_tags + RLS),
    2026_12_05_040300_add_seq_to_campaign_events.php (bigserial + indexes)
  Models: Campaign, CampaignDevice, CampaignRun, CampaignRecipient, CampaignRecipientAttempt,
    DeviceQueueState, CampaignSchedule, CampaignEvent (seq), CampaignStatistic, ContactImport,
    ContactTag
  app/Support/Campaigns/: CampaignLifecycle, AudienceResolver, CampaignMaterializer,
    MessageComposer, CampaignEstimator, CampaignDispatchService, CampaignProgress,
    CampaignProgressReporter
  app/Support/Contacts/: ContactImporter
  app/Http/Controllers/Campaigns/CampaignController.php (index, store, show, update, destroy,
    archive, duplicate, preview, start, pause, resume, cancel, recipients, exportRecipients,
    statistics, events)
  app/Http/Controllers/Contacts/: ContactController, ContactImportController
  app/Http/Controllers/Internal/InternalCampaignController.php
  app/Http/Requests/Campaigns/StoreCampaignRequest.php
  routes/api.php: 17 campaign routes, 10 contact/import routes, internal dispatch
  services/rust-gateway/crates/scheduler/src/: delay.rs, gates.rs, claim.rs, lease.rs, main.rs
  tests: CampaignApiTest (24), LifecycleTest (11), MaterializationTest (8),
    CampaignProgressTest (9), ContactImportTest (25)
  composer: phpoffice/phpspreadsheet ^5.12 (XLSX reading; CSV is read as text, not by it)

Database changes:
  New tables: campaigns, campaign_devices, campaign_schedules, campaign_runs,
    campaign_recipients, campaign_recipient_attempts, device_queue_state, campaign_events,
    campaign_statistics, contact_imports, contact_tags
  RLS: ENABLE + FORCE on all eleven, same predicate as Phases 3–5.
  Constraints that carry correctness: UNIQUE (campaign_run_id, phone_e164);
    UNIQUE (campaign_run_id, device_id, position); partial unique
    device_queue_state (device_id) WHERE status IN ('RUNNING','PAUSED','PAUSED_DEVICE',
    'PAUSED_ENGINE') — one live lane per device, enforced by the database rather than a check;
    campaign_events.seq bigserial UNIQUE.
  campaign_recipients.device_id is NOT NULL and a foreign key to whatsapp_devices, so a
    recipient cannot belong to a lane that does not exist.

API changes:
  POST   /api/v1/campaigns                          create
  GET    /api/v1/campaigns                          list
  GET    /api/v1/campaigns/{id}                     detail (definition, devices, latest run)
  PUT    /api/v1/campaigns/{id}                     update
  DELETE /api/v1/campaigns/{id}                     delete (DRAFT only) / archive otherwise
  POST   /api/v1/campaigns/{id}/archive             archive
  POST   /api/v1/campaigns/{id}/duplicate           duplicate as a new DRAFT
  POST   /api/v1/campaigns/{id}/preview             audience count + duration estimate
  POST   /api/v1/campaigns/{id}/start               materialise and start
  POST   /api/v1/campaigns/{id}/pause               pause (PAUSING, in-flight completes)
  POST   /api/v1/campaigns/{id}/resume              resume (GREATEST(next_eligible_at, now))
  POST   /api/v1/campaigns/{id}/cancel              cancel
  GET    /api/v1/campaigns/{id}/recipients          recipient log, filterable + paginated
  GET    /api/v1/campaigns/{id}/recipients/export   recipient log as CSV
  GET    /api/v1/campaigns/{id}/statistics          recomputed statistics
  GET    /api/v1/campaigns/{id}/events              event log, `?after=seq` to resume
  GET    /api/v1/contacts                           contact list with consent state
  GET    /api/v1/contacts/export                    contact list as CSV
  GET    /api/v1/contacts/{id}                      contact detail (consents, tags)
  GET    /api/v1/contacts/imports                   import history
  POST   /api/v1/contacts/imports                   upload + column detection
  POST   /api/v1/contacts/imports/{id}/run          run an import (mapping overridable)
  GET    /api/v1/contacts/imports/{id}              import + rejected rows
  GET    /api/v1/contacts/imports/{id}/rejections   rejections as CSV
  GET    /api/v1/contacts/imports/template          import template CSV
  DELETE /api/v1/contacts/imports/{id}              delete the report, keep the contacts
  POST   /api/internal/v1/campaigns/dispatch        scheduler → platform, replay-safe

Tests executed:
  PHP  278 tests / 1340 assertions  (was 244 / 1210 before Phase 6's last block)
  Node 106 tests
  Rust 82 tests  (scheduler 30: delay 12, gates 13, lease 5 real-Redis CAS; gateway 27;
    shared 27; events 8 — totals include the Phase 1–5 suites)
Test results:
  All green. Two real test defects were found and fixed rather than papered over:
  (1) `LifecycleTest::test_resuming_after_a_long_pause_does_not_produce_a_burst` compared two
  processes' clocks to the millisecond and failed only in the full suite; it now compares
  against the stale instant it wrote. (2) `a_status_event_is_forwarded_to_the_core_not_written_locally`
  used a fixed `event_id`, so a second run against the same database was correctly treated as a
  redelivery and counted zero applied — it now generates one per run. Neither was a flake.
  Pint clean; ESLint clean; `cargo clippy --workspace --all-targets -D warnings` clean;
  adapter-imports guard 17 files; no-gradient guard 20 files.

Known limitations:
  - **No campaign has been dispatched to a real phone.** Same environment constraint as
    Phases 2, 4 and 5: no authorised WhatsApp session exists here, so O1–O9 stay open. The
    scheduler's timing, claiming and refund paths are tested against real Postgres and real
    Redis, and the dispatch endpoint is tested with a faked gateway.
  - **`delivered_supported` stays `false`.** The campaign ladder therefore ends at SENT for
    the same reason a single send's does.
  - **Realtime transport is Phase 7.** `CampaignProgress` broadcasts over the configured
    connection, which is `log` today. The durable half — a `campaign_events` row with a
    database-assigned `seq` — is written regardless, so a client can catch up by reading
    `?after=`; what does not exist yet is a socket.
  - **Group audiences are deliberately unsupported.** `AudienceResolver` accepts
    `all_contacts`, `contacts`, `manual` and `tags`. A group recipient list in Baileys is an
    unverified shape and O-items do not cover it.
  - **XLSX cells lose a leading `+`, by the file format's nature.** A number cell cannot hold
    one; the importer reads the cell's number format so a leading-zero column survives, and
    documents that a phone column must be text for the `+` to round-trip. CSV is read as text
    and has no such gap.
  - **Imports are synchronous.** A 50,000-row file is parsed inside the request. The cap is
    explicit (`MAX_ROWS = 50_000`) so the boundary is a refusal rather than a timeout halfway.
  - **The recipient log CSV is built in memory** (`php://temp`, spilling to disk past 2 MB)
    rather than streamed from a cursor. That is a deliberate trade: streaming from the query
    would execute after the tenant context is torn down and return zero rows.

Remaining work:
  Nothing from Phase 6. Real-device campaign dispatch joins the same blocked list as the rest
  of the delivery evidence.

Next phase: PHASE 7 — Realtime and notifications.
```

---

## 9. Per-phase report format (required)

```
PHASE N — <name>
Completed features:      …
Implemented files:       …
Database changes:        … (migrations, indexes, policies)
API changes:             … (endpoints, contracts)
Tests executed:          … (suites, counts)
Test results:            … (pass/fail, known flakes)
Known limitations:       … (with BAILEYS_LIMITATIONS.md entry ids)
Remaining work:          …
Next phase:              …
```

A phase with an unresolved critical failure is not marked complete.
