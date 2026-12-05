# DATABASE.md

**Project:** Elena — Enterprise WhatsApp API & Automation Platform
**Engine:** PostgreSQL 16+
**Status:** Design baseline (pre-implementation)

---

## 1. Conventions

| Concern | Decision | Rationale |
|---|---|---|
| Primary keys | `uuid` (UUIDv7, time-ordered) | 16 bytes vs 26 for ULID text; sorts by creation time; index-friendly |
| Tenant scoping | `tenant_id uuid NOT NULL` on every tenant-owned table | Enables RLS + composite unique indexes + partition pruning |
| Timestamps | `timestamptz`, UTC, `DEFAULT now()` | No naive timestamps anywhere |
| Soft delete | `deleted_at timestamptz NULL` only where a restore/audit path exists (contacts, templates, campaigns, webhooks, api_keys) | Not used on high-volume append-only tables |
| Enum values | `text` + `CHECK` constraints (or PG native `enum` for stable small sets) | `text`+`CHECK` is easier to extend without `ALTER TYPE` locks |
| Money | `numeric(12,2)` + `currency char(3)` | Never floats |
| JSON payloads | `jsonb` with a documented shape; validated in app layer | Flexible but typed at the boundary |
| Media | **Never** in Postgres. `message_media` holds `bucket`, `object_key`, `mime`, `bytes`, `sha256`, dimensions | Object storage is the blob store |
| IDs exposed to customers | `public_id text UNIQUE` (prefixed, e.g. `msg_01J…`, `cmp_01J…`) where the prompt's API examples imply prefixes | Internal uuid never leaves the platform |
| Naming | snake_case, singular table names in prose, plural in DDL (consistent: plural) | — |

### 1.1 Tenant isolation strategy

Three layers, all required:

1. **Application:** every Eloquent query goes through a global scope injecting `tenant_id` from
   the authenticated principal; every Rust query takes `tenant_id` as a bound parameter from
   the verified internal request context, never from the request body.
2. **Database (RLS):** `ROW LEVEL SECURITY` enabled on all tenant-owned tables with a policy
   `USING (tenant_id = current_setting('elena.tenant_id')::uuid)`. The Laravel connection sets
   `elena.tenant_id` per request/transaction; the Rust connection sets it per operation. A
   `BYPASSRLS` role is used only by migrations and the admin service, and every admin read is
   audit-logged.
3. **Constraints:** composite unique keys always include `tenant_id`
   (e.g. `UNIQUE (tenant_id, phone_e164)`), so cross-tenant duplicates are impossible by
   construction.

Isolation test suite (see `DEVELOPMENT_PLAN.md` Phase 13) attempts cross-tenant reads/writes
through every endpoint and through raw SQL with a forged tenant setting.

---

## 2. Entity Relationship Overview

```
tenants ─┬─< tenant_members >─ users
         ├─< roles >─< role_permissions >─ permissions
         ├─< whatsapp_devices ─┬─< whatsapp_sessions
         │                     ├─< whatsapp_connections
         │                     └─< whatsapp_device_events
         ├─< contacts ─┬─< contact_tags >─ tags
         │             ├─< contact_groups >─ groups
         │             ├─< contact_consents
         │             ├─< contact_suppressions
         │             └─< contact_custom_values
         ├─< message_templates
         ├─< messages ─┬─< message_status_history
         │             └─< message_media
         ├─< conversations ─< conversation_messages
         ├─< campaigns ─┬─< campaign_devices
         │              ├─< campaign_runs ─┬─< campaign_recipients
         │              │                  │      └─< campaign_recipient_attempts
         │              │                  └─< device_queue_state
         │              ├─< campaign_schedules
         │              ├─< campaign_events
         │              └─< campaign_statistics
         ├─< webhooks ─┬─< webhook_events
         │             ├─< webhook_secrets
         │             └─< webhook_deliveries
         ├─< api_keys ─< api_request_logs
         ├─< subscriptions ─< invoices ─< payments
         └─< usage_records
plans (platform) ─< subscriptions
system: audit_logs, notifications, system_settings, failed_jobs,
        personal_access_tokens, idempotency_records, reconciliation_tasks,
        dispatch_attempts, webhook_outbox
```

---

## 3. Core / Tenancy / RBAC

```sql
CREATE TABLE users (
  id                uuid PRIMARY KEY,
  name              text NOT NULL,
  email             citext NOT NULL UNIQUE,
  email_verified_at timestamptz,
  password_hash     text NOT NULL,            -- argon2id
  two_factor_secret text,                     -- encrypted at rest (app-level)
  two_factor_confirmed_at timestamptz,
  status            text NOT NULL DEFAULT 'ACTIVE'
                    CHECK (status IN ('ACTIVE','SUSPENDED','DELETED')),
  last_login_at     timestamptz,
  created_at        timestamptz NOT NULL DEFAULT now(),
  updated_at        timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE tenants (
  id            uuid PRIMARY KEY,
  public_id     text NOT NULL UNIQUE,          -- ten_01J…
  name          text NOT NULL,
  slug          citext NOT NULL UNIQUE,
  status        text NOT NULL DEFAULT 'ACTIVE'
                CHECK (status IN ('ACTIVE','SUSPENDED','DELETED')),
  timezone      text NOT NULL DEFAULT 'UTC',   -- IANA name
  locale        text NOT NULL DEFAULT 'en',
  settings      jsonb NOT NULL DEFAULT '{}',
  suspended_at  timestamptz,
  suspended_reason text,
  created_at    timestamptz NOT NULL DEFAULT now(),
  updated_at    timestamptz NOT NULL DEFAULT now(),
  deleted_at    timestamptz
);

CREATE TABLE tenant_members (
  id         uuid PRIMARY KEY,
  tenant_id  uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  user_id    uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  status     text NOT NULL DEFAULT 'ACTIVE'
             CHECK (status IN ('INVITED','ACTIVE','SUSPENDED','REMOVED')),
  invited_by uuid REFERENCES users(id),
  joined_at  timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, user_id)
);
CREATE INDEX tenant_members_user_idx ON tenant_members (user_id) WHERE status = 'ACTIVE';

-- Roles: platform roles are tenant_id NULL; tenant roles are tenant-scoped.
CREATE TABLE roles (
  id          uuid PRIMARY KEY,
  tenant_id   uuid REFERENCES tenants(id) ON DELETE CASCADE,  -- NULL = platform role
  key         text NOT NULL,          -- super_admin|platform_support|owner|admin|developer|operator|viewer|CUSTOM
  name        text NOT NULL,
  is_system   boolean NOT NULL DEFAULT false,
  created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX roles_scope_key_uq
  ON roles (COALESCE(tenant_id, '00000000-0000-0000-0000-000000000000'::uuid), key);

CREATE TABLE permissions (
  id    uuid PRIMARY KEY,
  key   text NOT NULL UNIQUE,   -- device.create, campaign.start, billing.manage, …
  group_name text NOT NULL,
  description text
);

CREATE TABLE role_permissions (
  role_id       uuid NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
  permission_id uuid NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
  PRIMARY KEY (role_id, permission_id)
);

CREATE TABLE model_has_roles (
  id         uuid PRIMARY KEY,
  tenant_id  uuid REFERENCES tenants(id) ON DELETE CASCADE,
  role_id    uuid NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
  model_type text NOT NULL,          -- App\Models\User | App\Models\TenantMember
  model_id   uuid NOT NULL,
  UNIQUE (tenant_id, role_id, model_type, model_id)
);
CREATE INDEX model_has_roles_model_idx ON model_has_roles (model_type, model_id);

CREATE TABLE model_has_permissions (   -- direct grants, override role defaults
  id            uuid PRIMARY KEY,
  tenant_id     uuid REFERENCES tenants(id) ON DELETE CASCADE,
  permission_id uuid NOT NULL REFERENCES permissions(id) ON DELETE CASCADE,
  model_type    text NOT NULL,
  model_id      uuid NOT NULL,
  granted_by    uuid REFERENCES users(id),
  UNIQUE (tenant_id, permission_id, model_type, model_id)
);
```

