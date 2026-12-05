# Elena

Multi-tenant WhatsApp messaging and campaign automation platform.

**Status: Phase 1 of 14 complete — foundation.** Every service boots, connects to
Postgres and Redis, and answers truthful health probes. No domain logic yet; see
`DEVELOPMENT_PLAN.md` §8 for exactly what exists.

---

## Architecture at a glance

```
                    ┌──────────────┐
   browser ────────►│  nginx (edge)│  the only published port
                    └──────┬───────┘
             ┌─────────────┼──────────────┐
             ▼             ▼              ▼
      ┌────────────┐ ┌───────────┐ ┌───────────┐
      │ dashboard  │ │   admin   │ │ Laravel   │
      │ Next.js    │ │ Next.js   │ │ API       │
      └────────────┘ └───────────┘ └─────┬─────┘
                                          │ signed internal calls
                                          ▼
                                   ┌─────────────┐
                                   │rust-gateway │
                                   └──────┬──────┘
                                          │ signed internal calls
                                          ▼
                                  ┌────────────────┐
                                  │whatsapp-engine │
                                  │ (only Baileys) │
                                  └────────────────┘
```

Three independent implementations of the internal HMAC scheme (PHP, Rust, Node)
must agree byte for byte. Each has a test asserting the same published vector, so
a drift fails a suite instead of failing in production.

| Service | Stack | Port (internal) |
|---|---|---|
| `apps/dashboard` | Next.js 16, React 19, Tailwind 4 | 3000 |
| `apps/admin` | Next.js 16, React 19, Tailwind 4 | 3000 |
| `services/laravel-core` | Laravel 13, PHP 8.3 | 9000 / 8000 |
| `services/rust-gateway` | Axum, SQLx, Tokio | 7200 |
| `services/rust-scheduler` | Axum, SQLx, Tokio | 7201 |
| `services/rust-events` | Axum, SQLx, Tokio | 7202 |
| `services/rust-webhooks` | Axum, SQLx, Tokio | 7203 |
| `services/whatsapp-engine` | Fastify 5, Node 22, ESM | 7100 |

---

## Quick start (local toolchain)

Requires PHP 8.3+, Composer, Node 22+, Rust 1.80+, Postgres 16, Redis 7.

```bash
make env          # create .env files from the examples
make install      # npm, composer, cargo dependencies

# Postgres role and databases (once)
psql postgres://postgres@127.0.0.1/postgres <<'SQL'
CREATE ROLE elena LOGIN PASSWORD 'elena_dev_password';
CREATE DATABASE elena OWNER elena;
CREATE DATABASE elena_test OWNER elena;
SQL

make migrate
make test         # Node + PHP + Rust suites
```

## Quick start (Docker)

```bash
cp .env.example .env      # fill in every REQUIRED value
docker compose up -d --build
docker compose ps         # every service should read "healthy"
```

Development stack with hot reload:

```bash
make up
# http://app.localhost:8080     dashboard
# http://api.localhost:8080/api/v1/health
# http://admin.localhost:8080   admin
```

Only the proxy publishes a port in both files. That is asserted in CI, so a
service that quietly starts listening on the host fails the build.

---

## Quality gates

```bash
make test          # every suite
make lint          # every linter
make guard-adapters # only one file may import the WhatsApp package
make guard-gradients # the UI is solid-colour only
make check-contracts # the OpenAPI document matches the code
```

CI runs these plus a migration dry-run against an empty schema.

---

## Non-negotiable rules

These are enforced by tests and CI, not by convention:

1. **One importer.** Only `services/whatsapp-engine/src/adapters/elaina-baileys.adapter.ts`
   may import `@rexxhayanasi/elaina-baileys`. Any other code reference fails the build.
2. **Documented APIs only.** A capability the official documentation does not
   establish returns `UNSUPPORTED_CAPABILITY` with a limitation reference. It is
   never emulated, guessed, or stubbed with a fake success.
3. **No gradients.** `make guard-gradients` fails on any gradient utility or CSS
   gradient function anywhere in the frontend.
4. **Tenant isolation in three layers** — query scope, Postgres RLS, composite
   constraints — with an adversarial test suite.
5. **Ambiguity is `UNKNOWN`, never auto-retried.** A send whose outcome cannot be
   determined produces a reconciliation task, not a duplicate message.
6. **Persisted scheduling truth.** No in-memory timer is authoritative.

---

## Documentation

| File | Contents |
|---|---|
| `PROMPT.md` | The master engineering specification |
| `ARCHITECTURE.md` | Service boundaries, contracts, scheduling semantics (normative) |
| `DATABASE.md` | Full schema, indexes, RLS policies, migration order |
| `DEVELOPMENT_PLAN.md` | The 14-phase plan and the progress log |
| `docs/BAILEYS_API_REFERENCE.md` | The documented WhatsApp surface and its verification status |
| `docs/BAILEYS_LIMITATIONS.md` | Documentation gaps and their safe alternatives |

---

## Legal

Unofficial WhatsApp Web integration. Bulk messaging through unofficial clients is
outside WhatsApp's Terms of Service. The platform surfaces account-health limits
as hard stops rather than working around them.
