# BAILEYS_LIMITATIONS.md

**Package:** `@rexxhayanasi/elaina-baileys@1.4.7`
**Purpose:** every capability gap, ambiguity, and unsupported feature that constrains this
platform, with the safe alternative actually implemented.
**Companion:** `docs/BAILEYS_API_REFERENCE.md` (what *is* documented).

Sources are the same three official documents: S1 (npm page), S2 (publisher README), S3
(`EXPERIMENTAL.md`). Nothing here is derived from reading package source.

---

## L0. The meta-limitation everything else inherits

The package is an **unofficial WhatsApp Web client**. S2 states it is not affiliated with,
authorized by, maintained by, sponsored by, or endorsed by WhatsApp or Meta, and instructs users
to comply with WhatsApp's Terms of Service. S2's account-health section goes further and states
plainly that bulk messaging through an unofficial client is **outside WhatsApp's Terms of
Service, regardless of recipient consent**, and that the authorized path for opt-in bulk
messaging is the WhatsApp Business Platform.

Consequences accepted by this platform, not worked around:

1. There is no service-level guarantee from WhatsApp. Sessions can be logged out, numbers can be
   limited or banned, and no amount of engineering changes that.
2. The platform therefore (a) enforces consent and suppression lists, (b) exposes the
   documented account-health signals as hard stops, (c) displays the ToS statement in the
   campaign UI, and (d) does **not** implement account rotation, warm-up heuristics, or
   detection evasion. Those are explicitly out of scope.
3. "Delivered" and "read" can only ever be reported when WhatsApp actually says so. See L4.

---

## L1. Authentication limitations

### L1.1 QR payload shape is unspecified

- **Gap.** S2's event table says `connection.update` carries "connection state, QR, pairing
  code, timelock reachout", but the **field name and payload shape** of the QR value are not
  documented anywhere in S1–S3. QR rotation/expiry is likewise not documented (the documented
  3-minute rotation applies to *pairing codes* only).
- **Impact.** The QR connection flow — which the prompt lists as a core device operation —
  cannot be implemented from documentation alone.
- **Safe alternative implemented.**
  1. Pairing-code authentication is the **primary, fully documented** flow and ships first.
  2. The QR path is gated behind ledger entry `O1` in `BAILEYS_API_REFERENCE.md` §11. Until that
     entry is closed by a controlled, explicitly authorized observation, `connect()` with
     `method: 'qr'` returns `422 unsupported_capability: qr_payload_shape_unspecified`.
  3. The device UI shows the pairing-code flow and, for QR, an explicit "QR flow pending
     verification against the installed engine version" state. **No placeholder or fake QR is
     ever rendered** — a fake QR is a fake success response.
- **Never done:** guessing a field name, reading the package to find it, or shipping a QR screen
  that silently does nothing.

### L1.2 Pairing-code constraints

- **Documented constraints** (S2): exactly 8 characters for a custom code; one pending code at a
  time (`409` + `secondsLeft`); codes rotate every 3 minutes; `rate-overlimit` (`429`) and
  `not-allowed` rejections; number must be international format (6–15 digits, no leading `0`).
- **Impact on UX.** A user cannot retry pairing in a tight loop, and a custom code must be
  exactly 8 chars.
- **Safe alternative.** The UI enforces the 8-char rule client-side and server-side, disables the
  button for `secondsLeft` after a `409`, and applies exponential backoff (60s → 5m → 15m) after
  a `429` with the documented reason shown. `not-allowed` is surfaced as "phone-number linking is
  not enabled for this account", with the documented manual fallback
  (WhatsApp → Linked Devices → Link with phone number).

### L1.3 `DisconnectReason` enum is only partially documented

- **Gap.** Only `DisconnectReason.loggedOut` is named in S2. The rest of the enum's members and
  their meanings are not documented.
- **Impact.** Precise per-code recovery (e.g. distinguishing "conflict/replaced" from
  "connection lost") cannot be built from documentation.
- **Safe alternative.** The adapter switches on `loggedOut` (documented) and treats every other
  code as "reconnectable with backoff", surfacing the raw numeric code to operators in the
  device event log. After `N` consecutive failures the device moves to `ERROR` and requires
  operator action. No code is assigned an invented meaning.

### L1.4 Session-store shapes differ per backend

- **Gap.** `clearAuth()`/`close()` are documented for the SQL/Mongo/Redis stores and
  `useSqliteAuthState`, but the multi-file and single-file stores return only
  `{ state, saveCreds }` — no documented `clearAuth`.