Notes:
- The five RBAC tables match the prompt's required list and the `spatie/laravel-permission`
  schema shape, so the package can be used directly rather than hand-rolling authorization.
- `roles.tenant_id IS NULL` distinguishes platform roles (`super_admin`,
  `platform_support`) from tenant roles. A platform role never grants tenant data access
  without an `audit_logs` entry.

---

## 4. WhatsApp Devices & Sessions

```sql
CREATE TABLE whatsapp_devices (
  id                 uuid PRIMARY KEY,
  tenant_id          uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  public_id          text NOT NULL UNIQUE,          -- dev_01J…
  name               text NOT NULL,
  phone_e164         text,                          -- NULL until first successful auth
  engine_device_key  text NOT NULL UNIQUE,          -- opaque key used by the Node engine
  status             text NOT NULL DEFAULT 'CREATED'
                     CHECK (status IN ('CREATED','INITIALIZING','WAITING_FOR_QR',
                                       'WAITING_FOR_PAIRING','CONNECTED','DISCONNECTED',
                                       'RECONNECTING','AUTHENTICATION_FAILED',
                                       'LOGGED_OUT','ERROR')),
  auth_state         text NOT NULL DEFAULT 'NONE'
                     CHECK (auth_state IN ('NONE','PENDING','AUTHENTICATED','EXPIRED','REVOKED')),
  default_delay_ms   integer NOT NULL DEFAULT 15000 CHECK (default_delay_ms >= 0),
  daily_quota        integer NOT NULL DEFAULT 1000 CHECK (daily_quota > 0),
  last_connected_at  timestamptz,
  last_disconnected_at timestamptz,
  last_status_change_at timestamptz NOT NULL DEFAULT now(),
  metadata           jsonb NOT NULL DEFAULT '{}',
  created_at         timestamptz NOT NULL DEFAULT now(),
  updated_at         timestamptz NOT NULL DEFAULT now(),
  deleted_at         timestamptz,
  UNIQUE (tenant_id, name) WHERE deleted_at IS NULL
);
CREATE INDEX devices_tenant_status_idx ON whatsapp_devices (tenant_id, status)
  WHERE deleted_at IS NULL;

-- One row per stored auth-state blob. Ciphertext only.
CREATE TABLE whatsapp_sessions (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  device_id     uuid NOT NULL REFERENCES whatsapp_devices(id) ON DELETE CASCADE,
  key_type      text NOT NULL,        -- creds | pre-key | session | sender-key | app-state…
  key_id        text NOT NULL,
  value_cipher  bytea NOT NULL,       -- AES-256-GCM, key from KMS/env, AAD = device_id||key_type
  key_version   smallint NOT NULL DEFAULT 1,
  created_at    timestamptz NOT NULL DEFAULT now(),
  updated_at    timestamptz NOT NULL DEFAULT now(),
  UNIQUE (device_id, key_type, key_id)
);
CREATE INDEX sessions_device_idx ON whatsapp_sessions (device_id);

-- Immutable log of connection lifecycle transitions.
CREATE TABLE whatsapp_connections (
  id           uuid PRIMARY KEY,
  tenant_id    uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  device_id    uuid NOT NULL REFERENCES whatsapp_devices(id) ON DELETE CASCADE,
  from_status  text,
  to_status    text NOT NULL,
  reason       text,                  -- disconnect code / human reason
  status_code  integer,               -- engine-reported code, when documented
  correlation_id text,
  occurred_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX connections_device_time_idx ON whatsapp_connections (device_id, occurred_at DESC);

CREATE TABLE whatsapp_device_events (
  id          uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL,
  device_id   uuid NOT NULL REFERENCES whatsapp_devices(id) ON DELETE CASCADE,
  event_type  text NOT NULL,          -- qr.updated | status.changed | error | logged_out
  payload     jsonb NOT NULL DEFAULT '{}',   -- QR payload is NEVER stored (see SECURITY)
  occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX device_events_device_time_idx ON whatsapp_device_events (device_id, occurred_at DESC);
```

Session security notes (enforced in code, documented here because the schema depends on it):

- `whatsapp_sessions.value_cipher` is the *only* place credentials live. There is no
  plaintext column, no plaintext file on disk, and no plaintext in logs.
- QR payloads are streamed to the browser and to Redis with a ≤90s TTL. They are **not**
  written to `whatsapp_device_events.payload`; only `qr.updated` with
  `{ "expires_in_s": 60 }` is stored.
- `engine_device_key` is the engine-side handle; it is not a credential and grants nothing
  without internal HMAC auth.

---

## 5. Contacts, Tags, Groups, Consent

