<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An internal note on a conversation. Never sent to the contact.
 *
 * The distinction from a message is the whole reason this table exists: an
 * operator writing "customer says the package arrived broken" must be certain it
 * cannot leave the building.
 */
class ConversationNote extends Model
{
    use BelongsToTenant, HasUuidV7;

    protected $table = 'conversation_notes';

    protected $fillable = [
        'conversation_id',
        'author_id',
        'body',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
