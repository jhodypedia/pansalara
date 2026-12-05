<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Str;

/**
 * UUIDv7 primary keys plus the time-ordered helpers the schema relies on.
 *
 * `HasUuids` in Laravel already emits v7 via `Str::uuid7()`. This trait exists to
 * add the two things the platform needs on top of it: a *string* key type (the
 * Postgres columns are `uuid`, and Eloquent's default integer casts would coerce
 * them), and a guard against a caller supplying its own id.
 */
trait HasUuidV7
{
    use HasUuids;

    public function getKeyType(): string
    {
        return 'string';
    }

    public function getIncrementing(): bool
    {
        return false;
    }

    /**
     * True when a string looks like a UUID this platform could have produced.
     *
     * Used to reject a malformed route parameter early with a 404 rather than
     * letting Postgres raise `invalid input syntax for type uuid` (which would
     * surface as a 500 and leak that the value reached the query layer).
     */
    public static function isValidId(mixed $value): bool
    {
        return is_string($value) && Str::isUuid($value);
    }
}