```sql
CREATE TABLE contacts (
  id             uuid PRIMARY KEY,
  tenant_id      uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  phone_e164     text NOT NULL,
  name           text,
  first_name     text,
  company        text,
  email          citext,
  attributes     jsonb NOT NULL DEFAULT '{}',    -- custom fields
  consent_status text NOT NULL DEFAULT 'UNKNOWN'
                 CHECK (consent_status IN ('UNKNOWN','OPTED_IN','OPTED_OUT')),
  source         text,                            -- import | api | manual | inbound
  last_interaction_at timestamptz,
  created_at     timestamptz NOT NULL DEFAULT now(),
  updated_at     timestamptz NOT NULL DEFAULT now(),
  deleted_at     timestamptz
);
CREATE UNIQUE INDEX contacts_tenant_phone_uq ON contacts (tenant_id, phone_e164)
  WHERE deleted_at IS NULL;
CREATE INDEX contacts_tenant_created_idx ON contacts (tenant_id, created_at DESC);
CREATE INDEX contacts_attributes_gin ON contacts USING gin (attributes jsonb_path_ops);

CREATE TABLE contact_tags (
  id         uuid PRIMARY KEY,
  tenant_id  uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  name       text NOT NULL,
  color      text,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, name)
);

CREATE TABLE contact_tag_links (
  contact_id uuid NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
  tag_id     uuid NOT NULL REFERENCES contact_tags(id) ON DELETE CASCADE,
  tenant_id  uuid NOT NULL,
  PRIMARY KEY (contact_id, tag_id)
);
CREATE INDEX contact_tag_links_tag_idx ON contact_tag_links (tenant_id, tag_id);

CREATE TABLE contact_groups (
  id         uuid PRIMARY KEY,
  tenant_id  uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  name       text NOT NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, name)
);

CREATE TABLE contact_group_members (
  group_id   uuid NOT NULL REFERENCES contact_groups(id) ON DELETE CASCADE,
  contact_id uuid NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
  tenant_id  uuid NOT NULL,
  PRIMARY KEY (group_id, contact_id)
);

CREATE TABLE contact_segments (        -- saved dynamic audience definition
  id         uuid PRIMARY KEY,
  tenant_id  uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  name       text NOT NULL,
  definition jsonb NOT NULL,           -- {all:[{field,op,value}], any:[…]}
  last_count integer,
  last_evaluated_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, name)
);

CREATE TABLE contact_consents (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL,
  contact_id    uuid NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
  status        text NOT NULL CHECK (status IN ('OPTED_IN','OPTED_OUT')),
  source        text NOT NULL,          -- web_form | import | inbound_keyword | api | admin
  evidence      jsonb NOT NULL DEFAULT '{}',  -- form url, ip hash, import batch id, message id
  occurred_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX consents_contact_time_idx ON contact_consents (contact_id, occurred_at DESC);

CREATE TABLE contact_suppressions (    -- hard block list; overrides everything
  id         uuid PRIMARY KEY,
  tenant_id  uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  phone_e164 text NOT NULL,
  reason     text NOT NULL,             -- opted_out | bounced | manual | complaint
  source     text,
  created_at timestamptz NOT NULL DEFAULT now(),
  expires_at timestamptz,
  UNIQUE (tenant_id, phone_e164)
);
```

Audience-eligibility rule (implemented as one SQL view + one PHP scope, used by *both* the
preview count and the materializer, so they can never disagree):

```sql
CREATE VIEW v_campaign_eligible_contacts AS
SELECT c.*
  FROM contacts c
 WHERE c.deleted_at IS NULL
   AND c.consent_status <> 'OPTED_OUT'
   AND NOT EXISTS (
     SELECT 1 FROM contact_suppressions s
      WHERE s.tenant_id = c.tenant_id
        AND s.phone_e164 = c.phone_e164
        AND (s.expires_at IS NULL OR s.expires_at > now())
   );
```

---

## 6. Messages & Media

```sql
CREATE TABLE messages (
  id              uuid PRIMARY KEY,
  tenant_id       uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  public_id       text NOT NULL UNIQUE,          -- msg_01J…
  device_id       uuid REFERENCES whatsapp_devices(id) ON DELETE SET NULL,
  contact_id      uuid REFERENCES contacts(id) ON DELETE SET NULL,
  conversation_id uuid,
  campaign_id     uuid,
  campaign_recipient_id uuid,
  direction       text NOT NULL CHECK (direction IN ('OUT','IN')),
  channel         text NOT NULL DEFAULT 'whatsapp',
  type            text NOT NULL,                 -- text|image|video|audio|document|sticker|location|contact|interactive|list|template|reaction|…
  status          text NOT NULL DEFAULT 'QUEUED'
                  CHECK (status IN ('QUEUED','PROCESSING','SENT','DELIVERED','READ',
                                    'FAILED','SKIPPED','CANCELLED','UNKNOWN')),
  to_jid          text,
  from_jid        text,
  engine_message_id text,                        -- WhatsApp message id when known
  body_text       text,
  payload         jsonb NOT NULL DEFAULT '{}',   -- normalized content (no blobs)
  error_code      text,
  error_message   text,
  queued_at       timestamptz NOT NULL DEFAULT now(),
  sent_at         timestamptz,
  delivered_at    timestamptz,
  read_at         timestamptz,
  failed_at       timestamptz,
  correlation_id  text,
  created_at      timestamptz NOT NULL DEFAULT now(),
  updated_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX messages_tenant_created_idx ON messages (tenant_id, created_at DESC);
CREATE INDEX messages_tenant_status_idx  ON messages (tenant_id, status);
CREATE INDEX messages_device_created_idx ON messages (device_id, created_at DESC);
CREATE UNIQUE INDEX messages_engine_id_uq ON messages (device_id, engine_message_id)
  WHERE engine_message_id IS NOT NULL;

-- Status transitions are append-only. messages.status is a derived cache of the latest row.
CREATE TABLE message_status_history (
  id          uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL,
  message_id  uuid NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
  status      text NOT NULL,
  source      text NOT NULL,          -- engine_event | reconciler | operator | system
  event_id    uuid,                   -- idempotency key from the engine event
  detail      jsonb NOT NULL DEFAULT '{}',
  occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX status_history_event_uq ON message_status_history (event_id)
  WHERE event_id IS NOT NULL;
CREATE INDEX status_history_message_idx ON message_status_history (message_id, occurred_at);

CREATE TABLE message_media (
  id          uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL,
  message_id  uuid NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
  bucket      text NOT NULL,
  object_key  text NOT NULL,
  mime        text NOT NULL,
  bytes       bigint NOT NULL,
  sha256      bytea NOT NULL,
  width       integer,
  height      integer,
  duration_ms integer,
  caption     text,
  created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX message_media_message_idx ON message_media (message_id);
```

