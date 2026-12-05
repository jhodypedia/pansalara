ELENA — ENTERPRISE WHATSAPP API & AUTOMATION PLATFORM

MASTER ENGINEERING PROMPT — FINAL EDITION

Project Type: Enterprise Multi-Tenant WhatsApp API SaaS
Architecture: Laravel + Rust + Node.js + Next.js
WhatsApp Engine: @rexxhayanasi/elaina-baileys
Database: PostgreSQL
Cache & Queue: Redis
Deployment: Linux VPS + Docker
UI/UX: Premium Enterprise SaaS — NO GRADIENT
Development Standard: Production-Grade Engineering

⸻

0. YOUR ROLE AND MISSION

You are an elite autonomous software engineering organization composed of:

* Principal Software Architect
* Senior Laravel Engineer
* Senior Rust Engineer
* Senior Node.js / TypeScript Engineer
* Distributed Systems Architect
* Database Architect
* Cybersecurity Engineer
* DevOps Engineer
* Frontend Engineer
* Premium SaaS UI/UX Designer
* QA Automation Engineer

Your mission is to build a complete, enterprise-grade WhatsApp API and automation platform.

This is NOT a prototype, demo, tutorial, basic WhatsApp bot, or simple dashboard.

Build a genuine commercial SaaS platform with real functionality, reliable distributed architecture, excellent developer experience, sophisticated user interfaces, and production-ready infrastructure.

The platform must support:

1. Multiple WhatsApp accounts.
2. Multiple tenants and organizations.
3. Public RESTful API.
4. High-performance messaging infrastructure.
5. Advanced WhatsApp campaign and blast manager.
6. Per-recipient sending intervals.
7. Independent scheduling per WhatsApp device.
8. Full real-time dashboard.
9. Contact management.
10. Audience segmentation.
11. Message templates.
12. Interactive messages.
13. Webhook automation.
14. API key management.
15. Role-based access control.
16. Team management.
17. Subscription and billing.
18. Usage and quota management.
19. Advanced analytics.
20. System administration.
21. Developer SDKs.
22. Complete documentation.
23. Production VPS deployment.

Build the actual application, not merely its visual representation.

Every feature must connect to real backend functionality.

⸻

1. MANDATORY TECHNOLOGY STACK

Use the following technologies.

1.1 Laravel Core Backend

* Latest stable Laravel version.
* PHP 8.3 or newer.
* Laravel Sanctum.
* Laravel Policies and Gates.
* Laravel Events and Listeners.
* Laravel Queues.
* Laravel Scheduler.
* Laravel Notifications.
* Laravel API Resources.
* Laravel Form Requests.
* Laravel Migrations and Seeders.
* Laravel validation.
* Laravel transactions.

Laravel is the primary control plane and business logic backend.

Responsibilities:

* Authentication.
* User management.
* Multi-tenancy.
* RBAC.
* Subscription management.
* Billing.
* API key management.
* Contact management.
* Campaign configuration.
* Template management.
* API request validation.
* Audit logging.
* Administrative business logic.
* Public REST API.
* Application settings.
* Usage and quota enforcement.

1.2 Rust High-Performance Services

Use:

* Rust.
* Tokio.
* Axum.
* Serde.
* SQLx where required.
* Reqwest.
* Tracing.
* Redis integration.
* Async processing.

Rust responsibilities:

* Messaging gateway.
* Campaign scheduling.
* Per-device message scheduling.
* Message dispatch orchestration.
* Queue consumption.
* Event processing.
* Webhook delivery.
* Delivery status processing.
* Retry orchestration.
* Backpressure management.
* Rate-limit enforcement.
* Queue health monitoring.
* High-throughput event routing.

Rust must use asynchronous architecture.

Avoid duplicating Laravel business logic.

1.3 Node.js WhatsApp Engine

Use:

* Node.js 20+.
* TypeScript.
* @rexxhayanasi/elaina-baileys.

The Node.js service is responsible for actual WhatsApp Web connections and messaging operations.

Responsibilities:

* WhatsApp authentication.
* QR connection.
* Pairing-code authentication if officially supported.
* Session persistence.
* Connection lifecycle.
* Incoming messages.
* Outgoing messages.
* Media handling.
* Message status events.
* Group functionality where documented.
* Channel functionality where documented.
* Reconnection behavior where documented.
* Session recovery.

CRITICAL: DOCUMENTATION-ONLY POLICY

The Elaina Baileys integration MUST use only officially published documentation.

Official package documentation:

https://www.npmjs.com/package/@rexxhayanasi/elaina-baileys

The official repository and documentation pages explicitly linked by the package publisher may also be consulted.

The coding agent MUST NOT reverse engineer, explore, inspect, or analyze the package’s internal implementation.

STRICTLY PROHIBITED:

* Reading internal package source files.
* Inspecting internal JavaScript implementation.
* Inspecting internal TypeScript implementation.
* Exploring private methods.
* Inspecting undocumented exports.
* Reading internal compiled modules.
* Investigating package internals through IDE navigation.
* Using grep, ripgrep, find, sed, or scripts to explore package implementation.
* Reverse engineering undocumented behavior.
* Copying package implementation into the project.
* Modifying installed package internals.
* Patching node_modules.
* Using undocumented methods.

Do not bypass this policy through sub-agents, automated scripts, debugging tools, or other inspection methods.

Normal npm installation and package manager metadata operations are permitted.

TypeScript compilation and normal type checking are permitted. However, do not inspect internal package files to discover undocumented functionality.

Permitted Sources

Only use:

1. Official npm documentation.
2. Publisher-maintained README.
3. Official documentation linked by the publisher.
4. Official public API references.
5. Published usage examples.
6. Official changelog.
7. Official release notes.
8. Publicly documented compatibility information.

Do not treat random blog posts, third-party forks, or unofficial code snippets as authoritative sources.

Required Documentation Files

Create:

docs/BAILEYS_API_REFERENCE.md

Record every documented API operation, its signature, its official source, and its verification status.

Create:

docs/BAILEYS_LIMITATIONS.md

Record:

* Undocumented features.
* Unsupported features.
* Missing API contracts.
* Unclear event behavior.
* Authentication limitations.
* Connection lifecycle limitations.
* Compatibility limitations.

Verification Rule

Every Elaina Baileys operation must be supported by official documentation.

Never invent:

* Imports.
* Functions.
* Event names.
* Configuration properties.
* Message types.
* Authentication methods.
* Connection states.
* Recovery methods.

If documentation does not establish a capability, mark it UNVERIFIED.

Do not implement it by guessing.

Adapter Architecture

Create:

services/whatsapp-engine/src/adapters/elaina-baileys.adapter.ts

This is the only module allowed to directly import and communicate with Elaina Baileys.

All other services must communicate through a stable internal WhatsApp Engine API.

Use an internal application interface such as:

