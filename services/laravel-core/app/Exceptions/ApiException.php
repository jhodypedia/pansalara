<?php

namespace App\Exceptions;

use App\Support\ErrorCode;
use RuntimeException;

/**
 * A domain failure that maps to a stable error code and HTTP status.
 *
 * Thrown anywhere in the application; rendered by the exception handler into the
 * standard envelope. Never used to signal "not implemented" — for that, use
 * `UnsupportedCapabilityException` so the limitation reference survives to the
 * client.
 */
class ApiException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        ?int $status = null,
    ) {
        parent::__construct($message);
        $this->status = $status ?? (ErrorCode::httpStatus()[$errorCode] ?? 500);
    }

    public readonly int $status;

    public static function notFound(string $message = 'The requested resource was not found.'): self
    {
        return new self(ErrorCode::NOT_FOUND, $message);
    }

    public static function forbidden(string $message = 'You are not allowed to perform this action.'): self
    {
        return new self(ErrorCode::FORBIDDEN, $message);
    }

    public static function conflict(string $message, array $details = []): self
    {
        return new self(ErrorCode::CONFLICT, $message, $details);
    }

    public static function validation(string $message, array $details = []): self
    {
        return new self(ErrorCode::VALIDATION_ERROR, $message, $details);
    }

    public static function quotaExceeded(string $message, array $details = []): self
    {
        return new self(ErrorCode::QUOTA_EXCEEDED, $message, $details);
    }

    public static function dependencyUnavailable(string $message, array $details = []): self
    {
        return new self(ErrorCode::DEPENDENCY_UNAVAILABLE, $message, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function toArray(): array
    {
        return $this->details;
    }
}
