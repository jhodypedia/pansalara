<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns a request id and a correlation id to every request.
 *
 * - `X-Request-Id` from the client is honoured only if it looks like a sane id
 *   (bounded length, safe charset); otherwise one is generated. Trusting an
 *   arbitrary client value would let a caller poison log correlation.
 * - `X-Correlation-Id` is propagated when present and echoed back.
 * - Both ids are attached to the request, to the response headers, and to the
 *   log context.
 *
 * The log context is written through `Context` (a scoped binding) rather than
 * `logger()->withContext()`. The latter mutates the shared logger instance and
 * is never reset, so in a queue worker or Octane process every subsequent
 * request would inherit the first request's id. `Context` is scoped, is
 * flushed between requests, and is carried into queued jobs automatically.
 */
final class AssignRequestId
{
    private const MAX_ID_LENGTH = 64;

    private const ID_PATTERN = '/^[A-Za-z0-9_\-:.]+$/';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->sanitize($request->header('X-Request-Id')) ?? $this->generateId();

        $correlationId = $this->sanitize($request->header('X-Correlation-Id')) ?? $requestId;

        $request->attributes->set('request_id', $requestId);
        $request->attributes->set('correlation_id', $correlationId);

        // Resolve the same values anywhere in the app without threading the
        // request through: the exception renderer and the audit logger both
        // need them.
        app()->instance('request_id', $requestId);
        app()->instance('correlation_id', $correlationId);

        Context::add('request_id', $requestId);
        Context::add('correlation_id', $correlationId);

        $response = $next($request);

        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Correlation-Id', $correlationId);

        return $response;
    }

    private function sanitize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > self::MAX_ID_LENGTH) {
            return null;
        }

        return preg_match(self::ID_PATTERN, $value) === 1 ? $value : null;
    }

    private function generateId(): string
    {
        return 'req_'.bin2hex(random_bytes(12));
    }
}
