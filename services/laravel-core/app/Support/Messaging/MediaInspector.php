<?php

namespace App\Support\Messaging;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;

/**
 * Validates an uploaded file by its bytes, not by its name.
 *
 * A declared `Content-Type` and a filename extension are both attacker-controlled.
 * The check that matters is what the first bytes actually are: a file that claims
 * `image/jpeg` and starts with `MZ` is a Windows executable, and WhatsApp will
 * happily deliver it with our customer's name attached.
 *
 * So the accepted MIME is *derived* from the bytes and then compared against the
 * allowlist. A mismatch between the declared and detected type is a refusal, not a
 * correction: a client that mislabels a file is a client that will mislabel the
 * next one, and silently fixing it hides the problem until it is a support ticket.
 */
final class MediaInspector
{
    /**
     * Magic-byte signatures for every type the platform accepts.
     *
     * Deliberately short. This is not a general-purpose file identifier — it
     * covers exactly `MessageTypes::MEDIA_MIME` and nothing else, so a type added
     * to that allowlist without a signature here fails loudly in the parity test
     * rather than being accepted on trust.
     *
     * @var array<string, list<array{offset: int, bytes: string}>>
     */
    private const SIGNATURES = [
        'image/jpeg' => [['offset' => 0, 'bytes' => "\xFF\xD8\xFF"]],
        'image/png' => [['offset' => 0, 'bytes' => "\x89PNG\r\n\x1A\n"]],
        'image/webp' => [
            ['offset' => 0, 'bytes' => 'RIFF'],
            ['offset' => 8, 'bytes' => 'WEBP'],
        ],
        'video/mp4' => [['offset' => 4, 'bytes' => 'ftyp']],
        'video/3gpp' => [['offset' => 4, 'bytes' => 'ftyp3']],
        'application/pdf' => [['offset' => 0, 'bytes' => '%PDF-']],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => [
            ['offset' => 0, 'bytes' => "PK\x03\x04"],
        ],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => [
            ['offset' => 0, 'bytes' => "PK\x03\x04"],
        ],
        // Plain text has no signature. It is accepted only when every byte in the
        // sampled prefix is valid UTF-8 without NUL — which is what stops a
        // binary of unknown type being passed off as `text/plain`.
        'text/plain' => [],
        'text/csv' => [],
    ];

    /** Files above this are refused before any parsing. */
    public const MAX_BYTES = 16 * 1024 * 1024;

    /**
     * Sniffs the type of `$path` and returns it, or throws.
     *
     * @param  string  $declaredMime  What the client said it was uploading
     * @param  int  $declaredBytes  What the client said the size was
     */
    public function detect(string $path, string $declaredMime, int $declaredBytes): DetectedMedia
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The uploaded file could not be read.',
                ['reason' => 'file_unreadable'],
            );
        }

        $size = filesize($path);

        if ($size === false) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The uploaded file could not be measured.',
                ['reason' => 'file_unreadable'],
            );
        }

        if ($size === 0) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The uploaded file is empty.',
                ['reason' => 'file_empty'],
            );
        }

        if ($size > self::MAX_BYTES) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                sprintf('Files must be at most %d MB.', intdiv(self::MAX_BYTES, 1024 * 1024)),
                ['reason' => 'file_too_large', 'max_bytes' => self::MAX_BYTES, 'bytes' => $size],
            );
        }

        // The client's own byte count is checked against the file on disk. A
        // mismatch means the body was truncated or a proxy rewrote it, and sending
        // a truncated image produces a message the recipient sees as broken.
        if ($declaredBytes > 0 && $declaredBytes !== $size) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The uploaded file size does not match the declared size.',
                ['reason' => 'size_mismatch', 'declared' => $declaredBytes, 'actual' => $size],
            );
        }

        $detected = $this->sniff($path);

        if ($detected === null) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The file type could not be recognised.',
                ['reason' => 'unrecognised_file_type', 'declared_mime' => $declaredMime],
            );
        }

        if ($detected !== $declaredMime) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                sprintf(
                    'The file content is %s but it was uploaded as %s.',
                    $detected,
                    $declaredMime,
                ),
                [
                    'reason' => 'mime_mismatch',
                    'declared_mime' => $declaredMime,
                    'detected_mime' => $detected,
                ],
            );
        }

        return new DetectedMedia(
            mime: $detected,
            bytes: $size,
            sha256: (string) hash_file('sha256', $path),
            kind: MessageTypes::MEDIA_MIME[$detected],
        );
    }

    /**
     * The MIME type the file's first bytes actually indicate, or null.
     */
    public function sniff(string $path): ?string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $head = (string) fread($handle, 64);
        } finally {
            fclose($handle);
        }

        foreach (self::SIGNATURES as $mime => $signatures) {
            if ($signatures === []) {
                continue;
            }

            $matches = true;

            foreach ($signatures as $signature) {
                if (substr($head, $signature['offset'], strlen($signature['bytes'])) !== $signature['bytes']) {
                    $matches = false;
                    break;
                }
            }

            if ($matches) {
                return $mime;
            }
        }

        // The ZIP container is shared by docx and xlsx; they are distinguished by
        // their internal layout, which is beyond a magic-byte check. Both map to
        // `document`, so the ambiguity is harmless for sending — but the declared
        // MIME has to be one of the two, which the comparison above already
        // requires.
        if (str_starts_with($head, "PK\x03\x04")) {
            return null;
        }

        if ($this->looksLikeText($head)) {
            // Text has no signature, so it is only accepted when it is genuinely
            // text. Anything else would let a binary through on a `text/plain`
            // declaration.
            return $this->textMime($path);
        }

        return null;
    }

    private function looksLikeText(string $head): bool
    {
        if ($head === '') {
            return false;
        }

        // A NUL byte is the single most reliable sign of binary content.
        if (str_contains($head, "\0")) {
            return false;
        }

        return mb_check_encoding($head, 'UTF-8');
    }

    /**
     * Distinguishes `text/csv` from `text/plain` by structure.
     *
     * Requires a comma-separated first line with a consistent field count across at
     * least the sampled lines. A prose paragraph containing one comma is not a CSV,
     * and calling it one would mislabel the customer's attachment.
     */
    private function textMime(string $path): string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return 'text/plain';
        }

        try {
            $lines = [];

            for ($i = 0; $i < 5 && ! feof($handle); $i++) {
                $line = fgets($handle, 4096);

                if ($line === false) {
                    break;
                }

                $lines[] = rtrim($line, "\r\n");
            }
        } finally {
            fclose($handle);
        }

        $lines = array_filter($lines, static fn (string $line) => trim($line) !== '');

        if ($lines === []) {
            return 'text/plain';
        }

        $counts = array_map(static fn (string $line) => substr_count($line, ','), $lines);

        if (min($counts) === 0) {
            return 'text/plain';
        }

        // A CSV's rows have the same number of separators. A document that happens
        // to contain commas does not.
        return count(array_unique($counts)) === 1 ? 'text/csv' : 'text/plain';
    }
}