- **Impact.** Removing a session must not rely on a method that may not exist.
- **Safe alternative.** The engine owns the storage directory. "Reset session" calls
  `sock.logout()` (documented) and then deletes the engine-managed directory/file itself. It
  does not call an undocumented method.

### L1.5 Auth state is a full account credential

- **Documented warning** (S2): losing it means re-scanning; leaking it lets someone else use the
  account. Multi-file storage "writes many small files — a busy account produces thousands of
  pre-keys", and deleting them mid-session corrupts the session.
- **Impact.** Naive file storage is both a security risk and an operational hazard.
- **Safe alternative.** Per-device SQLite store (atomic writes, one artifact), inside an
  engine-managed directory, encrypted at rest with an engine-only key, never exposed over HTTP,
  never logged, never included in an export. Backups of the engine volume are encrypted
  separately from database backups.

### L1.6 The documented store owns a plaintext file while a session is live

- **Documented behaviour.** `useSqliteAuthState({ dbPath })` opens `dbPath` itself and keeps the
  handle for the life of the session. The README does not offer an option to hand the store an
  already-open handle, a custom key, or a passphrase.
- **Impact.** Application-level encryption of the auth database **cannot** cover a connected
  device: the documented store needs the file in plaintext on disk while it runs. Claiming
  "sessions are always encrypted at rest" would be false.
- **What the engine actually does.** The file lives in an engine-owned `0700` directory that is
  never served over HTTP and never logged. When a device is **not** connected the plaintext file
  is removed and replaced by an AES-256-GCM sealed counterpart (`session.db.enc`, key derived
  per device from `ENGINE_SESSION_KEY` via HKDF-SHA256), so idle credentials are encrypted at
  rest and a truncated or edited sealed file fails authentication rather than yielding a
  half-valid credential. A failed open is a hard error: the engine never silently starts a fresh
  session, because that would unlink the user's device without anyone asking.
- **Verified failure mode.** Tests cover: no plaintext remains after sealing; a byte-identical
  restore; wrong-key open refuses; a device id that could escape the data directory is rejected.

---

## L2. Connection lifecycle limitations

| # | Gap | Impact | Safe alternative |
|---|---|---|---|
| L2.1 | Only `connection === 'open'` and `'close'` are documented; intermediate states (if any) are not | Cannot render a precise "connecting…" substate from engine events | `INITIALIZING` is set when the engine starts the socket, not inferred from an event; only `'open'` promotes to `CONNECTED` |
| L2.2 | Reconnection is **not** automatic — S2's example calls `startSock()` again from the handler | A dropped connection stays dropped unless the app reconnects | The engine owns a supervisor with exponential backoff + jitter, a max-attempt policy, and a circuit breaker per device; it never relies on the socket to reconnect itself |
| L2.3 | No documented "connected since" or uptime field | Cannot read uptime from the engine | Engine records `connected_at` itself when it sees `'open'` |
| L2.4 | No documented graceful-shutdown contract | Unclear whether `end()` flushes pending sends | The engine drains its own in-flight command queue **before** calling `end()`, and marks any still-unresolved command `UNKNOWN` |
| L2.5 | Multiple sockets on one auth state are not documented as safe | Two engine replicas on the same device could corrupt the session | Structural: one device is owned by exactly one engine worker via a Redis lease (`engine:device:{id}`); a second worker refuses to open the socket |
| L2.6 | No documented behaviour for `logout()` while messages are in flight | Possible ambiguity at logout | The engine stops accepting commands, drains, records unresolved attempts as `UNKNOWN`, then logs out |

---

## L3. Message-type limitations

S2 lists **115** message content keys and states that **31** are wrappers carrying no content.
It gives explicit `sendMessage` examples for only a subset. The rest are named but their send
shape is not documented.

### L3.1 Documented and used

Text, image, video, document, location, poll, album, image+video pair, mentions, group mentions,
forwarded-from-channel, status broadcasts, and the `MB`-builder interactive types.

### L3.2 Named but send-shape unspecified → **not exposed**

