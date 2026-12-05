<?php

namespace App\Support;

/**
 * Stable application error codes.
 *
 * These are part of the public API contract: a client may branch on them, so a
 * value is never renamed or reused for a different meaning.
 */
final class ErrorCode
{
    public const VALIDATION_ERROR = 'VALIDATION_ERROR';

    public const UNAUTHENTICATED = 'UNAUTHENTICATED';

    public const FORBIDDEN = 'FORBIDDEN';

    public const NOT_FOUND = 'NOT_FOUND';

    public const METHOD_NOT_ALLOWED = 'METHOD_NOT_ALLOWED';

    public const RATE_LIMITED = 'RATE_LIMITED';

    public const QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';

    public const IDEMPOTENCY_CONFLICT = 'IDEMPOTENCY_CONFLICT';

    public const UNSUPPORTED_CAPABILITY = 'UNSUPPORTED_CAPABILITY';

    public const DEVICE_NOT_CONNECTED = 'DEVICE_NOT_CONNECTED';

    public const DEPENDENCY_UNAVAILABLE = 'DEPENDENCY_UNAVAILABLE';

    public const CONFLICT = 'CONFLICT';

    public const INTERNAL_ERROR = 'INTERNAL_ERROR';

    /** @return array<string, int> */
    public static function httpStatus(): array
    {
        return [
            self::VALIDATION_ERROR => 422,
            self::UNAUTHENTICATED => 401,
            self::FORBIDDEN => 403,
            self::NOT_FOUND => 404,
            self::METHOD_NOT_ALLOWED => 405,
            self::RATE_LIMITED => 429,
            self::QUOTA_EXCEEDED => 402,
            self::IDEMPOTENCY_CONFLICT => 409,
            self::UNSUPPORTED_CAPABILITY => 422,
            self::DEVICE_NOT_CONNECTED => 409,
            self::DEPENDENCY_UNAVAILABLE => 503,
            self::CONFLICT => 409,
            self::INTERNAL_ERROR => 500,
        ];
    }
}
