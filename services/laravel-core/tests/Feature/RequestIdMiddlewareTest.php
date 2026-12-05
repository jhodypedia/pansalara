<?php

namespace Tests\Feature;

use Tests\TestCase;

class RequestIdMiddlewareTest extends TestCase
{
    public function test_generates_a_request_id_when_the_client_sends_none(): void
    {
        $response = $this->getJson('/api/v1/health');

        $requestId = $response->headers->get('X-Request-Id');

        $this->assertNotNull($requestId);
        $this->assertStringStartsWith('req_', $requestId);
        $this->assertSame($requestId, $response->json('meta.request_id'));
    }

    public function test_honours_a_well_formed_client_request_id(): void
    {
        $response = $this->getJson('/api/v1/health', ['X-Request-Id' => 'client-supplied-id-123']);

        $this->assertSame('client-supplied-id-123', $response->headers->get('X-Request-Id'));
        $this->assertSame('client-supplied-id-123', $response->json('meta.request_id'));
    }

    public function test_rejects_a_malformed_client_request_id_instead_of_trusting_it(): void
    {
        $response = $this->getJson('/api/v1/health', [
            'X-Request-Id' => str_repeat('a', 500).'<script>',
        ]);

        $requestId = $response->headers->get('X-Request-Id');

        $this->assertStringStartsWith('req_', $requestId);
        $this->assertStringNotContainsString('<script>', $requestId);
    }

    public function test_propagates_a_correlation_id_and_echoes_it_back(): void
    {
        $response = $this->getJson('/api/v1/health', ['X-Correlation-Id' => 'cor_campaign_42']);

        $this->assertSame('cor_campaign_42', $response->headers->get('X-Correlation-Id'));
    }

    public function test_defaults_the_correlation_id_to_the_request_id(): void
    {
        $response = $this->getJson('/api/v1/health', ['X-Request-Id' => 'req_abc']);

        $this->assertSame('req_abc', $response->headers->get('X-Correlation-Id'));
    }
}
