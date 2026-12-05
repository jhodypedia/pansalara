<?php

namespace Tests\Support;

use App\Exceptions\ApiException;
use App\Support\Engine\EngineClient;
use App\Support\ErrorCode;

/**
 * A scriptable stand-in for the engine.
 *
 * The device service's policy is what these tests are about — was `CONNECTED`
 * written on the strength of an HTTP call, was a session actually purged, was a
 * transition recorded. Testing that against a real engine would mean needing a
 * real phone, which this environment does not have, and it would test the
 * package rather than our logic.
 *
 * So the seam is the client, and this fake records what was asked of it and
 * answers with whatever the test scripted. It is a hand-written fake rather than
 * a mock so the calls read as ordinary method calls in an assertion.
 */
final class FakeEngineClient extends EngineClient
{
    /**
     * Every call, in order, as `[operation, arguments]`.
     *
     * @var list<array{0: string, 1: array<string, mixed>}>
     */
    public array $calls = [];

    /** @var array{code: string, expires_in_s: int} */
    public array $pairingCode = ['code' => 'ABCD-1234', 'expires_in_s' => 60];

    /** @var array<string, mixed> */
    public array $statusResponse = [
        'deviceId' => 'x',
        'status' => 'CONNECTED',
        'authState' => 'AUTHENTICATED',
        'connectedAt' => null,
        'lastStatusCode' => null,
        'lastReason' => null,
    ];

    /** @var array<string, mixed> */
    public array $observationsResponse = [
        'observed' => [],
        'stored' => false,
    ];

    /** Set to throw from the next call, to simulate an unreachable or refusing engine. */
    public ?\Throwable $failWith = null;

    public function __construct() {}

    public function connect(string $deviceKey, string $method = 'pairing_code', ?string $phone = null, ?string $correlationId = null): array
    {
        $this->record('connect', ['device' => $deviceKey, 'method' => $method, 'phone' => $phone]);

        return [];
    }

    public function status(string $deviceKey): array
    {
        $this->record('status', ['device' => $deviceKey]);

        return $this->statusResponse;
    }

    public function requestPairingCode(string $deviceKey, string $phone, ?string $correlationId = null): array
    {
        $this->record('pairing-code', ['device' => $deviceKey, 'phone' => $phone]);

        return $this->pairingCode;
    }

    public function disconnect(string $deviceKey, ?string $correlationId = null): void
    {
        $this->record('disconnect', ['device' => $deviceKey]);
    }

    public function destroy(string $deviceKey, ?string $correlationId = null): void
    {
        $this->record('destroy', ['device' => $deviceKey]);
    }

    public function observations(string $deviceKey): array
    {
        $this->record('observations', ['device' => $deviceKey]);

        return $this->observationsResponse;
    }

    public function accountHealth(string $deviceKey): array
    {
        $this->record('account-health', ['device' => $deviceKey]);

        return [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function record(string $operation, array $arguments): void
    {
        if ($this->failWith !== null) {
            $error = $this->failWith;
            $this->failWith = null;

            throw $error;
        }

        $this->calls[] = [$operation, $arguments];
    }

    /**
     * @return list<string>
     */
    public function operations(): array
    {
        return array_map(static fn (array $call) => $call[0], $this->calls);
    }

    public function called(string $operation): bool
    {
        return in_array($operation, $this->operations(), true);
    }

    public function engineUnreachable(): ApiException
    {
        return new ApiException(
            ErrorCode::DEPENDENCY_UNAVAILABLE,
            'The WhatsApp engine is not reachable. The device state is unchanged.',
            ['reason' => 'engine_unreachable'],
        );
    }
}
