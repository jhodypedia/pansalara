<?php

namespace Tests\Feature;

use App\Exceptions\ApiException;
use App\Exceptions\UnsupportedCapabilityException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Verifies that every failure path produces the documented envelope, and that
 * no internal detail escapes.
 */
class ErrorEnvelopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Temporary routes registered on the fly so the renderer is exercised
        // through the real HTTP kernel rather than by calling it directly.
        Route::middleware('api')->prefix('api/v1/__test')->group(function (): void {
            Route::get('/not-found', fn () => throw ApiException::notFound('Campaign not found.'));
            Route::get('/forbidden', fn () => throw ApiException::forbidden());
            Route::get('/conflict', fn () => throw ApiException::conflict('Already running.'));
            Route::get('/unsupported', fn () => throw new UnsupportedCapabilityException(
                'send_sticker',
                'docs/BAILEYS_LIMITATIONS.md L3.2',
            ));
            Route::get('/boom', fn () => throw new \RuntimeException('secret internal detail'));
        });
    }

    public function test_not_found_uses_the_envelope(): void
    {
        $this->getJson('/api/v1/__test/not-found')
            ->assertStatus(404)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'NOT_FOUND')
            ->assertJsonPath('message', 'Campaign not found.');
    }

    public function test_forbidden_uses_the_envelope(): void
    {
        $this->getJson('/api/v1/__test/forbidden')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_conflict_uses_the_envelope(): void
    {
        $this->getJson('/api/v1/__test/conflict')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CONFLICT');
    }

    public function test_unsupported_capability_preserves_the_limitation_reference(): void
    {
        $response = $this->getJson('/api/v1/__test/unsupported');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'UNSUPPORTED_CAPABILITY')
            ->assertJsonPath('error.capability', 'send_sticker')
            ->assertJsonPath('error.limitation_ref', 'docs/BAILEYS_LIMITATIONS.md L3.2');
    }

    public function test_internal_exception_does_not_leak_its_message(): void
    {
        config(['app.debug' => false]);

        $response = $this->getJson('/api/v1/__test/boom');

        $response->assertStatus(500)
            ->assertJsonPath('error.code', 'INTERNAL_ERROR');

        $this->assertStringNotContainsString('secret internal detail', $response->getContent());
    }

    public function test_unknown_api_route_returns_a_json_404_not_html(): void
    {
        $this->getJson('/api/v1/definitely-not-a-route')
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_every_response_carries_a_request_id(): void
    {
        foreach (['/api/v1/health', '/api/v1/__test/not-found', '/api/v1/definitely-not-a-route'] as $path) {
            $response = $this->getJson($path);
            $this->assertNotEmpty($response->json('meta.request_id'), "missing request id on {$path}");
        }
    }
}
