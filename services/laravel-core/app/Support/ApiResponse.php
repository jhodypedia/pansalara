<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The single API response envelope.
 *
 * Success:
 *   { "success": true,  "message": "...", "data": ..., "meta": { "request_id": "..." } }
 * Error:
 *   { "success": false, "message": "...", "error": { "code": "...", ... }, "meta": {...} }
 *
 * Every response carries `meta.request_id` so a customer can quote it and an
 * operator can find the exact log line.
 */
final class ApiResponse
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(mixed $data = null, ?string $message = null, array $meta = [], int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => self::meta($meta),
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $error  Structured detail about the failure.
     * @param  array<string, mixed>  $meta
     * @param  mixed  $data  Diagnostic payload (e.g. probe results).
     */
    public static function error(
        string $code,
        string $message,
        array $error = [],
        array $meta = [],
        ?int $status = null,
        mixed $data = null,
    ): JsonResponse {
        $status ??= ErrorCode::httpStatus()[$code] ?? 500;

        $body = [
            'success' => false,
            'message' => $message,
            'error' => array_merge(['code' => $code], $error),
            'meta' => self::meta($meta),
        ];

        if ($data !== null) {
            $body['data'] = $data;
        }

        return response()->json($body, $status);
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function meta(array $meta = []): array
    {
        $request = app()->bound('request') ? app('request') : null;

        $requestId = $request instanceof Request
            ? ($request->attributes->get('request_id') ?? $request->header('X-Request-Id'))
            : null;

        return array_merge(['request_id' => $requestId], $meta);
    }
}
