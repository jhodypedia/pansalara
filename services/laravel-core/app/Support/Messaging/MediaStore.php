<?php

namespace App\Support\Messaging;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

/**
 * Stores uploaded media in object storage.
 *
 * ## Content-addressed, not name-addressed
 *
 * The object key is derived from the SHA-256 of the bytes, so the same file
 * uploaded for 500 recipients is stored once. That is the difference between a
 * campaign that costs a few megabytes and one that costs a gigabyte, and it also
 * means an upload that fails midway cannot leave a half-written object under a
 * name someone else is about to use.
 *
 * ## The tenant is in the path, and is also in the key
 *
 * `tenants/{tenant_id}/media/{sha[0:2]}/{sha}` — the path prefix makes lifecycle
 * rules and access policies per-tenant possible, and the hash makes the object
 * immutable once written. Re-uploading identical bytes is a no-op.
 *
 * ## What is stored is what was inspected
 *
 * The bytes written are the bytes `MediaInspector` read. There is no second copy
 * from a different source and no post-inspection transformation, so the file on
 * disk is the file that was validated.
 */
final class MediaStore
{
    /** The disk media lives on. Configurable so a deployment can use S3. */
    public function disk(): string
    {
        return (string) config('elena.messaging.media_disk', 'local');
    }

    /**
     * Stores a file and returns the reference to record on the message.
     *
     * @return array{bucket: string, object_key: string, mime: string, bytes: int, sha256: string}
     */
    public function store(string $localPath, DetectedMedia $media): array
    {
        $tenantId = $this->tenantId();
        $objectKey = $this->objectKey($tenantId, $media->sha256);

        $disk = Storage::disk($this->disk());

        // Content-addressed storage makes this check meaningful: if the object
        // exists, it is byte-identical, so there is nothing to write.
        if (! $disk->exists($objectKey)) {
            $stream = fopen($localPath, 'rb');

            if ($stream === false) {
                throw new \RuntimeException('The inspected file could not be reopened for storage.');
            }

            try {
                $disk->writeStream($objectKey, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        return [
            'bucket' => $this->disk(),
            'object_key' => $objectKey,
            'mime' => $media->mime,
            'bytes' => $media->bytes,
            // Stored as raw bytes in a `bytea` column; the caller casts to binary.
            'sha256' => $media->sha256,
        ];
    }

    /**
     * A temporary URL the engine can fetch the file from.
     *
     * The engine materializes media from a path, so it needs read access. A signed,
     * short-lived URL is the narrowest way to grant it: no credentials are shared
     * and the grant expires on its own.
     */
    public function temporaryUrl(string $objectKey, int $minutes = 15): ?string
    {
        $disk = Storage::disk($this->disk());

        try {
            return $disk->temporaryUrl($objectKey, now()->addMinutes($minutes));
        } catch (\RuntimeException) {
            // The local driver has no temporary URLs. In development the engine
            // reads from a shared volume instead, so a path is not required here.
            return null;
        }
    }

    public function delete(string $objectKey): void
    {
        Storage::disk($this->disk())->delete($objectKey);
    }

    /**
     * `tenants/{tenant}/media/{first-two-hex}/{sha256}`.
     *
     * The two-character fan-out keeps any single directory from holding millions
     * of entries, which is the difference between a fast `ls` and a filesystem that
     * times out when an operator tries to look.
     */
    private function objectKey(string $tenantId, string $sha256): string
    {
        return sprintf('tenants/%s/media/%s/%s', $tenantId, substr($sha256, 0, 2), $sha256);
    }

    private function tenantId(): string
    {
        $context = app(TenantContext::class);

        if (! $context->has()) {
            throw new \LogicException('Media cannot be stored outside a tenant context.');
        }

        return $context->id();
    }
}