`messages` is the first candidate for monthly range partitioning once volume justifies it
(see §13). The unique index on `(device_id, engine_message_id)` is the guard against
double-inserting an event-driven message row.

---

## 7. Conversations & Inbox

```sql
CREATE TABLE conversations (
  id             uuid PRIMARY KEY,
  tenant_id      uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  device_id      uuid NOT NULL REFERENCES whatsapp_devices(id) ON DELETE CASCADE,
  contact_id     uuid REFERENCES contacts(id) ON DELETE SET NULL,
  remote_jid     text NOT NULL,
  status         text NOT NULL DEFAULT 'OPEN'
                 CHECK (status IN ('OPEN','PENDING','RESOLVED')),
  assigned_to    uuid REFERENCES users(id) ON DELETE SET NULL,
  assigned_team  uuid,
  unread_count   integer NOT NULL DEFAULT 0,
  last_message_at timestamptz,
  last_message_preview text,
  created_at     timestamptz NOT NULL DEFAULT now(),
  updated_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, device_id, remote_jid)
);
CREATE INDEX conversations_tenant_status_idx ON conversations (tenant_id, status, last_message_at DESC);
CREATE INDEX conversations_assignee_idx ON conversations (tenant_id, assigned_to)
  WHERE status <> 'RESOLVED';

CREATE TABLE conversation_notes (
  id              uuid PRIMARY KEY,
  tenant_id       uuid NOT NULL,
  conversation_id uuid NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
  author_id       uuid NOT NULL REFERENCES users(id),
  body            text NOT NULL,
  created_at      timestamptz NOT NULL DEFAULT now()
);
```

---

## 8. Templates

```sql
CREATE TABLE message_templates (
  id          uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  name        text NOT NULL,
  category    text,
  kind        text NOT NULL DEFAULT 'INTERNAL'
              CHECK (kind IN ('INTERNAL')),   -- see note
  type        text NOT NULL,                  -- text|image|interactive|…
  body        jsonb NOT NULL,                 -- content + variables
  variables   text[] NOT NULL DEFAULT '{}',
  version     integer NOT NULL DEFAULT 1,
  usage_count bigint NOT NULL DEFAULT 0,
  created_by  uuid REFERENCES users(id),
  created_at  timestamptz NOT NULL DEFAULT now(),
  updated_at  timestamptz NOT NULL DEFAULT now(),
  deleted_at  timestamptz,
  UNIQUE (tenant_id, name, version)
);

CREATE TABLE message_template_revisions (
  id          uuid PRIMARY KEY,
  template_id uuid NOT NULL REFERENCES message_templates(id) ON DELETE CASCADE,
  tenant_id   uuid NOT NULL,
  version     integer NOT NULL,
  body        jsonb NOT NULL,
  created_by  uuid REFERENCES users(id),
  created_at  timestamptz NOT NULL DEFAULT now()
);
```

**Note on `kind`:** the only allowed value is `INTERNAL`. These are reusable application-side
templates for this platform's own composer. The schema deliberately has no
`whatsapp_business_template` kind and no approval-status column, because the installed engine
is a WhatsApp Web multi-device client and cannot submit or verify official WhatsApp Business
Platform templates. The UI labels these "Reusable templates" and states they are not
platform-approved templates. If official template support is ever added, it arrives as a new
`kind` plus a new table, not by overloading this one.

---

## 9. Campaigns — the scheduling core

```sql
CREATE TABLE campaigns (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  public_id     text NOT NULL UNIQUE,          -- cmp_01J…
  name          text NOT NULL,
  description   text,
  tags          text[] NOT NULL DEFAULT '{}',
  category      text,
  status        text NOT NULL DEFAULT 'DRAFT'
                CHECK (status IN ('DRAFT','SCHEDULED','PREPARING','QUEUED','RUNNING',
                                  'PAUSING','PAUSED','COMPLETED','CANCELLED','FAILED')),
  message_type  text NOT NULL,
  message_body  jsonb NOT NULL,                -- template snapshot at run creation
  audience_def  jsonb NOT NULL,                -- segment/group/manual/import reference
  exclusion_def jsonb NOT NULL DEFAULT '{}',
  max_attempts  smallint NOT NULL DEFAULT 3 CHECK (max_attempts BETWEEN 1 AND 10),
  expires_at    timestamptz,                   -- campaign expiration
  archived_at   timestamptz,
  created_by    uuid REFERENCES users(id),
  created_at    timestamptz NOT NULL DEFAULT now(),
  updated_at    timestamptz NOT NULL DEFAULT now(),
  deleted_at    timestamptz
);
CREATE INDEX campaigns_tenant_status_idx ON campaigns (tenant_id, status, created_at DESC);

-- Per-device configuration for a campaign. THIS is where delay lives.
CREATE TABLE campaign_devices (
  id               uuid PRIMARY KEY,
  tenant_id        uuid NOT NULL,
  campaign_id      uuid NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
  device_id        uuid NOT NULL REFERENCES whatsapp_devices(id) ON DELETE CASCADE,
  delay_mode       text NOT NULL DEFAULT 'FIXED' CHECK (delay_mode IN ('FIXED','RANGE')),
  delay_min_ms     integer NOT NULL CHECK (delay_min_ms >= 0),
  delay_max_ms     integer NOT NULL CHECK (delay_max_ms >= delay_min_ms),
  delay_default_ms integer NOT NULL CHECK (delay_default_ms >= 0),
  concurrency      smallint NOT NULL DEFAULT 1 CHECK (concurrency BETWEEN 1 AND 10),
  daily_quota      integer NOT NULL CHECK (daily_quota > 0),
  quiet_hours      jsonb NOT NULL DEFAULT '[]',   -- [{days,from,to,tz}]
  recipient_count  integer NOT NULL DEFAULT 0,
  created_at       timestamptz NOT NULL DEFAULT now(),
  UNIQUE (campaign_id, device_id),
  CHECK (delay_mode <> 'FIXED' OR delay_min_ms = delay_max_ms)
);
```

