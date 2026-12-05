<?php

namespace App\Support\Messaging;

use App\Exceptions\ApiException;
use App\Models\IdempotencyRecord;
use App\Support\ErrorCode;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Idempotency-Key` handling for the send endpoints.
 *
 * ## The problem this solves
 *
 * A client sends a message, the connection drops before the response arrives, and
 * the client retries. Without a key, that is two messages to a real person. With
 * one, the second request returns the first response and nothing is sent.
 *
 * ## What it does not solve, and says so
 *
 * A replay is only safe when it is the *same* request. The same key with a
 * different body is a client bug, and returning the first response would silently
 * discard the second request. That is a `409 IDEMPOTENCY_CONFLICT` with the hash
 * mismatch spelled out, not a replay.
 *
 * ## Why the row is written before the work
 *
 * The record is inserted with `response_status = NULL` before the controller runs.
 * A concurrent request with the same key finds the row, sees it is still in flight,
 * and is told to retry — rather than racing to send a duplicate. The unique index
 * on `(tenant_id, endpoint, idempotency_key)` is what makes "find or create"
 * atomic; there is no check-then-insert race.
 */
final class Idempotency
{
    /** How long a key stays replayable. Long enough for any sane retry, short enough to prune. */
    public const TTL_HOURS = 24;

    public const HEADER = 'Idempotency-Key';

    /**
     * Runs `$callback` under an idempotency key.
     *
     * Returns the recorded response on replay, or the callback's response and
     * records it.
     *
     * @param  Closure(): JsonResponse  $callback
     */
    public function run(Request $request, string $endpoint, Closure $callback): Response
    {
        $key = $request->header(self::HEADER);

        // No key: the caller has opted out of replay protection, which is allowed
        // — a UI that guards its own double-submit does not need one. It is the
        // API client's choice, and it is documented.
        if (! is_string($key) || trim($key) === '') {
            return $callback();
        }

        $key = trim($key);

        if (strlen($key) > 255) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'Idempotency-Key must be at most 255 characters.',
                ['reason' => 'idempotency_key_too_long'],
            );
        }

        $tenantId = $this->tenantId();
        $hash = hash('sha256', $request->getContent());

        $existing = IdempotencyRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('endpoint', $endpoint)
            ->where('idempotency_key', $key)
            ->first();

        if ($existing !== null) {
            return $this->replay($existing, $hash);
        }

        // Claim the key first. The unique index is the arbiter, so two concurrent
        // requests cannot both believe they claimed it.
        $record = new IdempotencyRecord;
        $record->forceFill([
            'tenant_id' => $tenantId,
            'idempotency_key' => $key,
            'endpoint' => $endpoint,
            'request_hash' => $hash,
            'expires_at' => now()->addHours(self::TTL_HOURS),
        ]);

        try {
            $record->save();
        } catch (UniqueConstraintViolationException) {
            // Lost the race. Read the winner's row and treat this as a replay; if
            // the winner is still working, the caller gets a 409 telling it to
            // retry rather than a duplicate send.
            $winner = IdempotencyRecord::query()
                ->where('tenant_id', $tenantId)
                ->where('endpoint', $endpoint)
                ->where('idempotency_key', $key)
                ->firstOrFail();

            return $this->replay($winner, $hash);
        }

        try {
            $response = $callback();
        } catch (\Throwable $e) {
            // The key is released so a retry can try again. A failure that was
            // recorded as an idempotent response would make every retry return the
            // same error forever.
            DB::transaction(fn () => $record->delete());

            throw $e;
        }

        $record->forceFill([
            'response_status' => $response->getStatusCode(),
            'response_body' => json_decode((string) $response->getContent(), true) ?: null,
        ])->save();

        return $response;
    }

    /**
     * Returns the stored response, or refuses when the request differs.
     */
    private function replay(IdempotencyRecord $record, string $hash): Response
    {
        if (! hash_equals($record->request_hash, $hash)) {
            throw new ApiException(
                ErrorCode::IDEMPOTENCY_CONFLICT,
                'This Idempotency-Key was already used with a different request body.',
                ['reason' => 'idempotency_key_reused_with_different_body'],
            );
        }

        if ($record->response_status === null) {
            // Still in flight. Telling the client to retry is honest: the original
            // request is being processed and a second send would duplicate it.
            throw new ApiException(
                ErrorCode::CONFLICT,
                'An identical request is still being processed. Retry shortly.',
                ['reason' => 'idempotent_request_in_flight'],
            );
        }

        return response()->json(
            $record->response_body ?? [],
            $record->response_status,
        );
    }

    private function tenantId(): ?string
    {
        $context = app(TenantContext::class);

        return $context->has() ? $context->id() : null;
    }
}