| Type | Documented status | Platform treatment |
|---|---|---|
| `stickerMessage` / `lottieStickerMessage` / `audioStickerMessage` | listed as message types; no send example. S2 states `audioStickerMessage` and `stickerMessage.audioMessage` are decodable but **nothing renders them** and they should be treated as "fields to recognize, not to send" | Not exposed; inbound only recorded as `UNSUPPORTED_TYPE` |
| `contactMessage`, `contactsArrayMessage` | listed as message types; **no `sendMessage` example** anywhere in S2 (they appear only in the inbound parse table) | Not exposed; capability error `send_contact` |
| `reactionMessage` / `encReactionMessage` | listed; reaction *events* are documented but the send shape is not | Not exposed as a send; reactions are received and displayed |
| `ptvMessage`, `eventMessage`, `musicMessage`, `stickerPackMessage`, `liveLocationMessage` | listed only | Not exposed |
| `templateMessage`, `highlyStructuredMessage` | listed only | Not exposed |
| Payments (`sendPaymentMessage`, `requestPaymentMessage`, `splitPayment*`, `invoiceMessage`, `orderMessage`, `productMessage`) | listed; `splitPayment` has an example but is a Meta-side feature gated per account | Not exposed |
| AI-Rich / A2UI / mini-app / embedded-screen (`richResponseMessage`, `AIRich`, A2UI, HTML mini apps) | documented with extensive examples, but S3 marks most as **Derived** and S2 states rich cards depend on app version, protocol, rollout and message-type compatibility | Not exposed |
| Calls / VoIP / screen share | documented | Out of scope |

**Rationale.** The prompt's rule is "only expose capabilities actually supported by the official
documentation". A type that is *listed* but has no documented send shape is not a documented
capability — it is a name. Exposing it would require guessing, and guessing is exactly what the
documentation-only policy forbids. The composer's type list is generated from
`BAILEYS_API_REFERENCE.md` §6.1, so this can never drift.

### L3.3 Documented but renders as unsupported

| Feature | Documented finding |
|---|---|
| View-once **text** | S2: the payload is byte-identical to what the official client writes, and it still renders "you received a message your version of WhatsApp doesn't support" on a measured 2.26.34 device. S2's verdict: "treat as unavailable until a device proves otherwise." |
| Poll settings `hideVoter`, `canAddOption`, `endDate` | S2: gated **per receiving account**. If the receiver's flag is off, the *entire poll* renders as unsupported, not just the setting. `canAddOption` is the least available — WhatsApp Web has no send gate for it at all. |
| Album-level `caption` | S2: deliberately opt-in because the Web proto has no such field; setting it is a wire fingerprint distinguishing this client. |
| Image+video pair | S2: linking via `associationType: MOTION_PHOTO`, rendering depends entirely on the receiving client. |
| Status text fonts | S2: eight font values are validated, but WhatsApp Web has **no font-family mapping** for any of them — styled on phone, plain on Web. |

**Platform treatment:** view-once text is not offered. Album-level caption is not exposed, and an
album must carry ≥ 2 items (documented). The image+video pair is not exposed as a campaign type.
Status text fonts are not exposed (the platform does not post statuses in this phase).

**Polls — documented send shape, deliberately not exposed yet.** S2 §Polling gives the exact
`sendMessage` shape (`poll: { name, values, selectableCount, hideVoter?, canAddOption?, endDate? }`),
so a poll send *is* a documented capability. It is **not** in `SUPPORTED_SEND_TYPES` for a different
reason: every one of those settings except `selectableCount` is gated on the **receiver's** account
flags, and when a flag is off the whole poll degrades to an "unsupported message" placeholder on
their device (documented above). Exposing it as a normal campaign type would let an operator send
campaigns that silently arrive as placeholders for some recipients. It is therefore deferred to the
composer work in a later phase, where it can be labelled experimental per L3.3, rather than
advertised now as a reliable send type.

**Album — documented send shape, not exposed in this phase.** S2 §Pesan Album documents
`album: [ { image|video: { url }, caption? }, … ]` with a per-album caption. It is a documented
capability; it is left out of Phase 2's adapter surface because no platform feature sends albums
yet, and an untested send path is worse than an absent one. Recorded here so the mapping is not
lost.

**Audio (voice notes and `song`) — documented send shape, not exposed in this phase.** S2 shows
`sendMessage(jid, { audio: { url }, mimetype, ptt? })` and a `song: { audio, artwork, title,
author }` variant that adds a card. It is a documented capability, so it is **not** in the
"undocumented" table above; it is deferred for these documented reasons:
- A voice note must be **opus in an Ogg container**; S2 states nothing transcodes, and handing an
  mp3 to `ptt: true` produces a log warning and a bubble that may not play.
- The `song` variant rides on `externalAdReply`, and S2 states a receiving consumer account with
  the emphasis prop active **discards the entire audio message**, not just the artwork.
