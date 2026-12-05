<?php

namespace App\Support\Messaging;

use App\Exceptions\ApiException;
use App\Models\Contact;
use App\Models\ContactConsent;
use App\Models\ContactSuppression;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * The one place a contact's consent changes.
 *
 * `contacts.consent_status` is a cache of the newest `contact_consents` row, and
 * it is read on every send. Two writers here would eventually disagree, and the
 * direction that matters is the one that messages someone who opted out — so the
 * history append and the cache update happen together, or not at all.
 *
 * ## A suppression is created alongside an opt-out
 *
 * The history row alone would leave the number messageable through any path that
 * does not consult this contact record — a campaign built from a raw number list,
 * say. The suppression row is the hard block that closes that gap, and writing it
 * here means an opt-out recorded through the API protects the number everywhere.
 */
final class ConsentService
{
    /**
     * Records consent and updates the cached status.
     *
     * @param  array<string, mixed>  $evidence
     */
    public function record(
        Contact $contact,
        string $status,
        string $source,
        array $evidence = [],
        bool $suppress = true,
    ): ContactConsent {
        if (! in_array($status, ContactConsent::STATUSES, true)) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'Consent status must be OPTED_IN or OPTED_OUT.',
                ['reason' => 'invalid_consent_status', 'status' => $status],
            );
        }

        return DB::transaction(function () use ($contact, $status, $source, $evidence, $suppress): ContactConsent {
            $consent = ContactConsent::create([
                'contact_id' => $contact->getKey(),
                'status' => $status,
                'source' => $source,
                'evidence' => $evidence,
                'occurred_at' => now(),
            ]);

            $contact->forceFill(['consent_status' => $status])->save();

            if ($status === 'OPTED_OUT' && $suppress) {
                $this->suppress($contact->phone_e164, 'opted_out', $source);
            }

            return $consent;
        });
    }

    /**
     * Adds a hard block.
     *
     * Idempotent: re-suppressing an already-suppressed number updates the reason
     * rather than raising the unique violation, because the operator retrying the
     * action is not making an error.
     */
    public function suppress(string $phoneE164, string $reason, ?string $source = null): ContactSuppression
    {
        if (! in_array($reason, ContactSuppression::REASONS, true)) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The suppression reason is not recognised.',
                ['reason' => 'invalid_suppression_reason', 'given' => $reason],
            );
        }

        $existing = ContactSuppression::query()->where('phone_e164', $phoneE164)->first();

        if ($existing !== null) {
            $existing->forceFill(['reason' => $reason, 'source' => $source])->save();

            return $existing;
        }

        return ContactSuppression::create([
            'phone_e164' => $phoneE164,
            'reason' => $reason,
            'source' => $source,
        ]);
    }

    /**
     * Removes a hard block.
     *
     * Deliberately does not restore consent: a number taken off the suppression
     * list is still not consented, and treating it as such would be the platform
     * deciding on the customer's behalf that they may be messaged again.
     */
    public function unsuppress(string $phoneE164): bool
    {
        return ContactSuppression::query()->where('phone_e164', $phoneE164)->delete() > 0;
    }

    public function isSuppressed(string $phoneE164): bool
    {
        return ContactSuppression::query()
            ->where('phone_e164', $phoneE164)
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->exists();
    }
}