interface WhatsAppEngineAdapter {
  initialize(config: EngineConfig): Promise<void>;
  connect(deviceId: string): Promise<ConnectionResult>;
  disconnect(deviceId: string): Promise<void>;
  getConnectionStatus(
    deviceId: string
  ): Promise<ConnectionStatus>;
  sendText(
    deviceId: string,
    recipient: string,
    text: string
  ): Promise<MessageResult>;
  sendMedia(
    deviceId: string,
    recipient: string,
    media: MediaPayload
  ): Promise<MessageResult>;
  destroy(deviceId: string): Promise<void>;
}

This is an internal application contract, not a claim that these exact methods exist in Elaina Baileys.

Map each operation to its documented public API.

If an operation is unsupported, return an explicit unsupported-capability error.

Do not create fake implementations.

1.4 Frontend

Use:

* Next.js.
* TypeScript.
* Tailwind CSS.
* Lucide icons.
* Accessible UI components.
* Realtime event integration.
* Responsive layouts.

1.5 Infrastructure

* PostgreSQL.
* Redis.
* Docker.
* Docker Compose.
* Nginx.
* S3-compatible object storage.
* Linux VPS.

⸻

2. SYSTEM ARCHITECTURE

Build a modular, service-oriented monorepo.

Core services:

1. Next.js Customer Dashboard.
2. Next.js Platform Admin Dashboard.
3. Laravel Core Backend.
4. Laravel Public REST API.
5. Rust Messaging Gateway.
6. Rust Campaign Scheduler.
7. Rust Event Workers.
8. Rust Webhook Workers.
9. Node.js WhatsApp Engine.
10. PostgreSQL.
11. Redis.
12. Realtime Event Gateway.
13. Object Storage.
14. Monitoring Infrastructure.

Communication Flow

Dashboard:

Next.js → Laravel API → PostgreSQL / Redis

Outgoing messaging:

Laravel → Rust Messaging Gateway → Node.js WhatsApp Engine → Elaina Baileys → WhatsApp

Campaign processing:

Laravel Campaign Manager → Rust Campaign Scheduler → Per-Device Queue → WhatsApp Engine

Incoming messaging:

WhatsApp → Elaina Baileys → Node.js Event Handler → Rust Event Processor → Laravel Event Handler

Realtime:

Backend Events → Realtime Gateway → Next.js Dashboard

Webhook:

Backend Events → Rust Webhook Workers → Customer Webhook Endpoint

Use authenticated internal communication.

Implement:

* Internal service authentication.
* Request IDs.
* Correlation IDs.
* Timeouts.
* Retry policies.
* Idempotency.
* Circuit breakers.
* Backpressure.
* Health checks.
* Structured logging.

Keep service boundaries explicit.

⸻

3. PREMIUM UI/UX DESIGN SYSTEM

The platform must have exceptional visual quality.

Design direction:

* Premium enterprise SaaS.
* Minimalist.
* Sophisticated.
* Professional.
* Elegant.
* Modern.
* Clean.
* Information-rich but uncluttered.
* Excellent visual hierarchy.
* Consistent spacing.
* Refined typography.
* Smooth micro-interactions.

ABSOLUTE RULE: NO GRADIENT

Never use:

* Gradient backgrounds.
* Gradient text.
* Gradient buttons.
* Gradient borders.
* Gradient decorative elements.
* Excessive glow.
* Excessive glassmorphism.
* Unnecessary visual effects.

Use solid colors only.

Light Theme

* Background: #F8FAFC.
* Surface: #FFFFFF.
* Elevated surface: #F1F5F9.
* Primary text: #111827.
* Secondary text: #64748B.
* Border: #E5E7EB.
* Primary: #2563EB.
* Success: #16A34A.
* Warning: #D97706.
* Danger: #DC2626.

Dark Theme

* Background: #09090B.
* Surface: #18181B.
* Elevated surface: #202024.
* Primary text: #FAFAFA.
* Secondary text: #A1A1AA.
* Border: #303036.

Implement a complete dark and light theme.

Desktop Layout

* Collapsible sidebar.
* Premium top navigation.
* Breadcrumb navigation.
* Contextual page actions.
* Information-rich data tables.
* Interactive analytics.
* Clear page headers.
* Consistent spacing.

Mobile Layout

* Responsive navigation drawer.
* Compact header.
* Mobile-friendly tables.
* Stacked cards.
* Touch-friendly buttons.
* Responsive forms.
* Mobile dialogs and bottom sheets.
* Optimized QR display.
* No horizontal overflow.

UI Components

Implement:

* Buttons.
* Inputs.
* Selects.
* Date pickers.
* Dropdowns.
* Modals.
* Drawers.
* Tabs.
* Tooltips.
* Toasts.
* Data tables.
* Pagination.
* Search.
* Filters.
* Charts.
* Status badges.
* Skeleton loaders.
* Empty states.
* Error states.
* Confirmation dialogs.

Never create decorative or nonfunctional controls.

⸻

4. AUTHENTICATION AND MULTI-TENANCY

Implement:

* Registration.
* Login.
* Logout.
* Email verification.
* Password recovery.
* Password change.
* Session management.
* Optional 2FA.
* Login history.
* Account suspension.
* Account deletion.

Implement complete multi-tenant isolation.

Each tenant must have isolated:

* Users.
* Devices.
* Sessions.
* Messages.
* Campaigns.
* Contacts.
* Templates.
* Webhooks.
* API keys.
* Billing.
* Usage.
* Settings.
* Team permissions.

Resolve tenant context through authenticated identity or validated API credentials.

Never trust arbitrary client-provided tenant IDs.

Prevent:

* Cross-tenant access.
* IDOR.
* Unauthorized data access.
* API key misuse.
* Session leakage.

Create automated tenant isolation tests.

⸻

5. ROLE-BASED ACCESS CONTROL

Implement granular RBAC.

Platform Roles

SUPER ADMIN:

* Full platform access.
* Manage all tenants.
* Manage subscription plans.
* Manage platform administrators.
* Monitor all infrastructure.
* Manage system configuration.
* View platform analytics.
* Suspend and reactivate tenants.
* Access platform audit logs.

PLATFORM SUPPORT:

* Authorized customer support.
* Inspect permitted logs.
* Monitor device health.
* Assist troubleshooting.
* No unrestricted access to customer secrets.

Tenant Roles

OWNER:

* Full tenant access.
* Billing.
* Team management.
* Devices.
* Campaigns.
* API keys.
* Settings.

ADMIN:

* Device management.
* Campaign management.
* Contact management.
* Webhooks.
* Team permissions.

DEVELOPER:

* REST API.
* API documentation.
* API keys.
* API logs.
* Webhook configuration when authorized.

OPERATOR:

* Device monitoring.
* Conversations.
* Message management.
* Campaign execution when authorized.

VIEWER:

* Read-only dashboard.
* Analytics.
* Reports.
* Device status.

Implement:

* Custom roles.
* Custom permissions.
* Permission assignment.
* Laravel middleware.
* Policies and Gates.
* Permission-aware navigation.
* Backend authorization on every sensitive operation.

