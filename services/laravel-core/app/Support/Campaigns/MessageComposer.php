<?php

namespace App\Support\Campaigns;

use App\Models\Contact;

/**
 * Resolves `{{placeholders}}` against a contact.
 *
 * ## An unresolved variable is a refusal, never a literal
 *
 * If `{{company}}` cannot be filled, the recipient is skipped and the reason is
 * recorded. The alternative — sending "Hi {{company}}, ..." to a real person — is
 * the single most embarrassing failure a messaging platform can have, and it is
 * always caused by "it was only a template" logic somewhere. So `render()` returns a
 * result that either has a body or has a reason, and there is no third case.
 *
 * ## The supported vocabulary is closed
 *
 * `{{name}}`, `{{first_name}}`, `{{phone}}`, `{{company}}`, and `{{custom}}`-prefixed
 * keys drawn from `contacts.attributes`. Anything else is unknown, and unknown is
 * unresolved, and unresolved blocks. Accepting arbitrary keys would mean accepting
 * typos silently.
 *
 * ## Rendering is frozen per recipient
 *
 * The result is written to `campaign_recipients.rendered_body` at send time. Editing
 * a contact afterwards does not rewrite what was sent — a recipient log that
 * changes retroactively is worse than no log.
 */
final class MessageComposer
{
    /**
     * Built-in variables, mapped to the contact accessor that fills them.
     *
     * @var array<string, string>
     */
    public const VARIABLES = [
        'name' => 'name',
        'first_name' => 'first_name',
        'phone' => 'phone_e164',
        'company' => 'company',
    ];

    /** Matches `{{name}}`, `{{ custom.tier }}`, `{{custom.tier}}`. */
    private const PATTERN = '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/';

    /**
     * Renders a template against one contact.
     *
     * Returns `['body' => string, 'missing' => []]` on success, or
     * `['body' => null, 'missing' => [...] ]` when a variable could not be resolved.
     * The caller persists the reason; this class does not decide policy.
     *
     * @param  array<string, mixed>  $template
     * @return array{body: array<string, mixed>|null, missing: list<string>, reason: string|null}
     */
    public function render(array $template, Contact $contact): array
    {
        $missing = [];

        $rendered = $this->walk($template, function (string $value) use ($contact, &$missing): string {
            return (string) preg_replace_callback(
                self::PATTERN,
                function (array $match) use ($contact, &$missing): string {
                    $resolved = $this->resolve($match[1], $contact);

                    if ($resolved === null) {
                        $missing[] = $match[1];

                        // Left in place so the caller can log what was missing; the
                        // caller must not persist this body as sendable.
                        return $match[0];
                    }

                    return $resolved;
                },
                $value,
            );
        });

        if ($missing !== []) {
            $unique = array_values(array_unique($missing));
            sort($unique);

            return [
                'body' => null,
                'missing' => $unique,
                'reason' => 'unresolved_variable:'.implode(',', $unique),
            ];
        }

        return ['body' => $rendered, 'missing' => [], 'reason' => null];
    }

    /**
     * The placeholder names a template uses, whether or not they can be resolved.
     *
     * Used by the composer UI to warn before a campaign is scheduled rather than
     * discovering it recipient by recipient at send time.
     *
     * @param  array<string, mixed>  $template
     * @return list<string>
     */
    public function placeholders(array $template): array
    {
        $found = [];

        $this->walk($template, function (string $value) use (&$found): string {
            preg_match_all(self::PATTERN, $value, $matches);

            foreach ($matches[1] as $name) {
                $found[] = $name;
            }

            return $value;
        });

        $found = array_values(array_unique($found));
        sort($found);

        return $found;
    }

    /**
     * Whether every placeholder in the template is one this platform can fill.
     *
     * @param  array<string, mixed>  $template
     * @return list<string>
     */
    public function unknownPlaceholders(array $template): array
    {
        return array_values(array_filter(
            $this->placeholders($template),
            fn (string $name): bool => ! $this->isKnown($name),
        ));
    }

    /**
     * Fills one variable, or null when it cannot be.
     *
     * Resolution goes through `Contact::variables()` — the same map the composer
     * preview uses — so a placeholder that previews correctly cannot fail at send
     * time. A variable that resolves to an empty string counts as unresolved:
     * "Hi ," is not a personalised message, and treating a blank column as success
     * would quietly produce exactly the broken output this class exists to prevent.
     */
    private function resolve(string $name, Contact $contact): ?string
    {
        $variables = $contact->variables();

        $key = str_starts_with($name, 'custom.') ? substr($name, 7) : $name;

        $value = $variables[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function isKnown(string $name): bool
    {
        return isset(self::VARIABLES[$name]) || str_starts_with($name, 'custom.');
    }

    /**
     * Applies a callback to every string in a nested array.
     *
     * The template is `message_body`, which for media types carries a caption and
     * for location carries a name and address — so the walk is not decoration, it is
     * how `{{first_name}}` in a caption gets resolved.
     *
     * @param  array<string, mixed>  $template
     * @param  callable(string): string  $callback
     * @return array<string, mixed>
     */
    private function walk(array $template, callable $callback): array
    {
        foreach ($template as $key => $value) {
            if (is_string($value)) {
                $template[$key] = $callback($value);
            } elseif (is_array($value)) {
                $template[$key] = $this->walk($value, $callback);
            }
        }

        return $template;
    }
}