Those are recipient-dependent rendering hazards, not transmission gaps. A later phase that adds
audio must surface both warnings, which is why it is not silently enabled here.

### L3.4 Message content requires normalization

- **Gap.** `message.conversation` is empty for 31 wrapper types; nested wrappers can be up to
  three deep. S2 documents `normalizeMessageContent` unwrapping up to five layers.
- **Impact.** A naive reader silently drops ~27% of message types.
- **Safe alternative.** The engine normalizes every inbound message before classification and
  records the outer key as `wrapper_type` for diagnostics. Reading `conversation` directly is
  forbidden by lint rule in the engine.

### L3.5 Quoting a non-readable message

- **Documented behaviour.** Quoting a message with no readable content (failed decryption,
  store that kept the key and dropped the body, hand-built `{key}`) previously threw
  `Cannot read properties of undefined (reading 'undefined')` on **every** send in that chat,
  making the bot silent there. Current versions log once and send without the quote.
- **Impact.** A reply in a chat with an undecryptable message may silently lose its quote.
- **Safe alternative.** The engine checks
  `getContentType(normalizeMessageContent(msg.message))` before passing `quoted`, and if the
  message is not quotable it either sends without the quote (documented behaviour) or refuses,
  according to a per-tenant setting. It never relies on the package's internal fallback.

---

## L4. Delivery-status limitations (the most consequential gap)

| # | Gap | Impact | Safe alternative |
|---|---|---|---|
| L4.1 | `sendMessage` resolving means the message was handed to the socket and produced a `WebMessageInfo` with a key. S2 does not state that this is a server acknowledgement, nor that it implies delivery. | `SENT` is the strongest fact obtainable synchronously | Platform records `SENT` **only** on `sendMessage` resolve, and never advances further from it |
| L4.2 | `messages.update` is documented as carrying "status, edits, poll updates" but the **field-level shape and the status values are not documented** | Cannot map to `DELIVERED`/`READ` from docs | Ledger entry `O4`; until closed, `DELIVERED`/`READ` are never set from this event |
| L4.3 | `message-receipt.update` is documented as "sent/read receipts" with **no payload shape** | Same | Ledger entry `O3`; same |
| L4.4 | `sendReceipt`/`sendReceipts` are documented for *sending* receipts, not for observing the peer's | Cannot self-verify delivery | Not used for status inference |
| L4.5 | No documented API to query "was message X delivered?" by id | Reconciliation cannot confirm a delivery state | The platform's reconciliation can only confirm **sent-or-not**, not delivered-or-not. Delivery confirmation arrives asynchronously (or not at all). |

**Net effect, stated plainly:** until O3/O4 close, the campaign status ladder in production is
`QUEUED → PROCESSING → SENT → (DELIVERED → READ only if and when documented receipt events are
observed and mapped)`, with `FAILED`, `SKIPPED`, `CANCELLED`, `UNKNOWN` alongside. The
dashboard's "delivered" and "read" columns show `—` rather than `0` while unmapped, and the
campaign statistics endpoint reports `delivered: null, delivered_supported: false`. This is the
honest representation and it satisfies "do not treat SENT as DELIVERED" structurally rather than
by convention.

---

## L5. Account-health and rate limits

| # | Gap | Impact | Safe alternative |
|---|---|---|---|
| L5.1 | The new-chat quota is a **thread** quota (`INDIVIDUAL_NEW_CHAT_THREAD`), not a message count; only *starting* a chat with a never-messaged number consumes it | A campaign to existing contacts may consume none; a campaign to new numbers consumes one per recipient | Preview shows "new-chat quota impact: N recipients are new threads" so the estimate is honest |
| L5.2 | No documented per-account messages-per-second limit | The platform cannot know a "safe" rate | Per-device interval is user-configured with a conservative floor (default 15s) and a documented minimum; the platform never claims a rate is "safe" |
| L5.3 | No documented rate limit for `onWhatsApp` | Batch verification could throttle or fail | Batch verification is capped (default 50 per call, 1 call per 5s per device) and results are cached; failures are recorded as `unverified`, never as `not_registered` |
| L5.4 | `SECOND_WARNING` is the last state before the cap lands (documented) | Ignoring it risks a cap or block | The lane pauses on `warned`, not only on `capped` |
| L5.5 | Health signals reduce but do not prevent enforcement (documented) | No guarantee | Stated in the UI; the platform does not present these as a compliance mechanism |

---

## L6. Media limitations

