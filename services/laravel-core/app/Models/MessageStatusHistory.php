<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One status transition. Append-only.
 *
 * `event_id` is the engine's idempotency key. It is unique when present, so an
 * engine event delivered twice — which the contract explicitly allows — appends
 * one row, not two. That unique index is the entire duplicate-suppression
 * mechanism for status updates; nothing else needs to check.
 */
class MessageStatusHistory extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const SOURCES = ['engine_event', 'reconciler', 'operator', 'system'];

    protected $table = 'message_status_history';

    protected $fillable = [
        'message_id',
        'status',
        'source',
        'event_id',
        'detail',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    /**
     * There is no `created_at` on this table, by design.
     *
     * The row's own time is `occurred_at`, which is the time the *event* happened
     * (as reported by the engine) rather than the time we wrote the row. Storing
     * both would invite a timeline that mixes the two. Eloquent is told not to
     * manage the timestamp so an insert does not try to write a column that is
     * deliberately absent.
     */
    public const CREATED_AT = null;

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
