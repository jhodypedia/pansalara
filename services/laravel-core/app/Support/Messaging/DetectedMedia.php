<?php

namespace App\Support\Messaging;

/**
 * What a file's bytes turned out to be.
 *
 * Returned by `MediaInspector` rather than an array so a caller cannot
 * accidentally read `$result['mime']` as the *declared* type — the whole point of
 * the inspection is that the detected type is the one that counts.
 */
final readonly class DetectedMedia
{
    public function __construct(
        public string $mime,
        public int $bytes,
        public string $sha256,
        /** image | video | document */
        public string $kind,
    ) {}
}