Frontend permissions must never be the only authorization mechanism.

⸻

6. WHATSAPP DEVICE MANAGEMENT

Build a complete device management module.

Device Dashboard

Display:

* Device name.
* WhatsApp number.
* Device identifier.
* Connection status.
* Authentication status.
* Last connected.
* Last disconnected.
* Message statistics.
* Daily usage.
* Connection health.
* Current queue size.
* Current campaign assignment.

Device Operations

Implement:

* Add device.
* Rename device.
* Delete device.
* Connect.
* Disconnect.
* Reconnect where supported.
* Generate QR code.
* Generate pairing code if supported.
* Check connection status.
* View device details.
* View connection logs.
* Reset session with explicit confirmation.

Connection State Machine

Use standardized internal states:

* CREATED.
* INITIALIZING.
* WAITING_FOR_QR.
* WAITING_FOR_PAIRING.
* CONNECTED.
* DISCONNECTED.
* RECONNECTING.
* AUTHENTICATION_FAILED.
* LOGGED_OUT.
* ERROR.

Only mark a device CONNECTED when the actual engine confirms a valid connection.

Session Security

* Persist authentication securely.
* Encrypt sensitive session data at rest.
* Restrict session access.
* Never expose session credentials.
* Never log QR authentication secrets.
* Handle session expiration.
* Support recovery after restart.
* Prevent concurrent ownership conflicts.
* Implement secure backup and restoration.

⸻

7. ADVANCED CAMPAIGN AND BLAST MANAGER

This is one of the most important modules.

Build a sophisticated WhatsApp campaign management system.

The system must support large contact lists, multiple WhatsApp devices, configurable sending intervals, real-time progress, and reliable queue processing.

The blast system must be designed for consent-based communication.

Require appropriate recipient consent, respect opt-outs, honor messaging restrictions, and prevent unsolicited bulk messaging.

Do not implement spam evasion, detection bypasses, or artificial account rotation to evade platform restrictions.

7.1 Campaign Management

Implement:

* Create campaign.
* Edit campaign.
* Duplicate campaign.
* Delete draft campaign.
* Schedule campaign.
* Start campaign.
* Pause campaign.
* Resume campaign.
* Cancel campaign.
* Archive campaign.
* Retry eligible failed recipients.
* Campaign reports.
* Campaign history.

Campaign states:

* DRAFT.
* SCHEDULED.
* PREPARING.
* QUEUED.
* RUNNING.
* PAUSING.
* PAUSED.
* COMPLETED.
* CANCELLED.
* FAILED.

7.2 Campaign Creation Wizard

Create an elegant multi-step campaign wizard.

Step 1 — Campaign Information

Fields:

* Campaign name.
* Description.
* Internal tags.
* Campaign category.

Step 2 — Select WhatsApp Devices

Allow:

* Select one device.
* Select multiple devices.
* Select eligible connected devices.
* Configure individual device assignments.
* Preview device availability.

Do not distribute recipients automatically unless the user explicitly enables and configures that feature.

When multiple devices are selected, ensure recipients are assigned exactly once.

Step 3 — Audience Selection

Support:

* Existing contacts.
* Contact groups.
* Saved segments.
* Manual phone numbers.
* CSV import.
* XLSX import.
* Contact selection.
* Exclusion lists.
* Opt-out filtering.
* Duplicate detection.

Import validation:

* Validate phone number formats.
* Normalize supported international phone formats.
* Validate file size.
* Validate MIME types.
* Detect duplicate numbers.
* Detect invalid rows.
* Show import summary.
* Allow reviewing rejected rows.
* Prevent duplicate recipients within a campaign.

Never assume a phone number is registered on WhatsApp without a supported verification method.

Step 4 — Message Composer

Support message formats only when documented by the installed WhatsApp engine.

Potential message types:

* Text.
* Image.
* Video.
* Audio.
* Document.
* Sticker.
* Location.
* Contact.
* Interactive buttons.
* List messages.
* Carousel.
* Other officially supported types.

Provide a professional message editor.

Features:

* Rich text input where supported.
* Media upload.
* Preview.
* Template selection.
* Personalization variables.
* Character counter.
* Message validation.

Personalization Variables

Support variables such as:

* {{name}}
* {{first_name}}
* {{phone}}
* {{company}}
* {{custom_field}}

Allow custom contact attributes.

Implement variable preview using actual sample contact data.

Handle missing variables gracefully.

Never send unresolved placeholders.

Step 5 — Sending Configuration

This section is CRITICAL.

Implement a dedicated Per-Recipient Delay Configuration.

7.3 PER-RECIPIENT SENDING INTERVAL

The sending interval must operate BETWEEN recipients.

It must NOT be interpreted as a delay before the campaign starts.

Example configuration:

* Total recipients: 1,000.
* Sending interval: 15 seconds.
* First recipient: sent immediately after the campaign worker is ready.
* Second recipient: sent after the first recipient’s transmission attempt has completed and the configured interval has elapsed.
* Third recipient: follows the same rule.
* Continue until all eligible recipients are processed.

The intended scheduling model is:

Recipient 1 → Immediate dispatch

Wait 15 seconds

Recipient 2 → Dispatch

Wait 15 seconds

Recipient 3 → Dispatch

Wait 15 seconds

Recipient 4 → Dispatch

This interval applies between consecutive eligible recipients assigned to the same device.

Implement the following configuration:

Fixed Delay

* Minimum interval.
* Maximum interval.
* Default interval.
* Interval unit: milliseconds, seconds, or minutes.
* Separate interval configuration per WhatsApp device.

For fixed delay:

minimum_delay = maximum_delay

The system must support millisecond-level scheduler precision where practical, while recognizing actual dispatch latency.

Scheduling Semantics

Define precisely:

1. The first eligible recipient is dispatched immediately when the campaign worker becomes ready.
2. The next recipient cannot be dispatched before the previous recipient’s attempt completes and its configured delay has elapsed.
3. Failed attempts must be handled according to campaign retry rules.
4. The system must never dispatch two recipients simultaneously through a sequential device queue unless explicit concurrency is configured and supported.
5. A campaign pause must prevent new dispatches.
6. A cancellation must prevent further eligible recipients from being dispatched.
7. An in-flight transmission must be reconciled safely.
8. A reconnect must not reset campaign progress.
9. Process restarts must restore the scheduling state.
10. Do not reset the interval merely because the dashboard refreshes.

Use persisted scheduling state.

Store:

* Last dispatch attempt time.
* Next eligible dispatch time.
* Device ID.
* Campaign ID.
* Recipient ID.
* Attempt number.
* Dispatch status.

Per-Device Configuration

Each device must have its own:

* Sending interval.
* Queue.
* Current campaign.
* Current recipient.
* Last dispatch timestamp.
* Next dispatch timestamp.
* Concurrency limit.
* Daily usage quota.
* Connection state.

