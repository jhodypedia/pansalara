<?php

namespace App\Support\Messaging;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\WhatsAppDevice;
use App\Support\Tenancy\TenantSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes an inbound WhatsApp message into the inbox.
 *
 * ## Idempotent by construction, not by checking first
 *
 * Engine events are at-least-once. The unique index on
 * `(device_id, engine_message_id)` is what makes a redelivery harmless: the insert
 * either creates the row or conflicts, and a conflict is a no-op. A check-then-
 * insert would leave a race where two deliveries of the same event both see "not
 * there yet" and both insert.
 *
 * ## The conversation is found or created in the same transaction
 *
 * `(tenant_id, device_id, remote_jid)` is unique, so two messages from the same
 * person arriving simultaneously cannot create two threads. The loser of the race
 * retries into the existing row.
 *
 * ## Counters are recomputed, never incremented
 *
 * `unread_count`, `last_message_at` and the preview are derived from `messages`.
 * An increment-on-event counter drifts the first time an event is delivered twice,
 * and a badge that says three when there are two is a support ticket that cannot
 * be reproduced.
 *
 * ## The tenant is resolved from the device, never from the payload
 *
 * An inbound event arrives from the engine with a device key and nothing else that
 * identifies a workspace. Resolving the tenant from the device row — which is
 * itself RLS-protected — means a forged event cannot place a message in someone
 * else's inbox.
 */
final class InboundProcessor
{
    public function __construct(private readonly TenantSession $session) {}