| # | Gap | Impact | Safe alternative |
|---|---|---|---|
| L6.1 | Media sending requires an optional image library; without one it throws `No image processing library available` | A misconfigured deployment breaks media sends at runtime | `sharp` is installed and `hasOptionalMedia('sharp')` is probed at startup; the capability is advertised in the engine's capability document; media sends are refused with a clear error if absent |
| L6.2 | Buffer input is not documented for `sendMessage` (examples use URLs and local paths) | Streaming a buffer directly is unproven | Engine writes the object to a temp file and passes a path; the temp file is removed in a `finally` |
| L6.3 | Inbound media retrieval is not documented as a callable API | Cannot re-download a received image on demand | The platform stores inbound media **metadata** and only exposes a media URL where the documented surface supplies one. It never fabricates a URL or claims a download is available |
| L6.4 | Media expiry / re-download (`Mengambil Ulang Media Kedaluwarsa`) is documented for business catalog media, not for chat media | Cannot promise "download again later" | UI labels media as available only while the engine reports it |
| L6.5 | Album requires ≥ 2 items; imgvid only activates when `jid` is not an array and both `image` and `video` are present | Silent behaviour differences | The composer validates item counts before enabling the option |

---

## L7. Group, channel and community limitations

| # | Gap | Impact | Safe alternative |
|---|---|---|---|
| L7.1 | Group sender-key delivery can silently fail for one device, making the bot invisible in one group (documented troubleshooting) | Inconsistent group behaviour | The engine watches for the documented warning class and calls `resetGroupSenderKey(groupJid)` as a documented, safe repair, reading the `cleared` count as the diagnosis (documented: `cleared: 0` means sender keys are not the cause) |
| L7.2 | Group metadata must be supplied for some sends; `cachedGroupMetadata` is the documented hook | Extra round trips | The engine supplies `cachedGroupMetadata` from its own cache |
| L7.3 | Newsletter/channel posting is gated by account capabilities (`CHANNEL_STATUS_PRODUCER`, `channel_status_creation`) — S3 marks channel status posting **Live (partly)**: the server acks and discards without the capability | Posting may silently not appear | Channel *posting* is not exposed. Channel *reading* is. If posting is ever added, it must first check `newsletterAdminCapabilities` |
| L7.4 | 21 MEX operations are unmodelled; they arrive as `mex.notification` with unobserved payloads (S3: **Offline**) | New WhatsApp features appear as opaque notifications | The engine logs `mex.notification` with its operation name and ignores unknown payloads; it never interprets them |

---

## L8. Package and runtime limitations

| # | Gap | Impact | Safe alternative |
|---|---|---|---|
| L8.1 | ESM-only (`"type": "module"`); `require()` does not work | Engine must be ESM | Engine is `"type": "module"`, TypeScript `module: nodenext`, no CJS interop |
| L8.2 | `engines.node >= 20`, enforced by a `preinstall` script (S2: older versions are rejected at install) | Node 18 deployments fail at install | Docker base image pinned to Node 22 LTS |
| L8.3 | The entry point moved between versions (`lib/index.js` at 1.0.x → `src/index.js` at 1.4.x) and the dependency set changed substantially | A floating version range can break the build | Version pinned exactly (`1.4.7`); upgrades are a reviewed change (§13 of the API reference) |
| L8.4 | Optional peer dependencies vary (`jimp` was dropped from peerDeps at 1.4.x; `better-sqlite3` appeared at 1.1.0) | Media/session features can break on a version bump | Explicitly install `sharp` and `better-sqlite3`; the startup capability probe fails loudly if absent |
| L8.5 | `preinstall` runs `node ./engine-requirements.js` | An install-time script executes | Accepted: it is a documented engine check, and the package is installed from the registry with a pinned version and a recorded integrity hash. Lockfile committed; `npm ci` in CI |
| L8.6 | 8 internal TTL caches, unbounded-by-default behaviour changed to a `DEFAULT_CACHE_MAX_KEYS` cap of 20 000 | Cache pressure on very large accounts | Engine leaves caches at defaults; it does not pass custom caches (documented as optional) |
| L8.7 | In-memory `makeInMemoryStore` grows unbounded with traffic (documented) | Memory leak on long-lived processes | The engine does **not** use `makeInMemoryStore`. It keeps only its own bounded outgoing-message journal for `getMessage` |

---

## L9. Address-model limitations (LID vs PN)

- **Documented.** New WhatsApp protocol versions may address users by **LID** (`…@lid`) instead
  of phone JID (`…@s.whatsapp.net`). S2 warns explicitly: LID and PN are two addresses for the
  same account **only** when WhatsApp supplies the mapping — never fabricate a PN by swapping the
  suffix.
