<?php

namespace App\Exceptions;

use App\Support\ApiResponse;
use App\Support\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Translates every throwable into the single API envelope.
 *
 * Rules that matter:
 *  - No internal detail (stack trace, SQL, file path) reaches a client outside
 *    of debug mode. In debug mode the trace is attached so developers are not
 *    blocked, and the response is still the same shape.
 *  - A `QueryException` never leaks SQL. It is logged in full and reported as an
 *    internal error.
 *  - A capability gap keeps its limitation reference.
 */
final class ApiExceptionRenderer
{
    public static function render(Throwable $e, Request $request): mixed
    {
        if (! self::wantsJson($request)) {
            return null;
        }

        return match (true) {
            $e instanceof ValidationException => ApiResponse::error(
                ErrorCode::VALIDATION_ERROR,
                $e->getMessage(),
                ['fields' => $e->errors()],
                status: 422,
            ),

            $e instanceof UnsupportedCapabilityException => ApiResponse::error(
                ErrorCode::UNSUPPORTED_CAPABILITY,
                $e->getMessage(),
                $e->toArray(),
                status: 422,
            ),

            $e instanceof ApiException => ApiResponse::error(
                $e->errorCode,
                $e->getMessage(),
                $e->toArray(),
                status: $e->status,
            ),

            $e instanceof AuthenticationException => ApiResponse::error(
                ErrorCode::UNAUTHENTICATED,
                'Authentication is required to access this resource.',
                status: 401,
            ),

            $e instanceof AuthorizationException => ApiResponse::error(
                ErrorCode::FORBIDDEN,
                $e->getMessage() !== '' ? $e->getMessage() : 'You are not allowed to perform this action.',
                status: 403,
            ),

            $e instanceof ModelNotFoundException => ApiResponse::error(
                ErrorCode::NOT_FOUND,
                'The requested resource was not found.',
                status: 404,
            ),

            $e instanceof NotFoundHttpException => ApiResponse::error(
                ErrorCode::NOT_FOUND,
                'The requested endpoint was not found.',
                status: 404,
            ),

            $e instanceof QueryException => self::queryException($e),

            $e instanceof HttpExceptionInterface => ApiResponse::error(
                self::httpCodeToErrorCode($e->getStatusCode()),
                $e->getMessage() !== '' ? $e->getMessage() : 'The request could not be completed.',
                status: $e->getStatusCode(),
            ),

            default => self::internal($e),
        };
    }

    private static function queryException(QueryException $e): mixed
    {
        report($e);

        return ApiResponse::error(
            ErrorCode::INTERNAL_ERROR,
            'The request could not be completed.',
            status: 500,
        );
    }

    private static function internal(Throwable $e): mixed
    {
        report($e);

        $details = [];

        if (config('app.debug') === true) {
            $details['exception'] = $e::class;
            $details['message'] = $e->getMessage();
            $details['trace'] = collect($e->getTrace())
                ->take(10)
                ->map(static fn (array $frame) => sprintf(
                    '%s%s%s',
                    $frame['file'] ?? '[internal]',
                    isset($frame['line']) ? ':'.$frame['line'] : '',
                    isset($frame['function']) ? ' '.$frame['function'].'()' : '',
                ))
                ->all();
        }

        return ApiResponse::error(
            ErrorCode::INTERNAL_ERROR,
            'An unexpected error occurred. Quote the request id when reporting it.',
            $details,
            status: 500,
        );
    }

    private static function httpCodeToErrorCode(int $status): string
    {
        return match ($status) {
            400 => ErrorCode::VALIDATION_ERROR,
            401 => ErrorCode::UNAUTHENTICATED,
            403 => ErrorCode::FORBIDDEN,
            404 => ErrorCode::NOT_FOUND,
            405 => ErrorCode::METHOD_NOT_ALLOWED,
            409 => ErrorCode::CONFLICT,
            422 => ErrorCode::VALIDATION_ERROR,
            429 => ErrorCode::RATE_LIMITED,
            503 => ErrorCode::DEPENDENCY_UNAVAILABLE,
            default => ErrorCode::INTERNAL_ERROR,
        };
    }

    private static function wantsJson(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }
}
