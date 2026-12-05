<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthEndpointTest extends TestCase
{
    // Readiness genuinely requires an applied schema, so the suite applies it.
    use RefreshDatabase;

    public function test_liveness_reports_ok_without_touching_dependencies(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'ok')
            ->assertJsonPath('data.service', 'laravel-core');

        $this->assertIsString($response->json('meta.request_id'));
        $this->assertNotEmpty($response->json('meta.request_id'));
    }

    public function test_readiness_probes_every_dependency_for_real(): void
    {
        $response = $this->getJson('/api/v1/ready');

        $response->assertOk()->assertJsonPath('data.status', 'ready');

        $names = collect($response->json('data.checks'))->pluck('name')->sort()->values()->all();
        $this->assertSame(['cache', 'database', 'redis', 'schema'], $names);

        foreach ($response->json('data.checks') as $check) {
            $this->assertTrue($check['ok'], "probe {$check['name']} failed: {$check['detail']}");
        }
    }

    public function test_readiness_fails_with_503_when_the_database_is_unreachable(): void
    {
        $original = config('database.connections.pgsql');

        try {
            config(['database.connections.pgsql.host' => '127.0.0.1']);
            config(['database.connections.pgsql.port' => 1]);
            config(['database.connections.pgsql.connect_timeout' => 1]);
            DB::purge('pgsql');

            $response = $this->getJson('/api/v1/ready');

            $response->assertStatus(503)
                ->assertJsonPath('success', false)
                ->assertJsonPath('error.code', 'DEPENDENCY_UNAVAILABLE')
                ->assertJsonPath('data.status', 'not_ready');

            $database = collect($response->json('data.checks'))->firstWhere('name', 'database');
            $this->assertFalse($database['ok']);
        } finally {
            config(['database.connections.pgsql' => $original]);
            DB::purge('pgsql');
            DB::reconnect('pgsql');
        }
    }

    public function test_version_endpoint_reports_the_running_runtime(): void
    {
        $response = $this->getJson('/api/v1/version');

        $response->assertOk()
            ->assertJsonPath('data.service', 'laravel-core')
            ->assertJsonPath('data.php', PHP_VERSION);

        $this->assertNotEmpty($response->json('data.laravel'));
    }
}