```sql
-- One row per execution of a campaign. All scheduling state is scoped to a run.
CREATE TABLE campaign_runs (
  id              uuid PRIMARY KEY,
  tenant_id       uuid NOT NULL,
  campaign_id     uuid NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
  run_number      integer NOT NULL,
  status          text NOT NULL DEFAULT 'PREPARING'
                  CHECK (status IN ('PREPARING','QUEUED','RUNNING','PAUSING','PAUSED',
                                    'COMPLETED','CANCELLED','FAILED')),
  scheduled_start_at timestamptz,
  started_at      timestamptz,
  paused_at       timestamptz,
  resumed_at      timestamptz,
  completed_at    timestamptz,
  cancelled_at    timestamptz,
  estimated_end_at timestamptz,             -- advisory only
  total_recipients integer NOT NULL DEFAULT 0,
  eligible_recipients integer NOT NULL DEFAULT 0,
  correlation_id  text NOT NULL,
  created_at      timestamptz NOT NULL DEFAULT now(),
  UNIQUE (campaign_id, run_number)
);
CREATE INDEX runs_status_idx ON campaign_runs (status) WHERE status IN ('QUEUED','RUNNING','PAUSED');
```

```sql
-- The unit of delivery. device_id is fixed at materialization: exactly one lane per recipient.
CREATE TABLE campaign_recipients (
  id                uuid PRIMARY KEY,
  tenant_id         uuid NOT NULL,
  campaign_run_id   uuid NOT NULL REFERENCES campaign_runs(id) ON DELETE CASCADE,
  campaign_id       uuid NOT NULL,
  contact_id        uuid REFERENCES contacts(id) ON DELETE SET NULL,
  device_id         uuid NOT NULL REFERENCES whatsapp_devices(id),
  phone_e164        text NOT NULL,
  position          integer NOT NULL,            -- deterministic order within the lane
  status            text NOT NULL DEFAULT 'QUEUED'
                    CHECK (status IN ('QUEUED','PROCESSING','RETRY_READY','SENT',
                                      'DELIVERED','READ','FAILED','SKIPPED','CANCELLED',
                                      'UNKNOWN')),
  attempt_count     smallint NOT NULL DEFAULT 0,
  max_attempts      smallint NOT NULL DEFAULT 3,
  claim_token       uuid,
  claimed_at        timestamptz,
  retry_ready_at    timestamptz,
  last_attempt_at   timestamptz,
  completed_at      timestamptz,
  sent_at           timestamptz,
  delivered_at      timestamptz,
  read_at           timestamptz,
  failure_class     text,          -- PRE_TRANSMISSION|TRANSMISSION_REJECTED|
                                   -- TRANSMISSION_FAILED|AMBIGUOUS|PERMANENT
  failure_reason    text,
  provider_message_id text,
  message_id        uuid REFERENCES messages(id) ON DELETE SET NULL,
  rendered_body     jsonb,          -- resolved personalization snapshot
  created_at        timestamptz NOT NULL DEFAULT now(),
  updated_at        timestamptz NOT NULL DEFAULT now(),
  UNIQUE (campaign_run_id, phone_e164),          -- no duplicate recipients in a run
  UNIQUE (campaign_run_id, device_id, position)  -- stable lane order
);
CREATE INDEX recipients_claim_idx
  ON campaign_recipients (campaign_run_id, device_id, status, position)
  WHERE status IN ('QUEUED','RETRY_READY');
CREATE INDEX recipients_status_idx
  ON campaign_recipients (campaign_run_id, status);
```

```sql
-- Rust-owned operational table: one row per transmission attempt.
CREATE TABLE campaign_recipient_attempts (
  id                 uuid PRIMARY KEY,
  tenant_id          uuid NOT NULL,
  campaign_run_id    uuid NOT NULL,
  campaign_recipient_id uuid NOT NULL REFERENCES campaign_recipients(id) ON DELETE CASCADE,
  device_id          uuid NOT NULL,
  attempt_number     smallint NOT NULL,
  status             text NOT NULL DEFAULT 'DISPATCHING'
                     CHECK (status IN ('DISPATCHING','DISPATCHED','COMPLETED',
                                       'FAILED','UNKNOWN','CANCELLED')),
  interval_applied_ms integer NOT NULL,          -- delay that preceded this attempt
  dispatch_at        timestamptz NOT NULL,       -- planned dispatch instant
  dispatched_at      timestamptz,
  completed_at       timestamptz,
  duration_ms        integer,                    -- measured with a monotonic clock
  engine_message_id  text,
  failure_class      text,
  error_code         text,
  error_message      text,
  correlation_id     text NOT NULL,
  created_at         timestamptz NOT NULL DEFAULT now(),
  UNIQUE (campaign_recipient_id, attempt_number)   -- duplicate dispatch impossible
);
CREATE INDEX attempts_run_device_idx
  ON campaign_recipient_attempts (campaign_run_id, device_id, created_at DESC);
CREATE INDEX attempts_open_idx
  ON campaign_recipient_attempts (status, dispatch_at)
  WHERE status IN ('DISPATCHING','DISPATCHED');
```

```sql
-- Rust-owned operational table: the persisted scheduling truth for one lane.
CREATE TABLE device_queue_state (
  id                     uuid PRIMARY KEY,
  tenant_id              uuid NOT NULL,
  campaign_run_id        uuid NOT NULL REFERENCES campaign_runs(id) ON DELETE CASCADE,
  device_id              uuid NOT NULL REFERENCES whatsapp_devices(id) ON DELETE CASCADE,
  status                 text NOT NULL DEFAULT 'QUEUED'
                         CHECK (status IN ('QUEUED','RUNNING','PAUSED','PAUSED_DEVICE',
                                           'PAUSED_ENGINE','COMPLETED','CANCELLED')),
  cursor_recipient_id    uuid,
  last_completed_at      timestamptz,            -- anchor for the next delay
  next_eligible_at       timestamptz NOT NULL DEFAULT now(),
  inflight_count         smallint NOT NULL DEFAULT 0,
  attempts_today         integer NOT NULL DEFAULT 0,
  quota_day              date,                   -- device-local day the counter belongs to
  last_dispatch_at       timestamptz,
  current_recipient_id   uuid,                   -- for the UI "current recipient" view
  lease_owner            text,
  lease_expires_at       timestamptz,
  created_at             timestamptz NOT NULL DEFAULT now(),
  updated_at             timestamptz NOT NULL DEFAULT now(),
  UNIQUE (campaign_run_id, device_id)
);
CREATE INDEX lane_due_idx
  ON device_queue_state (next_eligible_at)
  WHERE status = 'RUNNING';
-- Only one active lane per device across all campaigns:
CREATE UNIQUE INDEX lane_one_active_per_device_uq
  ON device_queue_state (device_id)
  WHERE status IN ('RUNNING','PAUSED','PAUSED_DEVICE','PAUSED_ENGINE');
```