- **Impact.** A contact keyed only by phone number may not match an inbound LID-addressed
  message; naive suffix rewriting corrupts identity.
- **Safe alternative.**
  1. The platform stores `remote_jid` and, when present, `remote_jid_alt` /
     `participant_alt` separately on `messages` and `conversations` (already in `DATABASE.md`).
  2. Contact resolution prefers a PN match, falls back to an observed `lid-mapping.update`, and
     otherwise creates a provisional contact keyed by the LID with `phone_e164 = NULL` pending
     mapping. It never invents a phone number.
  3. Campaign audiences are built from `phone_e164`, so a LID-only contact is excluded from
     campaigns with an explicit "address not resolvable" reason rather than being skipped
     silently.

---

## L10. Capabilities deliberately not implemented

Each is a documented-or-unproven area the platform refuses to expose rather than fake:

| Capability | Why not |
|---|---|
| QR login (until O1 closes) | payload shape undocumented |
| Sticker, audio, contact, reaction **sends** | send shape undocumented |
| AI-Rich cards, A2UI, mini apps, embedded screens | S3 mostly `Derived`; S2 warns rendering varies per client |
| Status/story broadcasting | outside the platform's remit and heavily gated |
| Calls, VoIP, screen share, group calls | outside the platform's remit |
| Channel posting, channel statuses, paid partnership | capability-gated; S3 marks posting "Live (partly)" with the server discarding without the capability |
| Payments, split payments, catalog, orders | Meta-side gated features |
| Scheduled messages (`conditionalRevealMessage`) | S2 states **all** gates are off by default in the shipped client and the server may reject or ignore the request; the platform schedules on **its own** side instead (that is what the Rust scheduler is for) |
| View-once text | documented as rendering unsupported |
| Message editing/deletion via protocol messages | no documented `sendMessage` shape; `MB` edit path is rich-message-specific |
| `relayMessage` and hand-built protobuf | only used in the README for experimental features |
| Account rotation / warm-up / ban evasion | forbidden by the prompt and by ethics |

---

## L11. How a limitation is handled (the standing procedure)

When a feature turns out to be blocked:

1. **Name the exact limitation** and quote the official source (`S1`/`S2`/`S3` section).
2. **Do not invent an API, do not inspect the package.** No `node_modules` reading, no grep over
   `lib/`, no IDE "go to definition" into the package, no sub-agent doing it either.
3. **Mark it `UNVERIFIED`** in `BAILEYS_API_REFERENCE.md` and add an entry here.
4. **Implement a safe alternative** — a capability error, a disabled UI affordance with a real
   explanation, or a documented fallback path.
5. **Never ship a placeholder that looks like it works.** No fake QR, no fake delivery status, no
   fabricated statistic, no button that does nothing.
6. **Re-open the entry** if a later package version documents the capability; close it only after
   the adapter tests pass and the API reference is updated.

---

## L12. Summary table — feature → status → behaviour

| Feature | Status | Platform behaviour |
|---|---|---|
| Text send | Documented | Full support |
| Image / video / document send | Documented | Full support (requires `sharp`) |
| Location send | Documented | Full support |
| Poll send | Documented (settings gated) | `selectableCount` only; others experimental |
| Album send | Documented | Supported, ≥ 2 items |
| Interactive buttons / list / carousel | Documented (builder) | Supported, marked best-effort |
| Pairing-code login | Documented | Primary auth flow |
| QR login | Shape unspecified | **Blocked** until O1 |
| Session persistence | Documented | Per-device SQLite, encrypted |
| Reconnect | Manual (documented example) | Engine supervisor with backoff |
| Incoming messages | Documented | Full support + normalization |
| Delivery / read status | Shape unspecified | **Stops at SENT** until O3/O4 |
| Number verification | Documented | Explicit, rate-limited action |
| Account health signals | Documented | Hard safety stops |
| Groups (read/send) | Documented | Supported |
| Channel reads | Documented | Supported |
| Channel posting | Capability-gated | Not exposed |
| Sticker / audio / contact / reaction send | Shape unspecified | **Not exposed** |
| AI-Rich / A2UI / mini apps | Mostly `Derived` | Not exposed |
| Scheduled messages (package feature) | Gates off by default | Not used; platform schedules itself |
| Calls / VoIP | Documented | Out of scope |
| Payments / catalog | Gated | Out of scope |
