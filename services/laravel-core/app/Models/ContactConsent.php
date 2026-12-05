<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One consent event. Append-only.
 *
 * Never updated, never deleted: this is the record that answers "what evidence did
 * we have that this person agreed to receive messages", and a mutable consent log
 * is not evidence. The current state is mirrored onto `contacts.consent_status`.
 */
class ContactConsent extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = ['OPTED_IN', 'OPTED_OUT'];

    protected $table = 'contact_consents';

    protected $fillable = [
        'contact_id',
        'status',
        'source',
        'evidence',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