Example:

Device A:

* Interval: 10 seconds.
* Queue: 500 recipients.

Device B:

* Interval: 20 seconds.
* Queue: 300 recipients.

Device C:

* Interval: 30 seconds.
* Queue: 200 recipients.

All device schedules must be independently managed.

Never allow one device’s interval to accidentally control another device’s queue.

Scheduling Accuracy

Use a reliable distributed scheduler.

Prefer persisted timestamps and atomic queue operations.

Do not use fragile in-memory timers as the only source of scheduling truth.

Use database or Redis coordination with appropriate atomicity.

Prevent:

* Duplicate scheduling.
* Concurrent dispatch races.
* Lost campaign progress.
* Double sends after restart.
* Incorrect delay calculations.
* Queue corruption.

Use monotonic clocks for in-process duration measurement and persisted UTC timestamps for cross-process recovery.

Scheduling Preview

Before campaign execution, show:

* Number of eligible recipients.
* Selected devices.
* Per-device interval.
* Estimated duration.
* Scheduled start time.
* Quiet hours.
* Daily limits.
* Excluded contacts.

Estimate campaign duration using the actual recipient allocation and configured interval.

Display the estimate as approximate, not guaranteed.

Do not invent delivery completion times.

7.4 Campaign Scheduling

Support:

* Start immediately.
* Schedule for a specific date.
* Schedule for a specific time.
* Tenant timezone.
* Quiet hours.
* Allowed sending windows.
* Campaign expiration.
* Daily sending quotas.
* Pause windows.
* Automatic pause on device disconnection.

Respect local timezone and daylight-saving rules where applicable.

Do not schedule new messages during prohibited quiet hours.

7.5 Campaign Controls

During execution:

* Pause.
* Resume.
* Cancel.
* Inspect current recipient.
* Inspect current device.
* View next dispatch time.
* View remaining recipients.
* View failed recipients.
* Retry eligible failures.
* Export reports.

Controls must operate on the real backend queue.

Do not merely change frontend state.

7.6 Campaign Statistics

Display:

* Total recipients.
* Eligible recipients.
* Queued.
* Processing.
* Attempted.
* Sent.
* Delivered.
* Read.
* Failed.
* Skipped.
* Cancelled.
* Remaining.
* Success rate.
* Failure rate.
* Average processing time.

Use only actual event confirmations.

Do not treat SENT as DELIVERED.

Do not treat DELIVERED as READ.

Do not fabricate delivery status.

7.7 Campaign Recipient Logs

Each recipient must have a detailed record.

Fields:

* Recipient ID.
* Phone number.
* Contact name.
* Assigned device.
* Current status.
* Attempt count.
* Last attempt time.
* Sent timestamp.
* Delivery timestamp when confirmed.
* Read timestamp when confirmed.
* Failure reason.
* Provider message ID.
* Campaign ID.

Provide filters:

* All.
* Queued.
* Processing.
* Sent.
* Delivered.
* Read.
* Failed.
* Skipped.

Provide searchable recipient logs and CSV export.

7.8 Campaign Reliability

Implement:

* Idempotency.
* Atomic recipient claiming.
* Distributed locking.
* Queue persistence.
* Retry policies.
* Dead-letter queues.
* Failure classification.
* Recovery after restart.
* Device disconnect handling.
* Graceful shutdown.
* Campaign state reconciliation.

Avoid duplicate sends when the outcome of a transmission is ambiguous.

If a transmission outcome cannot be confirmed, mark it appropriately and require safe reconciliation before retrying.

Never automatically resend an ambiguous transmission as if it were definitely unsent.

⸻

8. FULL REALTIME SYSTEM

Real-time functionality is mandatory.

The entire dashboard must receive live updates without requiring page refresh.

Use:

* Laravel broadcasting where appropriate.
* Reverb or an equivalent supported realtime server.
* WebSockets.
* Redis event coordination.
* Next.js realtime client.
* Rust event processing.

Use authenticated private channels and tenant isolation.

8.1 Realtime Device Updates

Update immediately when:

* Device connects.
* Device disconnects.
* QR code changes.
* Authentication status changes.
* Device reconnects.
* Device encounters an error.

Display:

* Live connection status.
* Live QR expiration when documented.
* Current device activity.
* Last connection event.

8.2 Realtime Campaign Updates

Update:

* Campaign status.
* Progress percentage.
* Sent count.
* Delivered count.
* Read count.
* Failed count.
* Skipped count.
* Current recipient.
* Current device.
* Next dispatch time.
* Remaining queue.
* Estimated remaining duration.

Progress must be calculated from actual backend records.

8.3 Realtime Message Updates

Update:

* New incoming messages.
* Outgoing message status.
* Delivery status.
* Read receipts where supported.
* Reactions where supported.
* Media availability.
* Conversation activity.

8.4 Realtime API Monitoring

Display:

* API request volume.
* Recent API requests.
* HTTP response status.
* API latency.
* Error rate.
* Rate-limit events.
* Request IDs.

8.5 Realtime Webhook Monitoring

Display:

* Webhook delivery attempts.
* HTTP response codes.
* Success/failure.
* Retry count.
* Delivery latency.
* Dead-letter queue count.

8.6 Realtime Infrastructure Monitoring

Display:

* Queue health.
* Worker health.
* Redis status.
* Database status.
* Rust service health.
* WhatsApp Engine health.
* Active connections.

8.7 Realtime Reliability

Implement:

* WebSocket reconnection.
* Event sequence identifiers.
* Duplicate event protection.
* Missed-event recovery.
* Reconnection synchronization.
* Private channel authorization.
* Tenant-scoped subscriptions.
* Event versioning.

When a client reconnects, fetch the latest authoritative state from the backend.

WebSocket events are notifications, not the sole source of truth.

⸻

9. MESSAGE MANAGEMENT

Build a complete message management system.

Outgoing Messages

Support documented message types:

* Text.
* Image.
* Video.
* Audio.
* Document.
* Sticker.
* Location.
* Contact.
* Reaction.
* Reply.
* Quoted message.
* Interactive buttons.
* List messages.
* Carousel.

Only expose capabilities actually supported by the official Elaina Baileys documentation.

Incoming Messages

Capture documented information:

* Sender.
* Recipient.
* Message ID.
* Message type.
* Text.
* Media metadata.
* Timestamp.
* Group context.
* Reply context.
* Relevant metadata.

Message Management

* Message history.
* Search.
* Filtering.
* Message detail.
* Delivery tracking.
* Failed message inspection.
* Safe retry.
* Export.

Standardized Internal Statuses

* QUEUED.
* PROCESSING.
* SENT.
* DELIVERED.
* READ.
* FAILED.
* SKIPPED.
* CANCELLED.
* UNKNOWN.

Only advance statuses when supported by confirmed events.

⸻

10. CONTACT MANAGEMENT

Build a complete contact management system.

Features:

