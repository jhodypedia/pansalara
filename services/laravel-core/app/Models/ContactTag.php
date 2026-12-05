<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A label on a contact.
 *
 * Stored in its own table rather than as an array on `contacts` so a tag audience
 * can be an index lookup instead of a JSON scan. `UNIQUE (contact_id, tag)` makes
 * tagging twice idempotent, which is what an import re-run needs.
 *
 * Tags are lowercased on write. `VIP` and `vip` are one segment, and a case
 * difference producing two segments is the kind of thing a customer discovers only
 * after a campaign went to half the audience.
 */
class ContactTag extends Model
{
    use BelongsToTenant, HasUuidV7;

    protected $table = 'contact_tags';

    protected $fillable = ['contact_id', 'tag'];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
