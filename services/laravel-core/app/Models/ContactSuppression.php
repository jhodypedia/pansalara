<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;

/**
 * A hard block on a phone number.
 *
 * Outranks consent. A row here means no message is sent to that number for this
 * tenant, whatever `contacts.consent_status` says — suppression exists for exactly
 * the case where recorded consent is wrong (a complaint, a bounce, an operator who
 * knows something the database does not).
 *
 * `expires_at` allows a temporary block (a vacation auto-reply that asked for a
 * pause, say) without an operator having to remember to remove it.
 */
class ContactSuppression extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const REASONS = ['opted_out', 'bounced', 'manual', 'complaint'];

    protected $table = 'contact_suppressions';

    protected $fillable = [
        'phone_e164',
        'reason',
        'source',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function isActive(): bool
    {
        return $this->expires_at === null || $this->expires_at->isFuture();
    }
}