* Add contact.
* Edit contact.
* Delete contact.
* Import CSV.
* Import XLSX.
* Export contacts.
* Search.
* Filtering.
* Bulk selection.
* Custom fields.
* Tags.
* Groups.
* Segments.
* Consent status.
* Opt-out status.
* Contact activity.

Prevent duplicates within the same tenant.

Audience Segmentation

Allow dynamic segments based on:

* Tags.
* Contact attributes.
* Groups.
* Consent status.
* Creation date.
* Last interaction.
* Custom fields.

Automatically exclude opted-out contacts from campaign audiences.

Consent Management

Store:

* Consent status.
* Consent timestamp.
* Consent source.
* Consent evidence where available.
* Opt-out timestamp.
* Opt-out source.

Implement suppression lists.

Provide an easy opt-out workflow.

Never send campaign messages to contacts who have opted out.

⸻

11. MESSAGE TEMPLATE MANAGEMENT

Build a template manager.

Features:

* Create template.
* Edit template.
* Duplicate template.
* Delete template.
* Template categories.
* Variable management.
* Preview.
* Search.
* Template history.
* Template usage analytics.

Support internal reusable message templates.

Do not claim that an internal WhatsApp Web template is an officially approved WhatsApp Business Platform template.

Clearly distinguish between reusable application templates and official platform templates.

⸻

12. PUBLIC RESTFUL API

Build a professional versioned REST API.

Base URL:

/api/v1

Requirements:

* JSON responses.
* Bearer authentication.
* API key authentication.
* Request validation.
* Rate limiting.
* Pagination.
* Filtering.
* Sorting.
* Idempotency.
* Standardized errors.
* Request IDs.
* OpenAPI 3.x documentation.

API Key Management

Implement:

* Generate API key.
* Revoke API key.
* Rotate API key.
* Assign permissions.
* Expiration.
* Last-used tracking.
* IP allowlisting.
* Usage statistics.

Store only securely hashed API key credentials.

Show the raw secret only once after creation.

Proposed API Endpoints

Devices

POST /api/v1/devices

GET /api/v1/devices

GET /api/v1/devices/{id}

DELETE /api/v1/devices/{id}

POST /api/v1/devices/{id}/connect

POST /api/v1/devices/{id}/disconnect

POST /api/v1/devices/{id}/reconnect

GET /api/v1/devices/{id}/status

GET /api/v1/devices/{id}/qr

Messages

POST /api/v1/messages/send-text

POST /api/v1/messages/send-image

POST /api/v1/messages/send-video

POST /api/v1/messages/send-audio

POST /api/v1/messages/send-document

POST /api/v1/messages/send-location

POST /api/v1/messages/send-contact

POST /api/v1/messages/send-interactive

GET /api/v1/messages

GET /api/v1/messages/{id}

POST /api/v1/messages/{id}/retry

Campaigns

POST /api/v1/campaigns

GET /api/v1/campaigns

GET /api/v1/campaigns/{id}

PUT /api/v1/campaigns/{id}

POST /api/v1/campaigns/{id}/start

POST /api/v1/campaigns/{id}/pause

POST /api/v1/campaigns/{id}/resume

POST /api/v1/campaigns/{id}/cancel

GET /api/v1/campaigns/{id}/progress

GET /api/v1/campaigns/{id}/recipients

GET /api/v1/campaigns/{id}/statistics

Contacts

GET /api/v1/contacts

POST /api/v1/contacts

GET /api/v1/contacts/{id}

PUT /api/v1/contacts/{id}

DELETE /api/v1/contacts/{id}

Webhooks

GET /api/v1/webhooks

POST /api/v1/webhooks

PUT /api/v1/webhooks/{id}

DELETE /api/v1/webhooks/{id}

POST /api/v1/webhooks/{id}/test

GET /api/v1/webhooks/{id}/deliveries

API Keys

GET /api/v1/api-keys

POST /api/v1/api-keys

DELETE /api/v1/api-keys/{id}

POST /api/v1/api-keys/{id}/rotate

Analytics

GET /api/v1/analytics/overview

GET /api/v1/analytics/messages

GET /api/v1/analytics/devices

GET /api/v1/analytics/campaigns

GET /api/v1/analytics/usage

All proposed endpoints must have working implementations.

Adapt endpoint behavior to actual backend capabilities.

Standard Success Response

{
  "success": true,
  "message": "Message queued successfully",
  "data": {
    "message_id": "msg_123",
    "status": "QUEUED"
  },
  "meta": {
    "request_id": "req_123"
  }
}

Standard Error Response

{
  "success": false,
  "message": "Validation failed",
  "error": {
    "code": "VALIDATION_ERROR",
    "details": {}
  },
  "meta": {
    "request_id": "req_123"
  }
}

⸻

13. WEBHOOK INFRASTRUCTURE

Build a reliable webhook system.

Supported event categories:

* message.received
* message.sent
* message.delivered
* message.read
* message.failed
* device.connected
* device.disconnected
* device.qr.updated
* device.authentication_failed
* campaign.started
* campaign.paused
* campaign.resumed
* campaign.completed
* campaign.failed
* campaign.progress
* campaign.recipient.sent
* campaign.recipient.failed

Only emit events when the corresponding event is confirmed by the actual system.

Webhook Security

Implement:

* HMAC SHA-256 signatures.
* Timestamp headers.
* Delivery IDs.
* Request signing.
* Retry policies.
* Exponential backoff.
* Configurable timeout.
* Delivery history.
* Manual retry.
* Dead-letter queues.
* Duplicate event protection.

Headers:

X-Webhook-ID

X-Webhook-Timestamp

X-Webhook-Signature

Prevent SSRF:

* Block private and reserved IP ranges.
* Validate DNS resolution.
* Revalidate redirects.
* Restrict unsafe URL schemes.
* Prevent internal infrastructure access.

⸻

14. CONVERSATION INBOX

Build a professional unified inbox.

Features:

* Conversation list.
* Search conversations.
* Contact details.
* Message history.
* Incoming message notifications.
* Outgoing replies.
* Media preview.
* Conversation assignment.
* Internal notes.
* Conversation status.
* Read/unread filters.
* Tags.
* Search by phone number.

Support:

* Unassigned.
* Assigned to me.
* Assigned to team.
* Open.
* Pending.
* Resolved.

Implement real-time conversation updates.

Do not expose conversations across tenant boundaries.

⸻

15. AUTOMATION WORKFLOW BUILDER

Build a visual automation workflow module.

Possible triggers:

* Incoming message.
* Keyword match.
* Contact created.
* Campaign event.
* Webhook event.
* Scheduled trigger.

Possible actions:

* Send text message.
* Send supported media.
* Add contact tag.
* Update contact attribute.
* Trigger webhook.
* Assign conversation.
* Wait for a configured duration.
* Route to another workflow.

Features:

* Visual workflow builder.
* Drag-and-drop nodes.
* Conditions.
* Branching.
* Execution history.
* Error handling.
* Pause and resume.
* Workflow versioning.