The `lane_one_active_per_device_uq` index is the structural guarantee behind
ARCHITECTURE.md §6.4: a device can never be simultaneously driven by two campaign lanes.

```sql
CREATE TABLE campaign_schedules (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL,
  campaign_id   uuid NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
  mode          text NOT NULL CHECK (mode IN ('IMMEDIATE','SCHEDULED')),
  start_at      timestamptz,
  timezone      text NOT NULL,
  quiet_hours   jsonb NOT NULL DEFAULT '[]',
  allowed_windows jsonb NOT NULL DEFAULT '[]',
  expires_at    timestamptz,
  created_at    timestamptz NOT NULL DEFAULT now(),
  CHECK (mode <> 'SCHEDULED' OR start_at IS NOT NULL)
);

CREATE TABLE campaign_events (
  id           uuid PRIMARY KEY,
  tenant_id    uuid NOT NULL,
  campaign_id  uuid NOT NULL REFERENCES campaigns(id) ON DELETE CASCADE,
  campaign_run_id uuid,
  event_type   text NOT NULL,   -- started|paused|resumed|cancelled|completed|failed|
                                -- recipient.sent|recipient.failed|progress
  actor_type   text NOT NULL DEFAULT 'system' CHECK (actor_type IN ('user','system','api')),
  actor_id     uuid,
  payload      jsonb NOT NULL DEFAULT '{}',
  occurred_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX campaign_events_campaign_time_idx ON campaign_events (campaign_id, occurred_at DESC);

-- Derived aggregate. Recomputable from campaign_recipients at any time.
CREATE TABLE campaign_statistics (
  campaign_run_id   uuid PRIMARY KEY REFERENCES campaign_runs(id) ON DELETE CASCADE,
  tenant_id         uuid NOT NULL,
  total             integer NOT NULL DEFAULT 0,
  eligible          integer NOT NULL DEFAULT 0,
  queued            integer NOT NULL DEFAULT 0,
  processing        integer NOT NULL DEFAULT 0,
  attempted         integer NOT NULL DEFAULT 0,
  sent              integer NOT NULL DEFAULT 0,
  delivered         integer NOT NULL DEFAULT 0,
  read              integer NOT NULL DEFAULT 0,
  failed            integer NOT NULL DEFAULT 0,
  skipped           integer NOT NULL DEFAULT 0,
  cancelled         integer NOT NULL DEFAULT 0,
  unknown           integer NOT NULL DEFAULT 0,
  remaining         integer NOT NULL DEFAULT 0,
  avg_processing_ms integer,
  computed_at       timestamptz NOT NULL DEFAULT now()
);
```

`campaign_statistics` is a **cache of a `GROUP BY` over `campaign_recipients`**, refreshed by
the Rust reconciler. Nothing increments it blindly; if it ever disagrees with the base table,
the base table wins and the cache is recomputed. This is what makes realtime progress
trustworthy.

---

## 10. API Keys, Rate Limits, Idempotency

```sql
CREATE TABLE api_keys (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  public_id     text NOT NULL UNIQUE,       -- key_01J…  (safe to display)
  name          text NOT NULL,
  prefix        text NOT NULL,              -- first 8 chars of the secret, for identification
  secret_hash   bytea NOT NULL,             -- SHA-256 of the full secret (high-entropy token)
  permissions   text[] NOT NULL DEFAULT '{}',
  ip_allowlist  inet[] NOT NULL DEFAULT '{}',
  rate_limit_per_min integer,
  expires_at    timestamptz,
  last_used_at  timestamptz,
  revoked_at    timestamptz,
  rotated_from  uuid REFERENCES api_keys(id),
  created_by    uuid REFERENCES users(id),
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX api_keys_tenant_idx ON api_keys (tenant_id) WHERE revoked_at IS NULL;
```

API secrets are 40+ bytes of CSPRNG output, so a plain SHA-256 is appropriate and lets lookup
be a single indexed comparison. (A password hash would make per-request verification
prohibitively slow.) The raw secret is returned exactly once, at creation/rotation.

```sql
CREATE TABLE api_request_logs (
  id            uuid PRIMARY KEY,
  tenant_id     uuid REFERENCES tenants(id) ON DELETE SET NULL,
  api_key_id    uuid REFERENCES api_keys(id) ON DELETE SET NULL,
  request_id    text NOT NULL,
  method        text NOT NULL,
  path          text NOT NULL,
  status_code   smallint NOT NULL,
  latency_ms    integer NOT NULL,
  ip            inet,
  user_agent    text,
  error_code    text,
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX api_logs_tenant_time_idx ON api_request_logs (tenant_id, created_at DESC);
-- Partition by month when volume requires (§13).

CREATE TABLE api_rate_limits (           -- durable mirror of Redis counters, for audit
  id           uuid PRIMARY KEY,
  tenant_id    uuid NOT NULL,
  scope        text NOT NULL,            -- tenant | api_key | endpoint
  scope_id     text NOT NULL,
  window_start timestamptz NOT NULL,
  counter      integer NOT NULL,
  limit_value  integer NOT NULL,
  UNIQUE (scope, scope_id, window_start)
);

CREATE TABLE idempotency_records (
  id             uuid PRIMARY KEY,
  tenant_id      uuid REFERENCES tenants(id) ON DELETE CASCADE,
  idempotency_key text NOT NULL,
  endpoint       text NOT NULL,
  request_hash   bytea NOT NULL,
  response_status smallint,
  response_body  jsonb,
  resource_type  text,
  resource_id    uuid,
  expires_at     timestamptz NOT NULL,
  created_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, endpoint, idempotency_key)
);
CREATE INDEX idem_expiry_idx ON idempotency_records (expires_at);
```

---

## 11. Webhooks

