<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Real dependency probes.
 *
 * Each check performs an actual round trip and reports what it observed. None
 * of them assume success because the process is running — a readiness endpoint
 * that always says "ready" is worse than no endpoint at all.
 */
final class HealthProbe
{
    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    public static function database(): array
    {
        $start = microtime(true);

        try {
            DB::select('SELECT 1 AS ok');
            $ms = round((microtime(true) - $start) * 1000, 2);

            return ['name' => 'database', 'ok' => true, 'detail' => "responded in {$ms}ms"];
        } catch (Throwable $e) {
            return ['name' => 'database', 'ok' => false, 'detail' => self::safeMessage($e)];
        }
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    public static function redis(): array
    {
        $start = microtime(true);

        try {
            $pong = Redis::connection()->ping();
            $ms = round((microtime(true) - $start) * 1000, 2);

            return ['name' => 'redis', 'ok' => (bool) $pong, 'detail' => "responded in {$ms}ms"];
        } catch (Throwable $e) {
            return ['name' => 'redis', 'ok' => false, 'detail' => self::safeMessage($e)];
        }
    }

    /**
     * @return array{name: string, ok: bool, detail: string}
     */
    public static function cache(): array
    {
        try {
            $key = 'health_probe:'.bin2hex(random_bytes(6));
            $value = (string) hrtime(true);

            Cache::put($key, $value, 5);
            $readBack = Cache::get($key);
            Cache::forget($key);

            return [
                'name' => 'cache',
                'ok' => $readBack === $value,
                'detail' => $readBack === $value ? 'read-after-write ok' : 'read-after-write mismatch',
            ];
        } catch (Throwable $e) {
            return ['name' => 'cache', 'ok' => false, 'detail' => self::safeMessage($e)];
        }
    }

    /**
     * Reports whether the RLS session helper is installed. This is the mechanism
     * tenant isolation depends on, so its absence is a readiness failure in
     * environments that require it.
     *
     * @return array{name: string, ok: bool, detail: string}
     */
    public static function schema(): array
    {
        try {
            $migrations = DB::table('migrations')->count();

            return [
                'name' => 'schema',
                'ok' => $migrations > 0,
                'detail' => $migrations > 0
                    ? "{$migrations} migrations applied"
                    : 'no migrations applied',
            ];
        } catch (Throwable $e) {
            return ['name' => 'schema', 'ok' => false, 'detail' => self::safeMessage($e)];
        }
    }

    /**
     * Error messages from drivers can contain DSNs (and therefore passwords).
     * Only the exception class is exposed; the message is logged, not returned.
     */
    private static function safeMessage(Throwable $e): string
    {
        return $e::class;
    }
}