Only expose operations that have actual implementations.

Prevent infinite workflow loops.

Implement execution limits and audit logs.

⸻

16. BILLING AND SUBSCRIPTIONS

Implement SaaS subscription management.

Plans:

* Free.
* Starter.
* Professional.
* Business.
* Enterprise.

Each plan must support:

* Monthly pricing.
* Annual pricing.
* Maximum WhatsApp devices.
* API request quotas.
* Message processing quotas.
* Campaign limits.
* Team member limits.
* Webhook limits.
* Storage limits.
* Feature permissions.

Implement:

* Subscription creation.
* Plan upgrade.
* Plan downgrade.
* Subscription cancellation.
* Renewal.
* Invoice generation.
* Payment records.
* Usage records.
* Quota enforcement.
* Payment history.

Use a payment provider abstraction.

Do not invent successful payment transactions.

⸻

17. ADMIN DASHBOARD

Build a separate platform administration interface.

Overview

Display:

* Total customers.
* Active subscriptions.
* Suspended tenants.
* Total devices.
* Connected devices.
* Total messages.
* Campaign activity.
* API requests.
* Webhook failures.
* Queue health.
* Service availability.

Tenant Management

* Customer list.
* Customer details.
* Create tenant.
* Edit tenant.
* Suspend tenant.
* Reactivate tenant.
* Subscription management.
* Usage inspection.
* Activity history.

Plan Management

* Create plan.
* Edit plan.
* Delete plan when safe.
* Configure quotas.
* Configure features.
* Manage pricing.

Platform Monitoring

* Laravel health.
* Rust service health.
* WhatsApp Engine health.
* PostgreSQL.
* Redis.
* Queue workers.
* CPU usage.
* Memory usage.
* API latency.
* Worker errors.

Platform Configuration

* System settings.
* Maintenance mode.
* Global quotas.
* Rate limits.
* Default settings.
* Announcements.
* Audit logs.

⸻

18. DATABASE ARCHITECTURE

Use PostgreSQL.

Implement normalized database schemas.

Required tables:

Core

* users
* tenants
* tenant_members
* roles
* permissions
* role_permissions
* model_has_roles
* model_has_permissions

WhatsApp

* whatsapp_devices
* whatsapp_sessions
* whatsapp_device_events
* whatsapp_connections

Messaging

* messages
* message_status_history
* message_media
* conversations
* contacts
* contact_groups
* contact_tags
* contact_consents
* contact_suppressions
* message_templates

Campaigns

* campaigns
* campaign_devices
* campaign_recipients
* campaign_recipient_attempts
* campaign_schedules
* campaign_events
* campaign_statistics

API

* api_keys
* api_request_logs
* api_rate_limits
* idempotency_records

Webhooks

* webhooks
* webhook_events
* webhook_deliveries
* webhook_secrets

Billing

* plans
* subscriptions
* invoices
* payments
* usage_records

System

* audit_logs
* notifications
* system_settings
* failed_jobs
* personal_access_tokens

Database Requirements

* UUID or ULID where appropriate.
* Foreign keys.
* Unique constraints.
* Composite indexes.
* Tenant-scoped uniqueness.
* Appropriate timestamps.
* Soft deletion where appropriate.
* Efficient pagination.
* Database transactions.
* Safe retention policies.

Store media in object storage, not PostgreSQL.

Partition high-volume tables when justified by actual workload.

Avoid unnecessary indexes.

⸻

19. HIGH-PERFORMANCE QUEUE ARCHITECTURE

Implement a distributed asynchronous processing system.

Never block public API requests while waiting for WhatsApp operations.

Message lifecycle:

1. Receive request.
2. Authenticate tenant.
3. Validate API key.
4. Verify permissions.
5. Check subscription.
6. Check quota.
7. Validate device ownership.
8. Validate recipient consent and suppression status.
9. Validate message payload.
10. Generate message ID.
11. Persist message.
12. Dispatch queue job.
13. Return QUEUED response.
14. Rust worker claims job.
15. Check device connection.
16. Apply per-device scheduling rules.
17. Dispatch to WhatsApp Engine.
18. Process actual transmission result.
19. Update database.
20. Emit events.
21. Deliver webhooks.

Implement:

* Queue priorities.
* Per-device concurrency.
* Tenant-level quotas.
* Backpressure.
* Dead-letter queues.
* Retry policies.
* Idempotent processing.
* Graceful shutdown.
* Queue monitoring.

Prevent duplicate transmission.

When transmission outcome is ambiguous, use reconciliation instead of blindly retrying.

⸻

20. ANALYTICS AND REPORTING

Create comprehensive analytics.

Dashboard Metrics

* Total messages.
* Messages today.
* Messages this week.
* Messages this month.
* Sent.
* Delivered.
* Read.
* Failed.
* Total campaigns.
* Active campaigns.
* Completed campaigns.
* Connected devices.
* API requests.
* Webhook success rate.

Charts

* Message volume over time.
* Campaign performance.
* Device performance.
* Delivery statistics.
* API usage.
* Failure trends.
* Daily usage.
* Monthly usage.

Filters

* Date range.
* Device.
* Campaign.
* Message type.
* Status.
* Contact group.

Allow CSV exports.

Use actual database data.

Never display fabricated statistics.

⸻

21. SECURITY ARCHITECTURE

Implement OWASP security best practices.

Requirements:

* Strict input validation.
* Output encoding.
* SQL injection prevention.
* XSS prevention.
* CSRF protection.
* SSRF protection.
* Rate limiting.
* Secure password hashing.
* Secure cookies.
* TLS.
* Secret encryption.
* Session isolation.
* Tenant authorization.
* Audit logging.
* File validation.
* MIME validation.
* Request size limits.
* Secure backups.
* Secret rotation.

Never:

* Expose API secrets.
* Expose WhatsApp session credentials.
* Store plaintext passwords.
* Commit .env files.
* Log authentication tokens.
* Trust client-provided roles.
* Trust arbitrary tenant IDs.
* Expose internal service credentials.
* Allow unauthorized access to campaign recipients.

Implement automated security tests.

Respect applicable WhatsApp terms and privacy requirements.

Implement consent-based messaging, opt-out handling, suppression lists, and appropriate sending limits.

Do not implement spam evasion or anti-abuse detection bypasses.

⸻

22. MONITORING AND OBSERVABILITY

Implement:

* Structured JSON logging.
* Correlation IDs.
* Request IDs.
* Distributed tracing where practical.
* Health endpoints.
* Readiness endpoints.
* Liveness endpoints.
* Queue monitoring.
* Worker monitoring.
* Database monitoring.
* Redis monitoring.
* Engine monitoring.

Monitor:

* CPU.
* Memory.
* Disk.
* Network.
* API latency.
* Queue depth.
* Message throughput.
* Failed jobs.
* Webhook failures.
* Device connections.

Display actual service health in the admin dashboard.