```sql
CREATE TABLE webhooks (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  public_id     text NOT NULL UNIQUE,
  url           text NOT NULL,
  description   text,
  events        text[] NOT NULL,            -- message.received, campaign.completed, …
  active        boolean NOT NULL DEFAULT true,
  timeout_ms    integer NOT NULL DEFAULT 10000,
  max_attempts  smallint NOT NULL DEFAULT 8,
  api_version   text NOT NULL DEFAULT 'v1',
  created_by    uuid REFERENCES users(id),
  created_at    timestamptz NOT NULL DEFAULT now(),
  updated_at    timestamptz NOT NULL DEFAULT now(),
  deleted_at    timestamptz,
  CHECK (url ~ '^https://')
);

CREATE TABLE webhook_secrets (
  id          uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL,
  webhook_id  uuid NOT NULL REFERENCES webhooks(id) ON DELETE CASCADE,
  secret_cipher bytea NOT NULL,             -- encrypted; HMAC-SHA256 signing key
  version     smallint NOT NULL DEFAULT 1,
  active      boolean NOT NULL DEFAULT true,
  created_at  timestamptz NOT NULL DEFAULT now(),
  UNIQUE (webhook_id, version)
);

CREATE TABLE webhook_events (
  id            uuid PRIMARY KEY,           -- also the X-Webhook-ID
  tenant_id     uuid NOT NULL,
  event_type    text NOT NULL,
  resource_type text NOT NULL,
  resource_id   uuid,
  payload       jsonb NOT NULL,
  occurred_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX webhook_events_tenant_time_idx ON webhook_events (tenant_id, occurred_at DESC);

-- Transactional outbox: written in the same transaction as the state change.
CREATE TABLE webhook_outbox (
  id            uuid PRIMARY KEY,
  tenant_id     uuid NOT NULL,
  webhook_event_id uuid NOT NULL REFERENCES webhook_events(id) ON DELETE CASCADE,
  webhook_id    uuid NOT NULL REFERENCES webhooks(id) ON DELETE CASCADE,
  status        text NOT NULL DEFAULT 'PENDING'
                CHECK (status IN ('PENDING','INFLIGHT','DELIVERED','FAILED','DEAD')),
  available_at  timestamptz NOT NULL DEFAULT now(),
  attempt       smallint NOT NULL DEFAULT 0,
  created_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX outbox_due_idx ON webhook_outbox (available_at)
  WHERE status IN ('PENDING','INFLIGHT');

CREATE TABLE webhook_deliveries (
  id              uuid PRIMARY KEY,
  tenant_id       uuid NOT NULL,
  webhook_id      uuid NOT NULL REFERENCES webhooks(id) ON DELETE CASCADE,
  webhook_event_id uuid NOT NULL,
  delivery_id     text NOT NULL,            -- X-Webhook-ID actually sent
  attempt         smallint NOT NULL,
  request_headers jsonb NOT NULL DEFAULT '{}',   -- redacted
  response_status smallint,
  response_body_excerpt text,               -- first 2 KB
  latency_ms      integer,
  error           text,
  next_attempt_at timestamptz,
  status          text NOT NULL CHECK (status IN ('DELIVERED','FAILED','DEAD')),
  created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX deliveries_webhook_time_idx ON webhook_deliveries (webhook_id, created_at DESC);
CREATE INDEX deliveries_dead_idx ON webhook_deliveries (tenant_id) WHERE status = 'DEAD';
```

---

## 12. Billing, Usage, System

```sql
CREATE TABLE plans (
  id             uuid PRIMARY KEY,
  key            text NOT NULL UNIQUE,      -- free|starter|professional|business|enterprise
  name           text NOT NULL,
  price_monthly  numeric(12,2) NOT NULL DEFAULT 0,
  price_annual   numeric(12,2) NOT NULL DEFAULT 0,
  currency       char(3) NOT NULL DEFAULT 'USD',
  limits         jsonb NOT NULL,            -- devices, api_rpm, messages_month, campaigns,
                                            -- team_members, webhooks, storage_bytes
  features       jsonb NOT NULL DEFAULT '{}',
  is_public      boolean NOT NULL DEFAULT true,
  created_at     timestamptz NOT NULL DEFAULT now(),
  updated_at     timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE subscriptions (
  id                uuid PRIMARY KEY,
  tenant_id         uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  plan_id           uuid NOT NULL REFERENCES plans(id),
  status            text NOT NULL
                    CHECK (status IN ('TRIALING','ACTIVE','PAST_DUE','CANCELED','EXPIRED')),
  interval          text NOT NULL CHECK (interval IN ('MONTHLY','ANNUAL')),
  current_period_start timestamptz NOT NULL,
  current_period_end   timestamptz NOT NULL,
  cancel_at_period_end boolean NOT NULL DEFAULT false,
  provider          text,                   -- stripe|paddle|manual
  provider_ref      text,
  created_at        timestamptz NOT NULL DEFAULT now(),
  updated_at        timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX subscriptions_one_active_uq
  ON subscriptions (tenant_id) WHERE status IN ('TRIALING','ACTIVE','PAST_DUE');

CREATE TABLE invoices (
  id              uuid PRIMARY KEY,
  tenant_id       uuid NOT NULL,
  subscription_id uuid REFERENCES subscriptions(id) ON DELETE SET NULL,
  number          text NOT NULL UNIQUE,
  status          text NOT NULL CHECK (status IN ('DRAFT','OPEN','PAID','VOID','UNCOLLECTIBLE')),
  subtotal        numeric(12,2) NOT NULL,
  tax             numeric(12,2) NOT NULL DEFAULT 0,
  total           numeric(12,2) NOT NULL,
  currency        char(3) NOT NULL,
  period_start    timestamptz NOT NULL,
  period_end      timestamptz NOT NULL,
  due_at          timestamptz,
  paid_at         timestamptz,
  provider_invoice_id text,
  created_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE payments (
  id             uuid PRIMARY KEY,
  tenant_id      uuid NOT NULL,
  invoice_id     uuid REFERENCES invoices(id) ON DELETE SET NULL,
  amount         numeric(12,2) NOT NULL,
  currency       char(3) NOT NULL,
  status         text NOT NULL CHECK (status IN ('PENDING','SUCCEEDED','FAILED','REFUNDED')),
  provider       text NOT NULL,
  provider_ref   text,
  provider_payload jsonb NOT NULL DEFAULT '{}',   -- raw webhook, for reconciliation
  created_at     timestamptz NOT NULL DEFAULT now(),
  UNIQUE (provider, provider_ref)
);
```

`payments.status = 'SUCCEEDED'` is only ever written from a verified provider webhook or an
explicit admin action. There is no code path that fabricates a successful payment.

