<?php

namespace App\Support\Messaging;

use App\Exceptions\ApiException;
use App\Models\Contact;
use App\Models\ContactSuppression;
use App\Support\ErrorCode;

/**
 * The consent and suppression gate.
 *
 * Runs before a message is queued, because the alternative — queue it and check
 * later — means a message that was refused still appears in the customer's sent
 * list, and someone has to explain it.
 *
 * ## Two separate refusals
 *
 * `suppressed` is hard: the number is blocked for this tenant, whatever the
 * consent record says. `not_consented` is a policy refusal: the workspace requires
 * recorded opt-in and this contact has none. They are different codes because they
 * mean different things to the person looking at the error — the first cannot be
 * fixed by the sender, the second can be fixed by importing consent.
 *
 * ## An unknown number is not automatically allowed
 *
 * If the tenant has consent enforcement on (the default for a new workspace under
 * the documented policy), a number with no contact row is refused. If they have it
 * off, an unsolicited first message is the tenant's decision to make, and the
 * platform records the send without inventing a consent record it does not have.
 */
final class ConsentGate
{
    /**
     * @return array{contact: Contact|null}
     *
     * @throws ApiException when the send must not proceed
     */
    public function check(string $phoneE164, bool $enforceConsent): array
    {
        $suppression = ContactSuppression::query()
            ->where('phone_e164', $phoneE164)
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->first();

        if ($suppression !== null) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This number is on the suppression list and cannot be messaged.',
                [
                    'reason' => 'recipient_suppressed',
                    'suppression_reason' => $suppression->reason,
                ],
            );
        }

        $contact = Contact::query()->where('phone_e164', $phoneE164)->first();

        if ($contact !== null && $contact->consent_status === 'OPTED_OUT') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This contact has opted out and cannot be messaged.',
                ['reason' => 'recipient_opted_out'],
            );
        }

        if ($enforceConsent && ($contact === null || $contact->consent_status !== 'OPTED_IN')) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This workspace requires recorded consent before messaging a number.',
                ['reason' => 'recipient_not_consented'],
            );
        }

        return ['contact' => $contact];
    }

    /**
     * The eligibility predicate used by the campaign preview and materializer.
     *
     * Same rules, expressed as a query scope over the view created in the schema,
     * so a Phase 6 preview count and a Phase 5 single send cannot disagree about
     * who is eligible.
     */
    public function eligiblePhoneExists(string $phoneE164): bool
    {
        return Contact::query()
            ->where('phone_e164', $phoneE164)
            ->where('consent_status', '!=', 'OPTED_OUT')
            ->whereNotExists(function ($query) use ($phoneE164): void {
                $query->selectRaw('1')
                    ->from('contact_suppressions')
                    ->whereColumn('contact_suppressions.tenant_id', 'contacts.tenant_id')
                    ->where('contact_suppressions.phone_e164', $phoneE164)
                    ->where(function ($inner): void {
                        $inner->whereNull('contact_suppressions.expires_at')
                            ->orWhere('contact_suppressions.expires_at', '>', now());
                    });
            })
            ->exists();
    }
}
