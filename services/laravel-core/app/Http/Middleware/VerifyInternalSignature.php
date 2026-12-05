<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;
use App\Support\InternalSigner;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies a signed internal request from another Elena service.
 *
 * ## Why the raw body matters
 *
 * The signature covers the exact bytes the caller sent. Laravel has already parsed
 * the JSON by the time a controller runs, and re-encoding it would produce
 * different bytes (key order, spacing, unicode escaping) and therefore a different
 * signature. `getContent()` is the untouched body for a JSON request, which is why
 * this middleware reads it rather than the validated array.
 *
 * ## Unknown paths are not authenticated into existence
 *
 * The signature is checked before the handler runs and after the route matched, so
 * a request to a route that does not exist gets a 404 from the router rather than a
 * 401 from this middleware. That ordering mirrors the Rust gateway's `route_layer`
 * choice.
 *
 * ## Callers never say who they are
 *
 * There is no `tenant_id` or `user_id` header to trust. A caller proves it holds a
 * key; the tenant a request concerns is resolved from data the platform already
 * owns (the device, the message). A signed caller cannot assert a tenant.
 */
final class VerifyInternalSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $body = (string) $request->getContent();

        /** @var array<string, string> $keys */
        $keys = (array) config('elena.internal_auth.keys');
        $window = (int) config('elena.internal_auth.replay_window_ms', 300000);

        // `verify()` addresses headers by their lowercased names, which is the form
        // HTTP actually uses. Passing the mixed-case constants would look right and
        // fail every request with `missing_headers`.
        $headers = [
            strtolower(InternalSigner::HEADER_KEY_ID) => $request->header(InternalSigner::HEADER_KEY_ID),
            strtolower(InternalSigner::HEADER_TIMESTAMP) => $request->header(InternalSigner::HEADER_TIMESTAMP),
            strtolower(InternalSigner::HEADER_SIGNATURE) => $request->header(InternalSigner::HEADER_SIGNATURE),
        ];

        $result = InternalSigner::verify(
            $headers,
            $request->method(),
            // The canonical path is the path *and* query with no host, matching the
            // Node and Rust signers byte for byte.
            $request->getRequestUri(),
            $body,
            $keys,
            $window,
        );

        if ($result['ok'] !== true) {
            throw new ApiException(
                ErrorCode::UNAUTHENTICATED,
                'The internal request signature could not be verified.',
                ['reason' => $result['code']],
            );
        }

        // The verified key id, so a handler can attribute the call without
        // re-reading (and re-parsing) the header.
        $request->attributes->set('internal_key_id', $result['key_id']);

        return $next($request);
    }
}
