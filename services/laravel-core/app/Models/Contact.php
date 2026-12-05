<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A person the workspace can message.
 *
 * `consent_status` is a cache of the latest `contact_consents` row. It is read on
 * every send because the gate must be fast, so it is only ever written by
 * `ConsentService` — the one place that appends the history and updates the cache
 * in the same transaction. Two writers here would eventually disagree, and the
 * direction that matters is the one that sends to someone who opted out.
 */
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use BelongsToTenant, HasFactory, HasUuidV7, SoftDeletes;

    public const CONSENT_STATUSES = ['UNKNOWN', 'OPTED_IN', 'OPTED_OUT'];

    protected $table = 'contacts';

    protected $fillable = [
        'phone_e164',
        'name',
        'first_name',
        'company',
        'email',
        'attributes',
        'source',
        'wa_jid',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'last_interaction_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    public function consents(): HasMany
    {
        return $this->hasMany(ContactConsent::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * The name to address this person by, falling back through what we know.
     *
     * The phone number is the last resort rather than the first: a greeting that
     * starts with a raw number reads as a machine, which is exactly the impression
     * a personalization variable exists to avoid.
     */
    public function displayName(): string
    {
        return $this->first_name
            ?? $this->name
            ?? $this->company
            ?? $this->phone_e164;
    }

    /**
     * Values a `{{variable}}` can resolve to.
     *
     * Kept here rather than in the campaign composer so that preview and send read
     * the same map. A placeholder that resolves during preview but not during send
     * would show a customer something different from what their contacts receive.
     *
     * @return array<string, string>
     */
    public function variables(): array
    {
        $custom = [];

        foreach ((array) $this->attributes as $key => $value) {
            if (is_scalar($value)) {
                $custom[(string) $key] = (string) $value;
            }
        }

        return [
            'name' => $this->displayName(),
            'first_name' => $this->first_name ?? $this->name ?? '',
            'phone' => $this->phone_e164,
            'company' => $this->company ?? '',
        ] + $custom;
    }
}
