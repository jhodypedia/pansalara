<?php

namespace App\Exceptions;

use App\Support\ErrorCode;
use RuntimeException;

/**
 * Raised when a feature is not established by the official capability
 * documentation. The `limitationRef` travels to the client so the UI can show a
 * real explanation instead of a generic failure.
 *
 * This is deliberately distinct from a generic 501: it proves the platform knows
 * *why* it cannot do something, and points at the record.
 */
final class UnsupportedCapabilityException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $capability,
        public readonly string $limitationRef,
        ?string $message = null,
        public readonly array $details = [],
    ) {
        parent::__construct(
            $message ?? sprintf(
                'Capability "%s" is not established by the official documentation (see %s).',
                $capability,
                $limitationRef,
            ),
        );
    }

    public function errorCode(): string
    {
        return ErrorCode::UNSUPPORTED_CAPABILITY;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge([
            'capability' => $this->capability,
            'limitation_ref' => $this->limitationRef,
        ], $this->details);
    }
}
