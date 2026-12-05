<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use App\Support\PublicId;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One message, outbound or inbound.
 *
 * `status` is a cache of the newest `message_status_history` row; the history is
 * the record. Every write to `status` goes through `MessageService`, which appends
 * the history row in the same transaction — there is no path that moves the column
 * alone.
 *
 * `engine_message_id` is the provider's id once it exists. It is the join key
 * between an engine event and this row, and it is unique per device, so a
 * redelivered event cannot create a duplicate.
 */
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use BelongsToTenant, HasFactory, HasUuidV7;

    public const STATUSES = [
        'QUEUED',
        'PROCESSING',
        'SENT',
        'DELIVERED',
        'READ',
        'FAILED',
        'SKIPPED',
        'CANCELLED',
        'UNKNOWN',
    ];

    /**
     * Statuses a retry may start from.
     *
     * `UNKNOWN` is deliberately absent. An ambiguous outcome means the message may
     * already have been delivered; retrying it is how a customer gets the same
     * message twice. Ambiguity is resolved by a human, through a reconciliation
     * task, and never by an automatic retry.
     *
     * `SENT` is absent for the same reason: it worked.
     */
    public const RETRYABLE = ['FAILED'];

    public const DIRECTIONS = ['OUT', 'IN'];

    protected $table = 'messages';

    /**
     * A short, opaque, client-facing id.
     *
     * The uuid primary key is an implementation detail and appears in URLs only as
     * the internal handle; `public_id` is what the API returns, so a leak of an id
     * does not also leak insertion order (a v7 uuid is time-ordered). Generated
     * here rather than at each call site because there are already two writers —
     * the API and the inbound pipeline — and a third would forget.
     */
    protected static function booted(): void
    {
        static::creating(function (Message $message): void {
            if ($message->public_id === null) {
                $message->public_id = PublicId::generate('message');
            }
        });
    }

    protected $fillable = [
        'device_id',
        'contact_id',
        'conversation_id',
        'campaign_id',
        'campaign_recipient_id',
        'direction',
        'type',
        'to_jid',
        'from_jid',
        'to_phone_e164',
        'body_text',
        'payload',
        'correlation_id',
        'command_id',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'queued_at' => 'immutable_datetime',
            'processing_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WhatsAppDevice::class, 'device_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(MessageStatusHistory::class);
    }

    public function media(): HasOne
    {
        return $this->hasOne(MessageMedia::class);
    }

    public function reconciliationTask(): HasOne
    {
        return $this->hasOne(ReconciliationTask::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(DispatchAttempt::class);
    }

    public function isOutbound(): bool
    {
        return $this->direction === 'OUT';
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, ['SENT', 'DELIVERED', 'READ', 'FAILED', 'SKIPPED', 'CANCELLED'], true);
    }

    public function isRetryable(): bool
    {
        return in_array($this->status, self::RETRYABLE, true);
    }

    /**
     * The preview shown in a conversation list.
     *
     * Deliberately derived from what we stored rather than from the raw payload: a
     * media message shows its caption or a type marker, never a base64 blob or a
     * URL with a signed token in it.
     */
    public function preview(): string
    {
        if ($this->body_text !== null && $this->body_text !== '') {
            return mb_substr($this->body_text, 0, 120);
        }

        $caption = $this->payload['caption'] ?? null;

        if (is_string($caption) && $caption !== '') {
            return mb_substr($caption, 0, 120);
        }

        return match ($this->type) {
            'image' => '[image]',
            'video' => '[video]',
            'audio' => '[audio]',
            'document' => '[document]',
            'sticker' => '[sticker]',
            'location' => '[location]',
            default => '['.$this->type.']',
        };
    }
}