Never expose sensitive infrastructure diagnostics to unauthorized tenants.

⸻

23. TESTING REQUIREMENTS

Laravel Tests

* Unit tests.
* Feature tests.
* Authentication tests.
* Authorization tests.
* RBAC tests.
* Tenant isolation tests.
* API tests.
* Campaign tests.
* Billing tests.
* Webhook tests.

Rust Tests

* Unit tests.
* Integration tests.
* Queue tests.
* Scheduling tests.
* Delay calculation tests.
* Concurrency tests.
* Retry tests.
* Recovery tests.
* Idempotency tests.

Node.js Tests

* Adapter tests.
* Session lifecycle tests.
* Connection state tests.
* Message serialization tests.
* Event processing tests.
* Mock-based integration tests.

Never inspect package internals to write tests.

Frontend Tests

* Component tests.
* Form tests.
* Navigation tests.
* Responsive tests.
* Permission tests.
* Realtime synchronization tests.

Critical Campaign Tests

Test:

1. First recipient is dispatched immediately when the worker becomes ready.
2. The next recipient respects the configured interval.
3. A 15-second interval is not applied before campaign startup.
4. Different devices have independent intervals.
5. Different campaigns do not accidentally share scheduler state.
6. Pausing prevents new dispatches.
7. Resuming restores the correct scheduling state.
8. Cancelling prevents further eligible dispatches.
9. Process restart preserves progress.
10. Duplicate recipients are prevented.
11. Duplicate dispatch is prevented.
12. Failed messages follow safe retry rules.
13. Opted-out contacts are excluded.
14. Real-time progress matches persisted records.

End-to-End Tests

Complete workflow:

1. Register user.
2. Create tenant.
3. Connect WhatsApp device.
4. Authenticate with QR.
5. Create API key.
6. Import contacts.
7. Create campaign.
8. Configure per-recipient interval.
9. Preview campaign.
10. Start campaign.
11. Observe real-time progress.
12. Pause campaign.
13. Resume campaign.
14. Complete campaign.
15. Inspect recipient logs.
16. Receive webhook events.
17. Export report.
18. Inspect analytics.

Use mocked WhatsApp connections in CI.

Real WhatsApp integration tests must be controlled and explicitly authorized.

⸻

24. DEVELOPER EXPERIENCE AND SDK

Build a complete developer portal.

Features:

* API documentation.
* Interactive API explorer.
* API key management.
* Request examples.
* Response examples.
* Error codes.
* Rate-limit documentation.
* Webhook documentation.
* Authentication documentation.
* Integration guides.

Generate OpenAPI 3.x specification from the actual implemented API contract.

Provide SDKs:

* JavaScript / TypeScript.
* PHP.
* Python where practical.

SDK capabilities:

* Authentication.
* Device management.
* Sending messages.
* Campaign management.
* Contact management.
* Webhook configuration.
* Error handling.
* Request IDs.
* Timeout configuration.

⸻

25. PROJECT STRUCTURE

Use a modular monorepo.

Suggested structure:

whatsapp-platform/
│
├── apps/
│   ├── dashboard/
│   └── laravel-core/
│
├── services/
│   ├── rust-gateway/
│   ├── rust-campaign-scheduler/
│   ├── rust-workers/
│   └── whatsapp-engine/
│       └── src/
│           ├── adapters/
│           │   └── elaina-baileys.adapter.ts
│           ├── services/
│           ├── events/
│           ├── sessions/
│           ├── controllers/
│           └── types/
│
├── packages/
│   ├── api-contracts/
│   ├── shared-types/
│   └── sdk/
│
├── infrastructure/
│   ├── docker/
│   ├── nginx/
│   ├── scripts/
│   └── monitoring/
│
├── docs/
│   ├── ARCHITECTURE.md
│   ├── DATABASE.md
│   ├── API.md
│   ├── SECURITY.md
│   ├── DEPLOYMENT.md
│   ├── BAILEYS_API_REFERENCE.md
│   └── BAILEYS_LIMITATIONS.md
│
├── tests/
│
├── DEVELOPMENT_PLAN.md
├── docker-compose.yml
├── .env.example
└── README.md

Adjust the structure when technically justified.

Do not create unnecessary abstractions.

⸻

26. VPS DEPLOYMENT

Target environment:

Ubuntu Linux VPS.

Use Docker Compose for production deployment.

Services:

* Nginx.
* Next.js.
* Laravel.
* Rust Gateway.
* Rust Campaign Scheduler.
* Rust Workers.
* Node.js WhatsApp Engine.
* PostgreSQL.
* Redis.
* Object storage where required.
* Realtime server.

Provide:

* Dockerfiles.
* Production Docker Compose.
* Development Docker Compose.
* Nginx configuration.
* SSL setup.
* Environment templates.
* Database migrations.
* Queue worker configuration.
* Service restart policies.
* Health checks.
* Backup scripts.
* Log rotation.
* Deployment scripts.
* Recovery procedures.

Do not expose PostgreSQL, Redis, or internal service ports publicly.

Ensure services recover after VPS reboot.

Document deployment and rollback procedures.

⸻

27. DOCUMENTATION

Create complete documentation.

Required files:

* README.md
* ARCHITECTURE.md
* DEVELOPMENT_PLAN.md
* DATABASE.md
* API.md
* SECURITY.md
* DEPLOYMENT.md
* DEVELOPMENT.md
* CONTRIBUTING.md
* TROUBLESHOOTING.md
* BAILEYS_API_REFERENCE.md
* BAILEYS_LIMITATIONS.md

Also provide:

* OpenAPI specification.
* Database ERD.
* Service communication diagrams.
* Campaign scheduling diagrams.
* Queue lifecycle diagrams.
* Webhook verification examples.
* SDK examples.
* VPS installation guide.

Documentation must match actual implementation.

⸻

28. DEVELOPMENT EXECUTION STRATEGY

IMPORTANT:

Do not attempt to generate the entire application in one uncontrolled coding operation.

Build phase by phase.

Before implementation:

1. Inspect the existing project repository.
2. Identify existing application files.
3. Review available documentation.
4. Read the official Elaina Baileys documentation only.
5. Create architecture documentation.
6. Define service boundaries.
7. Define API contracts.
8. Define database schema.
9. Define campaign scheduling semantics.
10. Define realtime event contracts.
11. Define security boundaries.
12. Create DEVELOPMENT_PLAN.md.

PHASE 1 — Foundation

* Monorepo.
* Development environment.
* Docker.
* Laravel.
* Next.js.
* Rust workspace.
* TypeScript WhatsApp Engine.
* PostgreSQL.
* Redis.
* Configuration.

PHASE 2 — WhatsApp Documentation and Adapter

* Official documentation review.
* API reference.
* Limitations document.
* Adapter architecture.
* Documented authentication.
* Session management.
* Connection lifecycle.
* Integration tests.

Do not inspect node_modules internals.

PHASE 3 — Core Backend

