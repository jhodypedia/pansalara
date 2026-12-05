<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A thread between one device and one counterparty.
 *
 * The unique key `(tenant_id, device_id, remote_jid)` is what makes inbound
 * handling safe under concurrency: two messages arriving at once resolve to the
 * same thread, and the loser of the race gets a unique violation it retries into
 * rather than creating a second conversation.
 *
 * The counters are derived. `MessageService::recordInbound()` recomputes
 * `unread_count` and the preview from `messages` rather than incrementing, so a
 * duplicated event cannot inflate the badge.
 */
class Conversation extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = ['OPEN', 'PENDING', 'RESOLVED'];

    protected $table = 'conversations';

    protected $fillable = [
        'device_id',
        'contact_id',
        'remote_jid',
        'status',
        'assigned_to',
        'assigned_team',
    ];

    protected function casts(): array
    {
        return [
            'unread_count' => 'integer',
            'last_message_at' => 'immutable_datetime',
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

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ConversationNote::class);
    }
}
