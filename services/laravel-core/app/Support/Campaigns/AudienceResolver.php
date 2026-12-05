<?php

namespace App\Support\Campaigns;

use App\Models\Contact;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Turns an audience definition into a query over eligible contacts.
 *
 * ## One predicate, two callers
 *
 * The preview count and the materializer both call this class, and both end up
 * querying `v_campaign_eligible_contacts`. That view is the single definition of
 * "eligible" — not a copy of the rules in PHP. A preview that said 1,000 and a
 * materialization that wrote 987 would be a bug customers would notice and nobody
 * would be able to explain, and the cause would be two slightly different `where`
 * clauses.
 *
 * The view itself excludes deleted contacts, opted-out contacts and anyone with a
 * live suppression, and it runs with `security_invoker` so RLS still applies to the
 * caller rather than the view owner.
 *
 * ## Audience types
 *
 *   `all_contacts`  everyone eligible in the workspace
 *   `contacts`      an explicit list of contact ids
 *   `manual`        raw phone numbers, normalized and matched to contacts where possible
 *   `tags`          contacts carrying any of the given tags
 *
 * A group audience is deliberately absent: WhatsApp groups are not an audience the
 * platform can enumerate without a live device, and inventing a list would be worse
 * than refusing. Asking for it returns a clear refusal instead of an empty send.
 */
final class AudienceResolver
{
    public const TYPES = ['all_contacts', 'contacts', 'manual', 'tags'];

    /**
     * Resolves an audience definition to an eligible-contact query.
     *
     * The result is a query builder over the eligibility view, already
     * tenant-scoped by RLS. Callers may add their own exclusions.
     *
     * @param  array<string, mixed>  $definition
     */
    public function query(array $definition): Builder
    {
        $type = $definition['type'] ?? null;

        if (! in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Unsupported audience type [%s].',
                is_scalar($type) ? (string) $type : gettype($type),
            ));
        }

        $query = DB::table('v_campaign_eligible_contacts');

        return match ($type) {
            'all_contacts' => $query,
            'contacts' => $query->whereIn('id', $this->ids($definition)),
            'manual' => $query->whereIn('phone_e164', $this->numbers($definition)),
            'tags' => $this->byTags($query, $definition),
        };
    }

    /**
     * Counts what the audience would produce.
     *
     * This is the number the preview shows and the number materialization must
     * write. It is a count of *contacts*, not of sendable recipients: assignment to
     * devices cannot reduce it, and a contact whose number is also suppressed is
     * already gone.
     *
     * @param  array<string, mixed>  $definition
     */
    public function count(array $definition): int
    {
        return $this->query($definition)->count();
    }

    /**
     * Applies the campaign's exclusion definition on top of the audience.
     *
     * Exclusions are contact-level: a customer may add people to a campaign who are
     * otherwise eligible, and this is where that decision is honoured. They are
     * reapplied at materialization, not only at preview, because a preview may be
     * minutes or days old.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $exclusions
     */
    public function eligibleQuery(array $definition, array $exclusions = []): Builder
    {
        $query = $this->query($definition);

        $excludedIds = $this->excludedContactIds($exclusions);

        if ($excludedIds !== []) {
            $query->whereNotIn('id', $excludedIds);
        }

        $excludedNumbers = $this->excludedNumbers($exclusions);

        if ($excludedNumbers !== []) {
            $query->whereNotIn('phone_e164', $excludedNumbers);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private function ids(array $definition): array
    {
        $ids = $definition['contact_ids'] ?? [];

        return is_array($ids)
            ? array_values(array_filter($ids, 'is_string'))
            : [];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<string>
     */
    private function numbers(array $definition): array
    {
        $numbers = $definition['numbers'] ?? [];

        return is_array($numbers)
            ? array_values(array_filter($numbers, 'is_string'))
            : [];
    }

    /**
     * Matches contacts carrying any of the named tags.
     *
     * Tags live in `contacts.attributes->tags`, a JSON array. `?|` is the "does the
     * array contain any of these strings" operator, which can use a GIN index when
     * one exists and is unambiguous about it, unlike a `LIKE` against serialized
     * JSON.
     *
     * @param  array<string, mixed>  $definition
     */
    private function byTags(Builder $query, array $definition): Builder
    {
        $tags = $definition['tags'] ?? [];

        if (! is_array($tags) || $tags === []) {
            // A tag audience with no tags would silently select everyone. Refusing
            // to broaden is the safe direction.
            return $query->whereRaw('1 = 0');
        }

        $encoded = '{'.implode(',', array_map(
            static fn ($tag): string => '"'.str_replace('"', '\\"', (string) $tag).'"',
            $tags,
        )).'}';

        return $query->whereRaw("attributes->'tags' ?| ?::text[]", [$encoded]);
    }

    /**
     * @param  array<string, mixed>  $exclusions
     * @return list<string>
     */
    private function excludedContactIds(array $exclusions): array
    {
        $ids = $exclusions['contact_ids'] ?? [];

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    /**
     * @param  array<string, mixed>  $exclusions
     * @return list<string>
     */
    private function excludedNumbers(array $exclusions): array
    {
        $numbers = $exclusions['numbers'] ?? [];

        return is_array($numbers) ? array_values(array_filter($numbers, 'is_string')) : [];
    }

    /**
     * The contact a recipient row should point at, if there is one.
     *
     * A manually-entered number that matches a contact still links to it, so the
     * recipient log can show a name and the send can consult that contact's
     * consent — the eligibility view already guarantees it is not opted out, but
     * the link is what makes the log legible.
     */
    public function contactFor(string $phoneE164): ?Contact
    {
        return Contact::query()->where('phone_e164', $phoneE164)->first();
    }

    /**
     * One eligible contact from the audience, for the personalisation preview.
     *
     * Previewing against a real row rather than a synthetic one is the point: a
     * template that renders against a made-up contact with every field filled can
     * still fail for the customer's actual data, and that is the failure the
     * preview exists to catch.
     *
     * @param  array<string, mixed>  $definition
     */
    public function sampleContact(array $definition): ?Contact
    {
        $row = $this->query($definition)->orderBy('phone_e164')->first();

        if ($row === null) {
            return null;
        }

        return Contact::query()->find($row->id);
    }

    /**
     * How many contacts the exclusions remove from the audience.
     *
     * Computed as a difference rather than as a separate count of the exclusion
     * list, because an excluded contact who was not eligible in the first place
     * should not be reported as "excluded" — that number is shown to the customer,
     * and inflating it would misrepresent what the exclusions did.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $exclusions
     */
    public function countExcluded(array $definition, array $exclusions): int
    {
        $total = $this->count($definition);

        if ($exclusions === []) {
            return 0;
        }

        $remaining = $this->eligibleQuery($definition, $exclusions)->count();

        return max(0, $total - $remaining);
    }
}