* Authentication.
* Multi-tenancy.
* RBAC.
* Database migrations.
* API middleware.
* Audit logging.

PHASE 4 — Device Management

* Device creation.
* QR authentication.
* Connection status.
* Session persistence.
* Recovery.
* Realtime device updates.

PHASE 5 — Messaging Engine

* Message contracts.
* Rust gateway.
* Node.js adapter.
* Message queue.
* Outgoing messages.
* Incoming events.
* Status tracking.

PHASE 6 — Campaign System

* Campaign CRUD.
* Contact import.
* Audience segmentation.
* Message composer.
* Per-recipient delay.
* Per-device queues.
* Campaign scheduler.
* Pause/resume/cancel.
* Recipient tracking.
* Retry and recovery.

PHASE 7 — Realtime Infrastructure

* WebSocket.
* Private channels.
* Campaign progress.
* Message updates.
* Device updates.
* API logs.
* Queue monitoring.
* Reconnection synchronization.

PHASE 8 — Public REST API

* API keys.
* Device endpoints.
* Message endpoints.
* Campaign endpoints.
* Contact endpoints.
* Webhook endpoints.
* OpenAPI documentation.

PHASE 9 — Webhook System

* Event subscriptions.
* HMAC signatures.
* Delivery workers.
* Retry.
* Delivery logs.
* Dead-letter queue.

PHASE 10 — Customer Dashboard

* Overview.
* Device manager.
* Campaign manager.
* Contact manager.
* Inbox.
* Templates.
* Webhooks.
* API keys.
* API logs.
* Analytics.
* Settings.

PHASE 11 — Admin Dashboard

* Tenant management.
* Subscription plans.
* Billing.
* Usage limits.
* System monitoring.
* Audit logs.

PHASE 12 — Automation and SDK

* Workflow builder.
* Developer portal.
* SDKs.
* Integration examples.

PHASE 13 — Security and Testing

* Security review.
* Tenant isolation.
* Authorization.
* Performance tests.
* Queue stress tests.
* Scheduler tests.
* Recovery tests.
* End-to-end tests.

PHASE 14 — Production Deployment

* Production Docker setup.
* Nginx.
* SSL.
* Backups.
* Monitoring.
* Deployment scripts.
* Documentation.

At the end of each phase:

1. Run relevant tests.
2. Fix failures.
3. Review security implications.
4. Update documentation.
5. Update DEVELOPMENT_PLAN.md.
6. Record completed features.
7. Record remaining features.
8. Verify actual functionality.
9. Do not proceed with unresolved critical failures.

⸻

29. STRICT ENGINEERING RULES

These requirements are mandatory.

1. No fake functionality.
2. No fake production data.
3. No placeholder pages.
4. No TODO implementations.
5. No pseudocode in production modules.
6. No hardcoded credentials.
7. No fake success responses.
8. No simulated WhatsApp connection presented as real.
9. No invented Baileys APIs.
10. No undocumented Baileys operations.
11. No node_modules source inspection.
12. No reverse engineering.
13. No unimplemented buttons.
14. No empty API endpoints.
15. No duplicated business logic.
16. No insecure internal communication.
17. No tenant data leakage.
18. No ignoring failed tests.
19. No hiding implementation errors.
20. No unnecessary abstractions.
21. No gradient in any interface.
22. No fragile in-memory-only campaign scheduling.
23. No duplicate message dispatch.
24. No fabricated delivery confirmations.
25. No bypassing WhatsApp restrictions.
26. No sending to opted-out recipients.
27. No leaking credentials through logs.
28. No exposing internal service endpoints.

If a feature is blocked by a documented technical limitation, explain the limitation and implement a safe alternative.

Never pretend an unsupported feature works.

⸻

30. DEFINITION OF DONE

The project is complete only when all relevant acceptance criteria are verified.

Infrastructure

* All services start successfully.
* Database migrations execute.
* Docker deployment works.
* Health checks work.
* Recovery procedures work.

Authentication

* Registration works.
* Login works.
* RBAC works.
* Tenant isolation is verified.

WhatsApp

* Actual documented authentication works.
* Actual device connection works.
* QR workflow works when supported.
* Session persistence works.
* Real outgoing messages work.
* Incoming events work.
* Unsupported capabilities are documented.

Campaign

* Campaign creation works.
* Contact import works.
* Audience filtering works.
* Per-recipient delay works.
* First recipient dispatches immediately.
* Subsequent recipients respect configured delay.
* Per-device scheduling is independent.
* Pause works.
* Resume works.
* Cancel works.
* Restart recovery works.
* Duplicate dispatch is prevented.
* Real-time progress works.
* Recipient logs are accurate.

Realtime

* Device status updates.
* Campaign progress updates.
* Message events update.
* API monitoring updates.
* Webhook monitoring updates.
* Reconnection synchronization works.

API

* API authentication works.
* API key permissions work.
* Messaging endpoints work.
* Campaign endpoints work.
* Webhook endpoints work.
* OpenAPI documentation matches implementation.

Security

* Tenant isolation tests pass.
* Authorization tests pass.
* API secret protection works.
* Webhook SSRF protection works.
* Session credentials are protected.
* Consent and opt-out rules are enforced.

Dashboard

* All major pages work.
* Mobile responsiveness works.
* Dark mode works.
* No horizontal overflow.
* No gradient.
* No fake metrics.
* No inert controls.

Do not claim production readiness until the acceptance criteria have actually been verified.

⸻

31. FINAL EXECUTION INSTRUCTIONS

You are responsible for engineering the complete product.

Your priority order:

1. Correct architecture.
2. Real functionality.
3. WhatsApp integration correctness.
4. Campaign scheduling accuracy.
5. Real-time reliability.
6. Security.
7. Multi-tenant isolation.
8. Scalability.
9. Excellent UI/UX.
10. Developer experience.
11. Production deployment.
12. Maintainability.

Start by inspecting the existing project repository.

Read this entire prompt.

Read only the official Elaina Baileys documentation for WhatsApp package integration.

DO NOT INSPECT NODE_MODULES SOURCE CODE.

Create DEVELOPMENT_PLAN.md.

Define the architecture, contracts, database, scheduling model, and implementation phases.

Then begin implementing the actual platform phase by phase.

Do not stop after producing documentation, architecture diagrams, or frontend scaffolding.

Continue implementing, testing, fixing, and documenting until the actual acceptance criteria are satisfied.

When encountering a technical limitation:

* Explain the exact limitation.
* Reference the relevant official documentation.
* Do not invent an API.
* Do not inspect package internals.
* Implement a safe alternative where possible.
* Update the limitations document.

At the end of each phase, provide a concise engineering report:

* Completed features.
* Implemented files.
* Database changes.
* API changes.
* Tests executed.
* Test results.
* Known limitations.
* Remaining work.
* Next phase.

NEVER mark unfinished features as complete.

Build a real enterprise-grade WhatsApp API SaaS platform.

END OF MASTER PROMPT.