```sql
CREATE TABLE usage_records (
  id          uuid PRIMARY KEY,
  tenant_id   uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
  metric      text NOT NULL,     -- messages_sent|api_requests|storage_bytes|devices_active
  quantity    bigint NOT NULL,
  period_start timestamptz NOT NULL,
  period_end  timestamptz NOT NULL,
  recorded_at timestamptz NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, metric, period_start)
);

CREATE TABLE audit_logs (
  id          uuid PRIMARY KEY,
  tenant_id   uuid REFERENCES tenants(id) ON DELETE SET NULL,
  actor_type  text NOT NULL CHECK (actor_type IN ('user','api_key','system','platform_admin')),
  actor_id    uuid,
  action      text NOT NULL,          -- campaign.start, device.reset_session, api_key.rotate…
  resource_type text,
  resource_id uuid,
  before      jsonb,
  after       jsonb,
  ip          inet,
  user_agent  text,
  request_id  text,
  occurred_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_tenant_time_idx ON audit_logs (tenant_id, occurred_at DESC);
CREATE INDEX audit_resource_idx ON audit_logs (resource_type, resource_id);

CREATE TABLE notifications (
  id         uuid PRIMARY KEY,
  tenant_id  uuid REFERENCES tenants(id) ON DELETE CASCADE,
  user_id    uuid REFERENCES users(id) ON DELETE CASCADE,
  type       text NOT NULL,
  title      text NOT NULL,
  body       text NOT NULL,
  data       jsonb NOT NULL DEFAULT '{}',
  read_at    timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX notifications_user_idx ON notifications (user_id, read_at NULLS FIRST, created_at DESC);

CREATE TABLE system_settings (
  key        text PRIMARY KEY,
  value      jsonb NOT NULL,
  is_secret  boolean NOT NULL DEFAULT false,
  updated_by uuid REFERENCES users(id),
  updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE reconciliation_tasks (
  id                    uuid PRIMARY KEY,
  tenant_id             uuid NOT NULL,
  campaign_recipient_id uuid REFERENCES campaign_recipients(id) ON DELETE CASCADE,
  message_id            uuid REFERENCES messages(id) ON DELETE SET NULL,
  device_id             uuid NOT NULL,
  engine_message_id     text,
  reason                text NOT NULL,     -- no_outcome | worker_died | ambiguous_error
  status                text NOT NULL DEFAULT 'OPEN'
                        CHECK (status IN ('OPEN','RESOLVED_SENT','RESOLVED_NOT_SENT',
                                          'NOT_VERIFIABLE','OPERATOR_OVERRIDE')),
  resolved_by           uuid REFERENCES users(id),
  resolution_note       text,
  created_at            timestamptz NOT NULL DEFAULT now(),
  resolved_at           timestamptz
);
CREATE INDEX reconcile_open_idx ON reconciliation_tasks (tenant_id, status) WHERE status = 'OPEN';
```

Plus the framework tables: `personal_access_tokens` (Sanctum), `failed_jobs`, `jobs`,
`job_batches`, `cache`, `sessions`, `password_reset_tokens`.

---

## 13. Indexing, Partitioning, Retention

**Index policy:** every index below exists to serve a named query. No speculative indexes.

| Table | Index | Serves |
|---|---|---|
| `campaign_recipients` | `(campaign_run_id, device_id, status, position) WHERE status IN ('QUEUED','RETRY_READY')` | the claim query |
| `campaign_recipients` | `(campaign_run_id, status)` | recipient log filters |
| `device_queue_state` | `(next_eligible_at) WHERE status='RUNNING'` | lane supervisor scan |
| `device_queue_state` | `(device_id) WHERE status IN (active…)` | one-lane-per-device guarantee |
| `campaign_recipient_attempts` | `(status, dispatch_at) WHERE status IN ('DISPATCHING','DISPATCHED')` | reconciler |
| `messages` | `(tenant_id, created_at DESC)` | message list |
| `webhook_outbox` | `(available_at) WHERE status IN ('PENDING','INFLIGHT')` | dispatcher |

**Partitioning** (enable only when measured, per the prompt's "when justified"):

| Table | Strategy | Trigger |
|---|---|---|
| `messages` | `RANGE (created_at)` monthly | > ~50M rows or > 200 GB |
| `message_status_history` | `RANGE (occurred_at)` monthly | always (append-only, high volume) |
| `api_request_logs` | `RANGE (created_at)` monthly | always |
| `whatsapp_device_events` | `RANGE (occurred_at)` monthly | > 20M rows |
| `audit_logs` | `RANGE (occurred_at)` monthly | > 20M rows |
| `campaign_recipients` | `HASH (campaign_run_id)` × 8 | a single run > 5M recipients |

Partitioning is applied with `pg_partman` (or a scheduled Laravel command creating the next
partition), and retention is enforced by `DETACH PARTITION` + archive to object storage, never
by `DELETE` on a hot table.

**Retention defaults** (per-plan adjustable):

| Data | Default |
|---|---|
| `messages` / `message_status_history` | 12 months (Business/Enterprise: 24) |
| `api_request_logs` | 90 days |
| `webhook_deliveries` | 90 days |
| `whatsapp_device_events` | 90 days |
| `audit_logs` | 24 months |
| `usage_records` | 36 months (billing evidence) |
| `idempotency_records` | 24 hours after expiry |
| `reconciliation_tasks` (resolved) | 12 months |

---

## 14. Migration Order

1. `users`, `tenants`, `tenant_members`
2. `roles`, `permissions`, `role_permissions`, `model_has_roles`, `model_has_permissions` (+ permission seeder)
3. `plans`, `subscriptions`
4. `whatsapp_devices`, `whatsapp_sessions`, `whatsapp_connections`, `whatsapp_device_events`
5. `contacts`, tags, groups, segments, consents, suppressions
6. `conversations`, `messages`, `message_status_history`, `message_media`
7. `message_templates`, `message_template_revisions`
8. `campaigns`, `campaign_devices`, `campaign_schedules`
9. `campaign_runs`, `campaign_recipients`, `campaign_recipient_attempts`, `device_queue_state`, `campaign_events`, `campaign_statistics`
10. `api_keys`, `api_request_logs`, `api_rate_limits`, `idempotency_records`
11. `webhooks`, `webhook_secrets`, `webhook_events`, `webhook_outbox`, `webhook_deliveries`
12. `invoices`, `payments`, `usage_records`
13. `audit_logs`, `notifications`, `system_settings`, `reconciliation_tasks`
14. RLS policies + `elena.tenant_id` session setting grants
15. Seeders: permissions catalogue, platform roles, plan catalogue, `super_admin` bootstrap
    (from env, never a hardcoded credential)