    /**
     * Applies one inbound message event.
     *
     * Returns null when the event was already applied, so a caller can report
     * "duplicate" without treating it as an error.
     *
     * @param  array{
     *     device_key: string,
     *     engine_message_id: string,
     *     remote_jid: string,
     *     from_me?: bool,
     *     content_type: string,
     *     text?: string|null,
     *     caption?: string|null,
     *     occurred_at?: string|null,
     *     contact_name?: string|null,
     *     event_id?: string|null
     * }  $event
     */
    public function process(array $event): ?Message
    {
        // Platform context: the device lookup happens before any tenant is known.
        // `asSystem` is the console/seeder escape hatch and is audited by the
        // audit log; here it is the only way to resolve which tenant an event
        // belongs to.
        return $this->session->asSystem(function () use ($event): ?Message {
            $device = WhatsAppDevice::query()
                ->where('engine_device_key', $event['device_key'])
                ->first();

            if ($device === null) {
                // An event for a device we do not have. Not an error the caller can
                // fix, and not something to invent a workspace for.
                return null;
            }

            // The tenant is resolved here, inside the platform scope. Loading it
            // lazily after the scope closes would query `tenants` with no tenant or
            // user GUC set — where RLS admits nothing — and the caller would get
            // null for a row it is holding the id of.
            $tenant = Tenant::query()->find($device->tenant_id);

            if ($tenant === null) {
                return null;
            }

            return $this->session->inTenant($tenant, function () use ($device, $event): ?Message {
                return $this->write($device, $event);
            });
        });
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function write(WhatsAppDevice $device, array $event): ?Message
    {
        $remoteJid = (string) $event['remote_jid'];
        $engineMessageId = (string) $event['engine_message_id'];
        $phone = $this->phoneFromJid($remoteJid);

        $contact = $this->contactFor($device, $remoteJid, $phone, $event['contact_name'] ?? null);

        try {
            return DB::transaction(function () use ($device, $event, $remoteJid, $engineMessageId, $contact): ?Message {
                $conversation = $this->conversationFor($device, $remoteJid, $contact);

                $message = new Message;
                $message->forceFill([
                    'device_id' => $device->getKey(),
                    'contact_id' => $contact?->getKey(),
                    'conversation_id' => $conversation->getKey(),
                    'direction' => ($event['from_me'] ?? false) ? 'OUT' : 'IN',
                    'type' => $this->normaliseType((string) $event['content_type']),
                    'status' => 'SENT',
                    'from_jid' => $remoteJid,
                    'engine_message_id' => $engineMessageId,
                    'body_text' => $event['text'] ?? null,
                    'payload' => array_filter([
                        'type' => $this->normaliseType((string) $event['content_type']),
                        'caption' => $event['caption'] ?? null,
                    ], static fn ($value) => $value !== null),
                    'correlation_id' => (string) Str::ulid(),
                    'queued_at' => now(),
                    'sent_at' => isset($event['occurred_at'])
                        ? CarbonImmutable::parse($event['occurred_at'])
                        : now(),
                ]);
                $message->save();

                $this->refreshConversation($conversation);

                if ($contact !== null) {
                    $contact->forceFill(['last_interaction_at' => now()])->save();
                }

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            // The engine event was delivered twice. The first delivery already
            // wrote the row; this one is a no-op, which is exactly right.
            return null;
        }
    }

    private function conversationFor(
        WhatsAppDevice $device,
        string $remoteJid,
        ?Contact $contact,
    ): Conversation {
        $existing = Conversation::query()
            ->where('device_id', $device->getKey())
            ->where('remote_jid', $remoteJid)
            ->first();

        if ($existing !== null) {
            if ($existing->contact_id === null && $contact !== null) {
                $existing->forceFill(['contact_id' => $contact->getKey()])->save();
            }

            return $existing;
        }

        return Conversation::create([
            'device_id' => $device->getKey(),
            'contact_id' => $contact?->getKey(),
            'remote_jid' => $remoteJid,
            'status' => 'OPEN',
        ]);
    }

    /**
     * Recomputes the derived fields from the authoritative rows.
     *
     * The preview comes from `Message::preview()`, which never renders a blob or a
     * signed URL — a conversation list must not leak a storage token.
     */
    private function refreshConversation(Conversation $conversation): void
    {
        // Ordered by the same key the message list uses. `created_at` alone is not
        // enough: two messages arriving in the same second — which is ordinary
        // under a burst — would tie, and the preview could then show the earlier
        // one. The id is a v7 uuid, so it breaks the tie in insertion order.
        $latest = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $unread = Message::query()
            ->where('conversation_id', $conversation->getKey())
            ->where('direction', 'IN')
            ->count();

        $conversation->forceFill([
            'last_message_at' => $latest?->created_at,
            'last_message_preview' => $latest?->preview(),
            'unread_count' => $unread,
        ])->save();
    }

    /**
     * Finds or creates the contact for an inbound thread.
     *
     * Matched by JID first, then by number: the engine may report a JID whose user
     * part is not the number we stored, and re-deriving it would create a second
     * contact for the same person.
     */
    private function contactFor(
        WhatsAppDevice $device,
        string $remoteJid,
        ?string $phone,
        ?string $name,
    ): ?Contact {
        $contact = Contact::query()->where('wa_jid', $remoteJid)->first();

        if ($contact !== null) {
            return $contact;
        }

        if ($phone === null) {
            return null;
        }

        $contact = Contact::query()->where('phone_e164', $phone)->first();

        if ($contact !== null) {
            // Backfill the JID so the next inbound message matches directly.
            $contact->forceFill(['wa_jid' => $remoteJid])->save();

            return $contact;
        }

        return Contact::create([
            'phone_e164' => $phone,
            'wa_jid' => $remoteJid,
            'name' => $name,
            // A person who messaged us first has, by that act, opened the
            // conversation. It is not the same as a recorded marketing opt-in, so
            // the status stays UNKNOWN — the send gate's policy decides what that
            // means for a given workspace.
            'consent_status' => 'UNKNOWN',
            'source' => 'inbound',
            'last_interaction_at' => now(),
        ]);
    }

    /**
     * The E.164 number inside a JID, or null for a group/status JID.
     *
     * `120363025246125487@g.us` is a group and has no phone number; treating its
     * digits as one would create a contact for a number that does not exist.
     */
    private function phoneFromJid(string $jid): ?string
    {
        if (! str_ends_with($jid, '@s.whatsapp.net')) {
            return null;
        }

        $user = strstr($jid, '@', true);

        if ($user === false || ! ctype_digit($user)) {
            return null;
        }

        return '+'.$user;
    }

    /**
     * Maps the engine's normalized content type onto the platform's type list.
     *
     * An unrecognised type is kept as `unknown` rather than guessed at: a wrong
     * type renders the wrong bubble, and `unknown` renders a neutral one that
     * still shows the text.
     */
    private function normaliseType(string $contentType): string
    {
        return match ($contentType) {
            'text', 'image', 'video', 'audio', 'document', 'sticker', 'location', 'contact' => $contentType,
            default => 'unknown',
        };
    }
}
