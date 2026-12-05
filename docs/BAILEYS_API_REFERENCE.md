# BAILEYS_API_REFERENCE.md — `@rexxhayanasi/elaina-baileys`

**Purpose:** the single authoritative record of every Elaina Baileys operation this platform is
allowed to use, with its documented signature, the official source that establishes it, and its
verification status.

**Sources consulted (official only):**

| ID | Source |
|---|---|
| `S1` | npm package page — `https://www.npmjs.com/package/@rexxhayanasi/elaina-baileys` |
| `S2` | Publisher README shipped with the package (`README.md` in the published tarball, reproduced as the npm `readme` field) |
| `S3` | `EXPERIMENTAL.md`, shipped with the package and linked from the README, which assigns an explicit verification level to each reconstructed feature |
| `S4` | npm registry metadata for the package (`package.json` fields: `main`, `types`, `type`, `engines`, `exports`) — package-manager metadata, not implementation source |

**Not consulted, and must never be consulted:** `node_modules/**` contents, compiled `lib/` or
`src/` modules, `.d.ts` bodies beyond what the README reproduces, private methods, undocumented
exports, package internals via IDE navigation, or any third-party blog/fork/snippet.

**Installed baseline:** `@rexxhayanasi/elaina-baileys@1.4.7` (latest at time of writing),
ESM-only (`"type": "module"`), `engines.node >= 20` (README recommends 22+, and 24 for the
package's own development). Import with `import`, never `require()`.

---

## 0. Verification legend

| Status | Meaning |
|---|---|
| **DOCUMENTED** | Named in S2 with a usage example or an explicit option/event table entry. Safe to use as documented. |
| **DOCUMENTED / LEVEL: LIVE** | S3 states the feature was executed against WhatsApp's servers and answered as expected. |
| **DOCUMENTED / LEVEL: OFFLINE** | S3 states the stanza/proto/parser was verified locally but never sent to a server. Usable, but the server's response is unproven. |
| **DOCUMENTED / LEVEL: DERIVED** | S3 states the shape was taken from the WhatsApp Web bundle with no execution at all. Treat as experimental. |
| **DOCUMENTED / SHAPE UNSPECIFIED** | The operation is named in S2 but its payload/return shape is not documented. The platform may call it, but must **not** assume a shape — it must be determined by controlled observation and recorded here before use. |
| **UNVERIFIED** | Not established by any official source. **Must not be used.** The adapter returns an explicit unsupported-capability error instead. |

The adapter (`services/whatsapp-engine/src/adapters/elaina-baileys.adapter.ts`) carries this
same classification as a compile-time table; an operation with status `UNVERIFIED` cannot be
referenced by any other module because the adapter exposes no method for it.

---

## 1. Package surface

### 1.1 Entry points

| Item | Value | Source |
|---|---|---|
| Package name | `@rexxhayanasi/elaina-baileys` | S1/S2 |
| Version baseline | `1.4.7` | S4 |
| Module system | ESM (`"type": "module"`) | S4, S2 |
| `main` | `src/index.js` | S4 |
| `types` | `src/index.d.ts` | S4 |
| Node engine | `>= 20` (recommend 22+, 24 for dev) | S4, S2 §Kebutuhan |
| License | MIT | S4 |
| Default export | `makeWASocket` | S2 §Impor |
| Optional peer deps | `sharp`, `@napi-rs/image`, `jimp` (image processing); `fluent-ffmpeg` (video frames); `better-sqlite3`, `pg`, `mysql2`, `mongodb`, `ioredis`, `link-preview-js` (session/preview backends) | S4, S2 §Paket Media Opsional |

Documented import example (S2 §Impor):

```js
import makeWASocket, {
  useMultiFileAuthState,
  DisconnectReason,
  Button,
  ButtonV2,
  Carousel,
  AIRich,
  Toolkit,
  MessageBuilder,
  MB
} from '@rexxhayanasi/elaina-baileys'
```

Documented "useful exports" list (S2 §Ekspor Yang Berguna):

```
makeWASocket, useMultiFileAuthState, useSingleFileAuthState, useSqliteAuthState,
usePostgresAuthState, useMySQLAuthState, useMongoAuthState, useRedisAuthState,
useNekoDBAuth, makeCacheableSignalKeyStore, makeInMemoryStore, DisconnectReason,
jidDecode, jidEncode, jidNormalizedUser, generateWAMessageFromContent,
prepareWAMessageMedia, Button, ButtonV2, Carousel, AIRich, Toolkit,
MessageBuilder, MB, MESSAGE_BUILDER_VERSION, TTLCache
```

> Any export **not** in this list is `UNVERIFIED`. The adapter must not import it, even if
> TypeScript would allow it.

### 1.2 Optional-media capability probe

| Operation | Signature | Status | Source |
|---|---|---|---|
| `hasOptionalMedia` | `hasOptionalMedia(name: 'sharp' \| 'fluent-ffmpeg') => Promise<boolean>` | DOCUMENTED | S2 §Paket Media Opsional |

Used at engine startup to decide whether media sends are available. If absent, the engine
reports `media: false` in its capability document and media sends return
`unsupported_capability` rather than throwing at send time.

---

## 2. Socket creation

### 2.1 `makeWASocket`

| | |
|---|---|
| Signature (as documented) | `makeWASocket(config: SocketConfig) => WASocket` |
| Status | **DOCUMENTED** |
| Source | S2 §Koneksi Dasar, §Opsi socket |

Documented `SocketConfig` keys and defaults (S2 §Opsi socket) — complete list as published:

| Option | Default | Documented meaning |
|---|---|---|
| `auth` | — | **Required.** Auth state from one of the session stores (§3). |
| `logger` | pino instance | Any pino-compatible logger. |
| `version` | pinned WA Web version | Protocol version the socket claims. |
| `browser` | `['Mac OS','Chrome','14.4.1']` | Name shown in Linked Devices. |
| `markOnlineOnConnect` | `true` | Set `false` so phone notifications still work. |
| `syncFullHistory` | `true` | Request full history, not just the recent slice. |
| `shouldSyncHistoryMessage` | `() => true` | Per-batch history decision. |
| `shouldIgnoreJid` | `() => false` | Drop events from matching jids before emission. |
| `getMessage` | `async () => undefined` | Supply old messages so the socket can answer resend requests. |
| `cachedGroupMetadata` | `async () => undefined` | Reuse your own group metadata cache. |
| `emitOwnEvents` | `true` | Emit events for actions this device performs. |
| `AnchorGuard` | `false` | Enable the separate anti-crash guard package. |
| `AnchorGuardConfig` | `{}` | Options forwarded to AnchorGuard. |
| `fireInitQueries` | `true` | Run initial queries (props, blocklist, privacy). |
| `generateHighQualityLinkPreview` | `true` | Larger link-preview thumbnails. |
| `linkPreviewImageThumbnailWidth` | `192` | Thumbnail width. |
| `connectTimeoutMs` | `20000` | Socket handshake give-up. |
| `keepAliveIntervalMs` | `15000` | Ping interval. |
| `defaultQueryTimeoutMs` | `60000` | IQ query give-up. |
| `countryCode` | `'US'` | Country hint sent at registration. |
| `patchMessageBeforeSending` | identity | Last chance to rewrite a message before relay. |
| `enableAutoSessionRecreation` | `true` | Rebuild Signal sessions after repeated failures. |
| `enableRecentMessageCache` | `true` | Keep recent outgoing messages for resend requests. |
| `appStateMacVerification` | `{patch:false, snapshot:false}` | App-state MAC verification. |
| `waWebSocketUrl` | WA Web endpoint | Override socket URL. |
| `customUploadHosts` | `[]` | Extra media upload hosts. |
| `inlineSenderKeyDistribution` | `true` | Carry SKDM inside each group message. |
| `transactionOpts` | `{maxCommitRetries:10, delayBetweenTriesMs:3000}` | App-state transaction retry policy. |
| `options` | `{}` | Axios options for HTTP requests (proxy, timeout, headers). |
| `makeSignalRepository` | built-in | Replace the Signal storage implementation. |

Additional documented retry/pairing options (S2 §Opsi percobaan ulang dan pairing):

| Option | Default | Meaning |
|---|---|---|
| `maxMsgRetryCount` | `3` | Decryption retry requests per incoming message. |
| `retryRequestDelayMs` | `250` | Delay before asking the sender to re-encrypt. |
| `maxRetryQueueSize` | `64` | Cap on concurrently queued retry messages (a safety valve, not a throughput knob). |
| `ackRetryDelayMs` | `750` | Delay before resending after a retryable nack. |
| `maxAckRetryCount` | `3` | Resend attempts after a retryable nack. |
| `pairingCodeTimeoutMs` | `180000` | Pairing-code lifetime. |

**Platform usage:** the engine passes `auth`, `logger`, and a deliberately conservative set:
`markOnlineOnConnect: false` (preserve phone notifications), `syncFullHistory: false`
(a messaging platform does not need full history; reduces memory and sync load),
`getMessage` wired to the engine's own outgoing-message journal (so resend requests resolve),
`connectTimeoutMs`, `keepAliveIntervalMs`, `defaultQueryTimeoutMs`, and `browser`. Every other
option is left at its documented default. The engine does **not** set `AnchorGuard` (separate
package, out of scope) and does **not** set `waWebSocketUrl`, `makeSignalRepository`,
`patchMessageBeforeSending`, or `customUploadHosts`.

### 2.2 `sock.ev` — event emitter

| Operation | Status | Source |
|---|---|---|
| `sock.ev.on(eventName, handler)` | **DOCUMENTED** | S2 §Koneksi Dasar, §Event |
| `sock.ev.process(handler)` | **DOCUMENTED** — receives one object per flush instead of one callback per event | S2 §Event |

The engine uses `sock.ev.process` as the primary intake (one batch per flush, which prevents a
history-sync burst from flooding the event pipeline) and `sock.ev.on('creds.update', saveCreds)`
as the one mandatory direct subscription.

### 2.3 Socket identity and lifecycle

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.user` | object; `sock.user.id` is the account's own JID | **DOCUMENTED (used in example)** | S2 §API Pesan WhatsApp Modern (`fromMe: context.participant === sock.user.id`) |
| `sock.logout()` | `Promise<void>` — **unlinks the device on WhatsApp's side**, stored credentials become useless | **DOCUMENTED** | S2 §Keluar |
| `sock.end()` | stops the socket **without** unlinking | **DOCUMENTED** | S2 §Keluar |
| `sock.generateMessageTag()` | returns a message id | **DOCUMENTED (used in example)** | S2 §Pesan Terjadwal |
| `sock.anchorGuard` | guard instance when `AnchorGuard: true` | DOCUMENTED (not used by this platform) | S2 §AnchorGuard |

**Platform mapping:** `disconnect(deviceId)` → `sock.end()` (keeps the pairing).
`destroy(deviceId)` and "reset session" → `sock.logout()` then delete the stored auth state.
The distinction matters and is enforced in the adapter API.

---

## 3. Authentication state stores

All documented stores return the same shape `{ state, saveCreds }` (S2 §Penyimpanan Sesi), and
`saveCreds` **must** be wired to `creds.update` or nothing is persisted.

| Store | Signature (as documented) | Status | Source |
|---|---|---|---|
| `useMultiFileAuthState` | `useMultiFileAuthState(dir: string) => Promise<{state, saveCreds}>` | **DOCUMENTED** | S2 §Multi-berkas |
| `useSingleFileAuthState` | `useSingleFileAuthState(path: string) => Promise<{state, saveCreds}>` | **DOCUMENTED** | S2 §Satu berkas |
| `useSqliteAuthState` | `useSqliteAuthState({ dbPath } \| { database }) => Promise<{state, saveCreds, clearAuth, close}>` | **DOCUMENTED** (requires `better-sqlite3` v11–v13) | S2 §SQLite |
| `usePostgresAuthState` | `usePostgresAuthState({ connectionString } \| { pool, session? }) => Promise<{state, saveCreds, clearAuth, close}>` | **DOCUMENTED** | S2 §PostgreSQL… |
| `useMySQLAuthState` | `useMySQLAuthState({ uri } \| { pool, session? })` | **DOCUMENTED** | S2 §PostgreSQL… |
| `useMongoAuthState` | `useMongoAuthState({ uri, dbName } \| { db, collection? })` | **DOCUMENTED** | S2 §PostgreSQL… |
| `useRedisAuthState` | `useRedisAuthState({ uri } \| { client, prefix? })` | **DOCUMENTED** | S2 §PostgreSQL… |
| `useNekoDBAuth` | `useNekoDBAuth(db, collectionName?)` | **DOCUMENTED** | S2 §NekoDB |
| `makeCacheableSignalKeyStore` | `makeCacheableSignalKeyStore(store, logger, cache?)` | **DOCUMENTED** | S2 §Menyimpan Kunci Signal di Cache |

Documented storage locations (S2 table):

| Backend | Location |
|---|---|
| PostgreSQL / MySQL | one table `baileys_auth (session, type, id, value)` |
| MongoDB | collection `baileys_auth`, indexed on session+type+id |
| Redis | one hash per key type: `baileys_auth:<session>:<type>` |
| SQLite | tables `creds`, `signal_keys` |

Documented guarantees: SQL backends write a key set in one transaction, MongoDB uses one
`bulkWrite`, Redis uses `MULTI` — one decryption that stores 30 pre-keys costs one round trip.
`clearAuth()` deletes the session; `close()` releases only connections the store opened itself.

**Platform decision (documented trade-off):** the engine uses `useSqliteAuthState` with one
SQLite file per device, inside a per-device directory on an encrypted volume. Reasons:
`useMultiFileAuthState` writes thousands of small files per busy account (documented) which is
hostile to backup and to the platform's at-rest encryption requirement; `usePostgresAuthState`
would put WhatsApp Signal keys in the platform's main database, which is the wrong blast radius
for a credential and would also make the engine depend on Postgres directly (it must not).
A per-device SQLite file gives atomic writes, a single small artifact to encrypt and back up,
and `clearAuth()`/`close()` for clean device removal. The engine additionally encrypts the file
at rest with a key held only by the engine process; the README's warning that leaking auth state
lets someone use the account is treated as a hard security requirement, not advice.

---

## 4. Pairing and QR

### 4.1 Pairing code

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.requestPairingCode` | `requestPairingCode(phoneNumber: string, customCode?: string) => Promise<string>` | **DOCUMENTED** | S2 §Kode Pairing |

Documented behaviour, all of which the adapter relies on:

- The number is normalized: `+62 812-3456-7890` and `6281234567890` are the same request.
- Rejected: fewer than 6 or more than 15 digits, or a leading `0` (leading zero is a local
  form, not international). Failure is a `Boom 400` with
  `phoneNumber must be in international format`.
- **The promise resolves only after WhatsApp confirms the server registered the code.** The
  README states the request waits for the server's answer and throws on rejection, so a returned
  code is a code the server knows.
- Documented rejections: `rate-overlimit` (`error.data` ≈ `429`), `not-allowed` variants (phone
  linking not enabled for the account), `accepted without registering`, `never answered`.
- Only **one** pending code at a time; a second request while one is pending is rejected with
  `409` and `error.data.secondsLeft`.
- WhatsApp rotates pairing codes every 3 minutes; adjust via `pairingCodeTimeoutMs`.
- Custom code must be **exactly 8 characters** (`'ELAINA01'`).
- Gate on `!state.creds.registered` before requesting.

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.cancelPairingCode` | `cancelPairingCode() => boolean` (whether something was cancelled) | **DOCUMENTED** | S2 §Satu kode dalam satu waktu |

**Platform mapping:** `WAITING_FOR_PAIRING` is entered only after
`requestPairingCode` resolves. A `409` maps to "a pairing attempt is already pending" and the
UI shows the remaining seconds. A `429` maps to a cooldown state with exponential backoff, never
an immediate retry (documented: retrying makes it worse). Pairing-code values are treated as
secrets: sent once to the requesting browser over the authenticated private channel, never
logged, never persisted.

### 4.2 QR

| Aspect | Status |
|---|---|
| QR is delivered through the `connection.update` event | **DOCUMENTED** (S2 event table: "`connection.update` — keadaan koneksi, QR, kode pairing, timelock reachout") |
| The **field name and payload shape** carrying the QR string | **SHAPE UNSPECIFIED** |
| QR expiry/rotation interval | **UNVERIFIED** (the README documents 3-minute rotation for *pairing codes* only; nothing is stated about QR rotation) |

This is the single most important documentation gap for the device module, and it is recorded
here rather than guessed at. Consequences for the design:

1. The adapter's `onConnectionUpdate` handler receives the documented event object and, in
   Phase 2, is the **only** place that inspects it. The mapping from "event payload" to
   "QR string" is established by one controlled, explicitly authorized pairing session against
   a real device, and the observed shape is then written into this file (see §11) before the
   device UI ships.
2. Until that observation is recorded, `connect()` supports the **pairing-code path** as the
   primary flow (fully documented) and the QR path returns
   `unsupported_capability: qr_payload_shape_unspecified`. It does not render a fake QR.
3. No QR string is ever persisted. It is forwarded to the browser over the tenant's private
   channel and mirrored into Redis with a short TTL, then dropped.

### 4.3 Logout detection

| Aspect | Status |
|---|---|
| `DisconnectReason.loggedOut` exists and identifies a logged-out session | **DOCUMENTED** (S2 example compares `lastDisconnect?.error?.output?.statusCode !== DisconnectReason.loggedOut`) |
| Full `DisconnectReason` enum member list | **UNVERIFIED** — only `loggedOut` is named in the README |
| Recommended recovery: delete the invalid local session and pair again | **DOCUMENTED** (S2 §Penanganan Masalah → "Sesi ter-logout") |

The adapter therefore switches on `statusCode === DisconnectReason.loggedOut` (documented) and
treats every other status code generically: `RECONNECTING` with exponential backoff, and after
`N` consecutive failures `ERROR` with the code surfaced to the operator. It never assumes a
specific meaning for an unnamed code.

---

## 5. Connection lifecycle

Documented pattern (S2 §Koneksi Dasar):

```js
sock.ev.on('connection.update', ({ connection, lastDisconnect }) => {
  if (connection === 'open') { /* connected */ }
  if (connection === 'close') {
    const statusCode = lastDisconnect?.error?.output?.statusCode
    const shouldReconnect = statusCode !== DisconnectReason.loggedOut
    if (shouldReconnect) startSock(); else { /* session logged out */ }
  }
})
```

| Item | Status | Source |
|---|---|---|
| Event name `connection.update` | **DOCUMENTED** | S2 §Event |
| `connection` values `'open'` and `'close'` | **DOCUMENTED** | S2 example |
| `lastDisconnect.error.output.statusCode` path | **DOCUMENTED** | S2 example |
| Any other `connection` value (e.g. an intermediate "connecting") | **UNVERIFIED** — not named in S2 |
| `reachoutTimeLock` field on `connection.update` | **DOCUMENTED** | S2 §Sinyal Kesehatan Akun |
| QR payload field | **SHAPE UNSPECIFIED** | §4.2 |
| Pairing-code field on the event | **SHAPE UNSPECIFIED** (only "kode pairing" is named in the table) | S2 §Event |

### 5.1 Internal state machine mapping

| Engine internal state | Established by |
|---|---|
| `CREATED` | device row created, no socket yet |
| `INITIALIZING` | `makeWASocket` called |
| `WAITING_FOR_PAIRING` | `requestPairingCode` resolved successfully |
| `WAITING_FOR_QR` | only after the QR shape is recorded in §11; until then this state is unreachable |
| `CONNECTED` | `connection === 'open'` — **the only** evidence accepted |
| `DISCONNECTED` | `connection === 'close'` with a reconnectable code |
| `RECONNECTING` | backoff loop between `close` and the next `makeWASocket` |
| `AUTHENTICATION_FAILED` | pairing rejection (`not-allowed`) or auth-state error at socket creation |
| `LOGGED_OUT` | `statusCode === DisconnectReason.loggedOut` |
| `ERROR` | unclassified failure, or `N` consecutive reconnect failures |

`CONNECTED` is never set from an HTTP call succeeding, a socket object existing, or a
`202` from the engine. It is set from the documented `'open'` value and nothing else.

---

## 6. Sending messages

### 6.1 `sock.sendMessage`

| | |
|---|---|
| Signature (as documented) | `sendMessage(jid: string, content: object, options?: object) => Promise<WebMessageInfo>` |
| Status | **DOCUMENTED** |
| Source | S2 §Mengirim Pesan and the per-type sections |

Documented return: a full `WebMessageInfo` — the README explicitly notes that
`myStatus.message` and `myStatus.messageTimestamp` are available, and that `.key` is
`{remoteJid, fromMe, id, participant?}`. For a self-sent 1:1 message the key has no
`participant` (S2 §Message Key).

Documented content shapes:

| Type | Documented shape | Status | Source |
|---|---|---|---|
| Text | `{ text: string }` | **DOCUMENTED** | §Teks |
| Text, view-once (built but renders unsupported) | `{ text, viewOnceV2Extension: true }` → `viewOnceMessageV2Extension.extendedTextMessage.viewOnce` | DOCUMENTED, **not usable** — README measured it as rendering "unsupported message" on a 2.26.34 device | §Teks |
| Mentions | `{ text, mentions: [jid] }`, `{ text, mentionAll: true }` | **DOCUMENTED** | §Mention |
| Group mention | `{ text, groupMentions: [{groupJid, groupSubject}] }` | **DOCUMENTED** | §Mention grup |
| Forwarded from channel | `{ text, forwardedNewsletter: {newsletterJid, serverMessageId?, newsletterName?, contentType?} }` | **DOCUMENTED** | §forwardedNewsletter |
| Image | `{ image: { url }, caption? }` | **DOCUMENTED** | §Gambar |
| Video | `{ video: { url }, caption? }` | **DOCUMENTED** | §Video |
| Document | `{ document: { url }, fileName, mimetype }` | **DOCUMENTED** | §Dokumen |
| Location | `{ location: { degreesLatitude, degreesLongitude, name?, address? } }` | **DOCUMENTED** | §Lokasi |
| Poll | `{ poll: { name, values, selectableCount?, hideVoter?, canAddOption?, endDate? } }` | **DOCUMENTED**, four settings are gated per receiving account | §Polling |
| Poll with images | `{ poll: { name, values: [{name, image:{url}}], selectableCount } }` | DOCUMENTED / **LEVEL: OFFLINE** | §Polling Foto, S3 |
| Album | `{ album: [{image|video, caption?}], caption? }` | **DOCUMENTED**, needs ≥ 2 media items; album-level `caption` is opt-in and flagged as a wire fingerprint | §Pesan Album |
| Image + video pair (imgvid) | `{ image, video, caption }` in one call | **DOCUMENTED**, client-dependent rendering | §imgvid |
| Sticker | Not shown with a `sendMessage` example; `stickerMessage` is listed among message types | **SHAPE UNSPECIFIED** | §Semua Jenis Pesan |
| Audio | Not shown with a `sendMessage` example; `audioMessage` is listed | **SHAPE UNSPECIFIED** | §Semua Jenis Pesan |
| Contact / contacts array | Listed as message types (`contactMessage`, `contactsArrayMessage`); no send example | **SHAPE UNSPECIFIED** | §Semua Jenis Pesan |
| Buttons | `Button`, `ButtonV2`, `MessageBuilder`/`MB` builders | **DOCUMENTED** (builder-based, not raw content) | §Button, §ButtonV2 |
| List / selection | `MB` selection helpers, native-flow support | **DOCUMENTED** (builder-based) | §Selection / List |
| Carousel | `Carousel` builder | **DOCUMENTED** (builder-based) | §Carousel |
| Reaction | `reactionMessage` is listed; no `sendMessage` example | **SHAPE UNSPECIFIED** | §Semua Jenis Pesan |
| Reply / quoted | `options.quoted` — a message object; quoting a message with no readable content now logs and sends without the quote | **DOCUMENTED** | §Penanganan Masalah |
| Edit an existing message | `MB`/`AIRich` `sendEdit`, and `protocolMessage` type 14 | **DOCUMENTED** (builder path) | §AIRich |
| Explicit message id | `options.messageId` (documented in the builder/relay options) | **DOCUMENTED** | §AIRich options table |

**Platform consequence for the campaign composer.** Only these content types are exposed to
users as first-class campaign message types:

- `TEXT` (documented, verified by every example in S2)
- `IMAGE`, `VIDEO`, `DOCUMENT` (documented with explicit send examples)
- `LOCATION` (documented with an explicit example)

Everything else is either builder-only (`BUTTONS`, `LIST`, `CAROUSEL`, which route through the
documented `MB` builders with their own documented constraints) or `SHAPE UNSPECIFIED` and
therefore **not exposed**. The composer's type list is generated from this table, so the UI can
never offer a type the adapter cannot send.

### 6.2 Options

| Option | Status | Source |
|---|---|---|
| `quoted` | **DOCUMENTED** | §Penanganan Masalah |
| `messageId` | **DOCUMENTED** | §AIRich options table |
| `statusJidList` (status broadcast audience) | **DOCUMENTED** | §Status |
| `backgroundColor`, `textColor`, `font` (status styling) | **DOCUMENTED** | §Status |

### 6.3 `sock.relayMessage`

| | |
|---|---|
| Signature (as documented) | `relayMessage(jid, message, { messageId, additionalNodes? }) => Promise<...>` |
| Status | **DOCUMENTED** |
| Source | S2 §Pesan Terjadwal |

**Platform decision: not used.** `relayMessage` requires hand-built protobuf content and
`additionalNodes`; every use in the README is for a feature S3 marks experimental. The engine
sends exclusively through `sendMessage` and the documented builders. This keeps the wire format
inside the documented surface.

### 6.4 Builders (documented, used for interactive content only)

| Builder | Documented entry point | Status | Source |
|---|---|---|---|
| `MessageBuilder` / `MB` | `import { MB }`, `new MB.Button(sock)`, `MB.dividerSection()`, `MB.checkNativeFlowButtons()`, … | **DOCUMENTED** | §MessageBuilder Terintegrasi, §Satu impor seluruh builder |
| `Button` | `new MB.Button(sock)`; quick reply / URL / copy / call limits enforced by the builder | **DOCUMENTED** | §Button, §Daftar Helper Button |
| `ButtonV2` | builder | **DOCUMENTED** | §ButtonV2 |
| `Carousel` | builder | **DOCUMENTED** | §Carousel |
| `AIRich` | `new MB.AIRich(sock)` → `addText` / `addSection` / `send` / `sendEdit` | DOCUMENTED / **LEVEL: mostly DERIVED**, and the README states rich cards depend on app version, protocol changes, account rollout and message-type compatibility | §AIRich, S3 |
| `Toolkit` | `Toolkit.resize`, `Toolkit.getMp4Preview` (need `sharp` / `fluent-ffmpeg`) | **DOCUMENTED** | §Paket Media Opsional |
| `MESSAGE_BUILDER_VERSION` | `MessageBuilder.VERSION` | **DOCUMENTED** | §Ekspor Yang Berguna |

Documented builder constraint (S2 §`Socket is required`): builders require a live socket —
`new MB.Button(sock)`. A builder must never be constructed with `undefined` and expected to
work.

Documented interactive-message caveat: buttons and rich cards "may render differently"
depending on WhatsApp app version, Web protocol changes, account/server rollout, and message
type compatibility, and experimental formats must be tested before production use. The platform
therefore marks interactive sends as **best-effort** in the UI and records the engine's
acceptance, not a delivery guarantee.

---

## 7. Incoming messages and events

### 7.1 Documented event catalogue (S2 §Event)

| Group | Events | Status |
|---|---|---|
| Connection/credentials | `connection.update`, `creds.update` | DOCUMENTED |
| Messages | `messages.upsert` (`type: 'notify' \| 'append'`), `messages.update`, `messages.delete`, `messages.reaction`, `messages.media-update`, `message-receipt.update`, `message-capping.update`, `messaging-history.set`, `messaging-history.status` | DOCUMENTED |
| Chats/contacts | `chats.upsert`, `chats.update`, `chats.delete`, `chats.lock`, `contacts.upsert`, `contacts.update`, `presence.update`, `blocklist.update`, `settings.update`, `labels.edit`, `labels.association`, `lid-mapping.update` | DOCUMENTED |
| Groups/communities | `groups.upsert`, `groups.update`, `group-participants.update`, `group.join-request`, `group.member-tag.update` | DOCUMENTED |
| Channels | `newsletter.reaction`, `newsletter.view`, `newsletter-settings.update`, `newsletter-participants.update`, `newsletter-admin-profile.update` | DOCUMENTED |
| Calls/voice | `call`, `voice.transcription`, `voice.command` | DOCUMENTED |
| Other | `event`, `mex.notification` | DOCUMENTED |

Payload shapes documented per event:

| Event | Documented payload | Status |
|---|---|---|
| `messages.upsert` | `{ messages: [WebMessageInfo], type: 'notify' \| 'append' }`; `message.key.{remoteJid, remoteJidAlt, participant, participantAlt, fromMe, id}`, `message.message` | **DOCUMENTED** |
| `connection.update` | `{ connection, lastDisconnect, reachoutTimeLock }` (+ QR / pairing code, shapes unspecified) | **DOCUMENTED (partially)** |
| `creds.update` | none needed — pass `saveCreds` | **DOCUMENTED** |
| `messages.update` | "status, edits, poll updates" — **field-level shape not documented** | **SHAPE UNSPECIFIED** |
| `message-receipt.update` | "sent / read receipts" — **field-level shape not documented** | **SHAPE UNSPECIFIED** |
| `messages.reaction` | named only | **SHAPE UNSPECIFIED** |
| `messages.delete` | named only | **SHAPE UNSPECIFIED** |
| `mex.notification` | `{ operation, updates, data }` | **DOCUMENTED** (S3) |

### 7.2 Text extraction

Documented pattern (S2 §Menerima Pesan):

```js
const text =
  m.message.conversation ||
  m.message.extendedTextMessage?.text ||
  m.message.imageMessage?.caption ||
  m.message.videoMessage?.caption ||
  ''
```

Documented helper `normalizeMessageContent(message, depth?)` unwraps up to five nested wrappers,
and `getContentType(content)` names the type (S2 §Semua Jenis Pesan). The README states there
are **115** message content keys, **31** of which are wrappers that carry no content of their
own, and lists the wrapper groups explicitly. It also states `protocolMessage` covers deletion,
editing, ephemeral-timer changes and app-state sync, discriminated by its `type`.

| Helper | Signature | Status | Source |
|---|---|---|---|
| `normalizeMessageContent` | `(message, depth?) => normalizedContent` | **DOCUMENTED** | §Semua Jenis Pesan |
| `getContentType` | `(content) => string \| undefined` | **DOCUMENTED** | §Semua Jenis Pesan |
| `readRichMessage` | normalizes AI-Rich / A2UI / Bloks messages into one shape | DOCUMENTED (rich-message only) | §Membaca Balik Pesan Rich |

**Platform rule:** every inbound message is normalized with `normalizeMessageContent` before
classification. Raw `message.conversation` is never read directly — the README documents that
doing so silently yields `undefined` for 31 wrapper types.

### 7.3 Status mapping (critical, and deliberately conservative)

| WhatsApp-side evidence | Platform status | Status of the mapping |
|---|---|---|
| Engine accepted the send command and `sendMessage` resolved with a `key.id` | `SENT` | **DOCUMENTED** (the return value is the sent message) |
| A `message-receipt.update` indicating delivery | `DELIVERED` | **SHAPE UNSPECIFIED** → the field mapping must be observed and recorded in §11 before the platform advances to `DELIVERED` |
| A `message-receipt.update` indicating read | `READ` | **SHAPE UNSPECIFIED** → same |
| `messages.update` carrying a status | `DELIVERED` / `READ` | **SHAPE UNSPECIFIED** → same |
| `sendMessage` rejected | `FAILED` with the documented error | **DOCUMENTED** |
| Accepted but no outcome within the deadline | `UNKNOWN` | platform policy (ARCHITECTURE §6.8) |

Until the two receipt shapes are observed and written down, the platform's status ladder stops
at `SENT` and records `UNKNOWN` rather than inferring. This is exactly the prompt's
"Do not treat SENT as DELIVERED" rule enforced by absence of evidence rather than by discipline.

### 7.4 Number verification

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.onWhatsApp` | `onWhatsApp(...phoneNumbers: string[]) => Promise<[{jid, exists}]>` | **DOCUMENTED** | §Memeriksa Nomor |
| `sock.onWhatsAppUsername` | `onWhatsAppUsername(...(string \| {username, pin})[]) => Promise<[{jid, exists}]>` | **DOCUMENTED** | §Cari lewat username |
| `sock.getUsernames` | `getUsernames(...jids: string[]) => Promise<[{jid, username}]>` | **DOCUMENTED** | §Cari lewat username |
| `jidNormalizedUser`, `jidDecode`, `jidEncode` | JID helpers | **DOCUMENTED** | §Pengalamatan LID / PN / JID |

**Platform use:** `onWhatsApp` is the *only* supported way to establish that a number is on
WhatsApp, and it is offered as an explicit, rate-limited "verify numbers" action — never run
implicitly during import. The README does not document a rate limit for it, so the platform
applies its own conservative batch limit and records the result as
`registered | not_registered | unverified`, never assuming registration.

### 7.5 Presence and read receipts

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.presenceSubscribe` | `(jid)` | **DOCUMENTED** | §Presence |
| `sock.sendPresenceUpdate` | `('composing' \| 'recording' \| 'paused', jid)` and `('available' \| 'unavailable')` | **DOCUMENTED** | §Presence |
| `sock.readMessages` | `([key])` — the documented preferred method | **DOCUMENTED** | §Menandai Sudah Dibaca |
| `sock.sendReceipt` / `sendReceipts` | lower layer with explicit receipt type (`read`, `read-self`, `played`, `undefined`) | **DOCUMENTED** | §Menandai Sudah Dibaca |

Documented detail worth encoding: `recording` is sent on the wire as `composing` with
`media: audio`. The platform uses `readMessages` only.

---

## 8. Groups, channels, profile, chat state

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.groupCreate` | `(subject, participants[]) => { id }` | **DOCUMENTED** | §Membuat Grup |
| `sock.groupParticipantsUpdate` | `(jid, jids[], 'add' \| 'remove' \| 'promote' \| 'demote')` | **DOCUMENTED** | §Pengelolaan Grup |
| `sock.groupUpdateSubject` / `groupUpdateDescription` | documented in group management | **DOCUMENTED** | §Subjek dan Pengaturan |
| `sock.groupMetadata` | documented group read | **DOCUMENTED** | §Membaca Grup |
| `sock.groupInviteCode` / invite helpers | documented | **DOCUMENTED** | §Link Undangan |
| `sock.profilePictureUrl` | `(jid, 'image') => string` | **DOCUMENTED** | §Foto Profil |
| `sock.updateProfilePicture` | `(jid, {url})` | **DOCUMENTED** | §Foto Profil |
| `sock.removeProfilePicture` | `(jid)` | **DOCUMENTED** | §Foto Profil |
| `sock.chatModify` | `({archive\|pin\|mute\|markRead\|star\|clear\|delete\|contact}, jid)`; `mute` is ms, `null` unmutes; some need `lastMessages` | **DOCUMENTED** | §Keadaan Chat |
| `sock.fetchMessageHistory` | `(count, oldestMsgKey, oldestMsgTimestamp)` → arrives via `messaging-history.set` | **DOCUMENTED** | §Riwayat |
| `sock.requestPlaceholderResend` | `(messageKey)` | **DOCUMENTED** | §Riwayat |
| `sock.resyncAppState` | `(['regular_high'], false)` | **DOCUMENTED** | §Riwayat |
| `sock.addLabel` / `addChatLabel` / `removeChatLabel` / `addMessageLabel` / `removeMessageLabel` | business labels | **DOCUMENTED** | §Label |
| `sock.updateBlockStatus` | block/unblock | **DOCUMENTED** | §Pemblokiran |
| `sock.reportSpam` | report | **DOCUMENTED** | §Melaporkan Spam |
| `sock.resetGroupSenderKey` | `(groupJid) => {jid, cleared, devices[]}` | **DOCUMENTED** | §Penanganan Masalah |
| Newsletter/channel helpers (`create`, `follow`, `post`, `react`, `get`) | documented per-operation | **DOCUMENTED**, several **LEVEL: LIVE (partly)** / **OFFLINE** per S3 | §Newsletter / Channel, S3 |
| Calls (`makeVoipClient`, `createCallLink`, `rejectCall`, `voip.call`, `voip.callGroup`) | documented | **DOCUMENTED**; out of scope for this platform | §Panggilan |

**Platform scope decision.** The platform implements groups (read + send, no management UI),
profile pictures (read only, for the inbox), chat state (archive/pin/mute for the inbox),
history fetch (operator-initiated), and channel *reads*. It does **not** implement calls, VoIP,
status broadcasting, payments, AI-Rich cards, mini apps, A2UI, or newsletters *posting* — those
are either experimental per S3 or outside a messaging SaaS's remit.

---

## 9. Account health signals (documented, and used as safety stops)

| Operation | Signature | Status | Source |
|---|---|---|---|
| `sock.fetchNewChatMessageCap` | `() => { status: 'NONE'\|'FIRST_WARNING'\|'SECOND_WARNING'\|'CAPPED', capped, warned, totalQuota, usedQuota, remaining?, cycleStart, cycleEnd, serverTime, oteStatus, mvStatus, subscriptionStatus, response }` | **DOCUMENTED** (runs the same persisted MEX query as WA Web) | §Kuota Pesan ke Chat Baru |
| `sock.fetchAccountReachoutTimelock` | `() => { isActive, timeEnforcementEnds?, enforcementType? }` | **DOCUMENTED** | §Timelock Reachout |
| `connection.update` → `reachoutTimeLock` | emitted unsolicited | **DOCUMENTED** | §Timelock Reachout |

Documented semantics the platform depends on:

- Only **starting** a chat with a number the account has never messaged consumes quota;
  replying in a thread someone else started, and messaging an existing thread, do not.
- The query asks about one quota type, `INDIVIDUAL_NEW_CHAT_THREAD` — a *thread* quota, not a
  message count.
- `cycleStart`/`cycleEnd` are **unix seconds** (×1000 for `Date`).
- Calling `fetchAccountReachoutTimelock` also emits `connection.update`.

**Platform use:** these are wired as **pre-dispatch safety gates** on the campaign lane, checked
per batch (documented advice: check once per round and again every batch, because
`SECOND_WARNING` is the last state before the cap lands). When `capped`, `warned`, or
`isActive`, the lane moves to `PAUSED_ACCOUNT_LIMIT` and the UI shows the documented reason and
reset time. This is a safety stop, not a bypass: the README states plainly that unofficial bulk
messaging is outside WhatsApp's Terms of Service and these signals only reduce the chance of
triggering automatic limits — they do not make an account safe. The platform repeats that
statement in the campaign UI.

---

## 10. Media handling

| Aspect | Status | Notes |
|---|---|---|
| `{ image: { url } }`, `{ video: { url } }`, `{ document: { url } }` | **DOCUMENTED** | URL-based; local paths are used in examples (`./foto.jpg`), so a local file path is acceptable input |
| Buffer-based media input | **UNVERIFIED** | Not shown in S2 for `sendMessage`; the platform therefore always hands the engine a **file path** (downloaded from object storage to a temp file) rather than a buffer |
| Image processing requirement | **DOCUMENTED** | Without `sharp`/`@napi-rs/image`/`jimp`, sending media throws `No image processing library available`; `Toolkit.resize`/`getMp4Preview` throw a message naming the missing package |
| MIME handling | Not documented in detail | Platform sets `mimetype` explicitly for documents and validates MIME before upload |
| Downloading inbound media | Not documented as a `sendMessage`-style API | Inbound media metadata arrives on the message; the platform stores metadata and exposes media only where the documented surface provides a URL. It never fabricates a media URL. |

**Platform media pipeline:** object storage → temp file (with size/MIME validation and a
per-message scratch directory) → `sendMessage` with a path → temp file deleted in a `finally`.
Uploads are validated server-side (magic bytes, MIME allowlist, max size per plan) before they
ever reach the engine. Media is never stored in PostgreSQL.

---

## 11. Observation ledger (to be completed in Phase 2)

This section exists because several documented operations have unspecified payload shapes. Each
entry is filled in **only** from a controlled, explicitly authorized session against a real
device, and the corresponding adapter mapping is enabled only after the entry is written.

| # | Question | Method | Status |
|---|---|---|---|
| O1 | Field name and shape carrying the QR string on `connection.update` | one controlled pairing session; record the event object's own keys (no package source inspection) | OPEN |
| O2 | Field carrying the pairing code on `connection.update`, if any | same session | OPEN |
| O3 | `message-receipt.update` payload shape → DELIVERED / READ mapping | send to a controlled recipient, read receipts, record the event | OPEN |
| O4 | `messages.update` status field values | same | OPEN |
| O5 | `messages.reaction` payload shape | controlled reaction | OPEN |
| O6 | `messages.delete` payload shape | controlled delete | OPEN |
| O7 | Behaviour of an unnamed `connection` value | observe during connect/reconnect | OPEN |
| O8 | Whether `sendMessage` resolves before or after server ack for a 1:1 text send | timing observation, documented only as "returns the sent message" | OPEN |
| O9 | Rate-limit behaviour of `onWhatsApp` in batches | controlled batch of 1/10/50 | OPEN |

Until an entry is closed, the corresponding platform feature is either disabled with an explicit
capability error or operates only on documented evidence (e.g. `SENT` on `sendMessage` resolve).

### 11.1 Status after Phase 2

**No entry is closed.** Closing one requires a controlled session against a real WhatsApp account,
which this phase did not perform: the environment has no authorized device, and inventing an
observation would be exactly the fabrication the policy forbids. The ledger therefore reads:

| # | Status after Phase 2 | Blocking |
|---|---|---|
| O1 | BLOCKED — pending an authorized pairing session | QR login is refused (`capability: qr_login`, `limitationRef` names O1/L1.1). No QR is rendered. |
| O2 | BLOCKED — pending the same session | `pairing.code` is emitted from the **return value** of `requestPairingCode`, which *is* documented. The `connection.update` code field, if any, stays unread. |
| O3 | BLOCKED — pending a controlled send + read receipt | `message-receipt.update` is counted in `observationCounts`, never mapped to a status. |
| O4 | BLOCKED — pending the same | `messages.update` is counted, never mapped. |
| O5 | BLOCKED — pending a controlled reaction | `messages.reaction` is counted. |
| O6 | BLOCKED — pending a controlled delete | `messages.delete` is counted. |
| O7 | BLOCKED — pending connect/reconnect observation | Any `connection` value other than `'open'`/`'close'` is logged and ignored; it never drives a transition. |
| O8 | BLOCKED — pending timing measurement | The platform treats a resolved `sendMessage` as `SENT` only, which is correct under either answer. Nothing downstream changes when it closes. |
| O9 | BLOCKED — pending a real batch | The platform applies its own cap (50 numbers/call) and reports failures as `unverified`. |

### 11.2 Instrumentation built for closing the entries

The engine can collect the evidence the moment an authorized session exists, without a code
change:

- `GET /engine/v1/devices/:deviceId/observations` returns
  `{ observationCounts: { "<event name>": <count> }, hasStoredSession: <bool> }`.
  Counts are per device and in-memory.
- Every observed-but-uninterpreted event is also logged with its top-level keys, so the shape can
  be read from the log without touching the package.
- The engine emits no `DELIVERED`/`READ` status from any of these events, so opening an entry is a
  mapping change in `src/events/normalizer.ts`, not a behaviour reversal.

### 11.3 What Phase 2 did establish by direct observation (not from package internals)

These are runtime facts read from the **installed package's public entry point**, which is
permitted (it is the same surface a consumer uses), and they are recorded because they constrain
the adapter:

| Observation | Method | Consequence |
|---|---|---|
| The documented import list resolves at runtime: `default`, `useSqliteAuthState`, `DisconnectReason`, `hasOptionalMedia`, `normalizeMessageContent`, `getContentType`, `makeCacheableSignalKeyStore`, `jidNormalizedUser` all exist with the documented kinds | `import()` of the bare specifier, then `typeof` each name | The adapter imports exactly these and nothing else |
| `DisconnectReason` exposes numeric keys `401,403,408,411,428,440,500,503,515` plus named reverse mappings; `loggedOut === 401` | `JSON.stringify(DisconnectReason)` | The adapter reads `loggedOut` from the package rather than hardcoding `401`; every other code is treated generically (L1.3) |
| The package is ESM-only and resolves to `src/index.js` with no `exports` map | package metadata (S4) | Engine is ESM, `module: nodenext`; no deep import is possible or attempted |
| `makeCacheableSignalKeyStore(keys, logger, cache?)` requires three arguments at the type level | TypeScript compile error on a two-argument call | The adapter passes `undefined` for the optional cache deliberately, which is the documented "use defaults" path (L8.6) |

---

## 12. Adapter contract ↔ documented API mapping

The internal contract from the prompt, mapped to documented calls. **No method is invented;**
each row either maps to a documented operation or returns an explicit unsupported-capability
error.

**Implemented in Phase 2** — the adapter interface
(`src/types/adapter.ts`) has exactly these methods, and each one maps to a documented call:

| Adapter method | Documented implementation | Status |
|---|---|---|
| `initialize(config)` | validates the data dir + session key, probes `hasOptionalMedia('sharp')`, builds the capability document | **IMPLEMENTED** |
| `capabilities()` | derived from the probes; blocked features reported as `false` | **IMPLEMENTED** |
| `connect(deviceId)` | `useSqliteAuthState` → `makeWASocket({auth:{creds, keys: makeCacheableSignalKeyStore(...)}, logger, …documented options, getMessage})`, then `ev.on('creds.update', saveCreds)` + `ev.process(...)` | **IMPLEMENTED** (pairing path) / **BLOCKED** (QR, O1) |
| `disconnect(deviceId)` | `sock.end(reason)` after draining, then seal the session | **IMPLEMENTED** |
| `destroy(deviceId)` | `sock.logout()`, close the store, remove the engine-owned device directory | **IMPLEMENTED** |
| `getConnectionStatus(deviceId)` | derived from the last `connection.update` + `DisconnectReason.loggedOut`; **never** polled from the socket | **IMPLEMENTED** |
| `requestPairingCode(deviceId, phone)` | `sock.requestPairingCode(phone)`, gated on `!state.creds.registered`; maps `409`/`429`/`not-allowed` | **IMPLEMENTED** |
| `sendText(deviceId, to, text)` | `sock.sendMessage(jid, { text })` | **IMPLEMENTED** |
| `sendMedia(deviceId, to, media)` | `sock.sendMessage(jid, { image\|video\|document: { url: <path> }, caption?, fileName?, mimetype? })` — path only, never a buffer (L6.2) | **IMPLEMENTED** |
| `sendLocation(deviceId, to, loc)` | `sock.sendMessage(jid, { location: { degreesLatitude, degreesLongitude, name?, address? } })` | **IMPLEMENTED** |
| `checkNumbers(deviceId, numbers[])` | `sock.onWhatsApp(...)`, capped at 50/call, failures → `unverified` | **IMPLEMENTED** |
| `getAccountHealth(deviceId)` | `fetchNewChatMessageCap()` + `fetchAccountReachoutTimelock()`; refuses to guess if both fail | **IMPLEMENTED** |
| `onEvent(listener)` | normalized events from the closed vocabulary | **IMPLEMENTED** |
| `shutdown()` | stop supervisors, drain in-flight sends as `UNKNOWN`, seal every session | **IMPLEMENTED** |
| `diagnostics(deviceId)` | observation counts for the §11 ledger (optional, outside the send path) | **IMPLEMENTED** |
| `sendSticker`, `sendContact`, `sendReaction`, `sendViewOnceText` | S2 shows **no** `sendMessage` payload for these; sending would be a guess | **UNSUPPORTED** → `unsupportedSendTypes` (L3.2) |
| `sendAudio`, `sendPoll`, `sendAlbum`, `sendInteractive` | S2 **does** document send shapes; withheld for documented recipient-side hazards and gating | **DEFERRED** → `deferredSendTypes` (L3.3). Enabling one is a policy change, not a discovery. |
| QR login | payload shape unspecified (O1) | **UNSUPPORTED** → `unsupported_capability` (`qr_login`) |

Methods named in §12's original planning table but **deliberately not in the adapter surface**:
`markRead`, `sendPresence`, `getGroupMetadata`, `modifyChat`. Each is documented, but no platform
feature in Phases 1–14 requires them, and an adapter method with no caller is dead surface that
would have to be maintained and tested. They are recorded here so the mapping is not lost if a
later phase needs them.

**Decomposed into separate modules** (same file boundary, better testability):

| Concern | Module |
|---|---|
| Device ownership lease (`engine:device:{id}`) | `src/connection/lease.ts` |
| Backoff, circuit breaker, legal transitions | `src/connection/supervisor.ts` |
| Event → engine vocabulary, content normalization | `src/events/normalizer.ts` |
| At-rest session sealing | `src/session/vault.ts` |
| Bounded `getMessage` journal | `src/session/journal.ts` |
| Package calls | `src/adapters/elaina-baileys.adapter.ts` (`PackageDriver`, the only importer) |

Events out of the adapter (normalized, stable):

| Adapter event | Documented source |
|---|---|
| `connection.state` | `connection.update` |
| `qr.updated` | `connection.update` (shape pending O1) |
| `pairing.code` | `requestPairingCode` return + `connection.update` (O2) |
| `message.received` | `messages.upsert` (`type: 'notify'`) |
| `message.status` | `messages.update` / `message-receipt.update` (pending O3/O4) |
| `message.deleted`, `message.reaction` | `messages.delete`, `messages.reaction` (pending O5/O6) |
| `account.limit` | `connection.update` → `reachoutTimeLock`, `message-capping.update` |

Anything not in this table is not emitted. The engine's event vocabulary is therefore a closed
set derived from documented events, not from whatever the socket happens to emit.

---

## 13. Change control

1. The package version is pinned exactly (`1.4.7`), not floated, because a minor bump has
   historically changed the module layout (`lib/index.js` → `src/index.js`) and the export list.
2. Upgrading requires: re-reading S1–S3 for the new version, diffing this file, running the
   adapter contract tests, and closing or reopening the §11 ledger entries. An upgrade that
   changes a documented signature without this file being updated is a failing build.
3. Any operation discovered to be `UNVERIFIED` after being used is treated as an incident:
   disable the feature, add a limitations entry, and ship a capability error rather than a
   silent fallback.
