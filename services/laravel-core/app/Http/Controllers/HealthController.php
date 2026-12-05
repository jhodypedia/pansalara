<?php

namespace App\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\HealthProbe;
use Illuminate\Http\JsonResponse;

/**
 * Liveness and readiness.
 *
 * `/api/v1/health` is liveness: the process is up and can serve a request. It
 * does not touch any dependency, because a slow database must not cause an
 * orchestrator to restart a healthy process.
 *
 * `/api/v1/ready` is readiness: every dependency this service needs was probed
 * and answered. It returns 503 when any probe fails.
 */
final class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return ApiResponse::success([
            'status' => 'ok',
            'service' => 'laravel-core',
            'version' => config('app.version', '0.1.0'),
            'uptime_s' => (int) (microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))),
        ]);
    }

    public function ready(): JsonResponse
    {
        $checks = [
            HealthProbe::database(),
            HealthProbe::redis(),
            HealthProbe::cache(),
            HealthProbe::schema(),
        ];

        $ready = collect($checks)->every(static fn (array $check) => $check['ok']);

        $payload = [
            'status' => $ready ? 'ready' : 'not_ready',
            'checks' => $checks,
        ];

        return $ready
            ? ApiResponse::success($payload)
            : ApiResponse::error(
                'DEPENDENCY_UNAVAILABLE',
                'One or more dependencies are unavailable.',
                status: 503,
                data: $payload,
            );
    }

    public function version(): JsonResponse
    {
        return ApiResponse::success([
            'service' => 'laravel-core',
            'version' => config('app.version', '0.1.0'),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'environment' => app()->environment(),
        ]);
    }
}
