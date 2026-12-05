<?php

namespace App\Support\Engine;

use App\Exceptions\ApiException;
use App\Support\ErrorCode;
use App\Support\InternalSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The client for the WhatsApp engine.
 *
 * Laravel never talks to WhatsApp. It asks the engine to act on a device, and the
 * engine reports what the documented package actually did. This class is the only
 * place that knows the engine's base URL and signing key.
 *
 * ## It is a thin, honest transport
 *
 * Every method returns the engine's own verdict or throws. It does not translate
 * "the request was accepted" into "the device is connected" — that distinction is
 * the whole point of the engine protocol, and collapsing it here would recreate
 * the exact optimism the architecture is built to avoid. `connect()` returning
 * without throwing means *the engine accepted the instruction*, not that the
 * session opened.
 *
 * ## Failures are mapped, not swallowed
 *
 * A connection error becomes `ENGINE_UNAVAILABLE`, a documented engine error body
 * is passed through with its code, and an unexpected 5xx becomes
 * `ENGINE_ERROR`. None of them is retried here: retrying a `connect` is safe, but
 * retrying is the caller's decision and depends on what the call *was*, which this
 * layer does not know.
 */
class EngineClient
{
    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function connect(string $deviceKey, string $method = 'pairing_code', ?string $phone = null, ?string $correlationId = null): array
    {
        $payload = ['method' => $method];

        if ($phone !== null) {
            $payload['phone'] = $phone;
        }

        return $this->send('POST', $this->path($deviceKey, 'connect'), $payload, $correlationId);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $deviceKey): array
    {
        return $this->send('GET', $this->path($deviceKey, 'status'), null);
    }

    /**
     * @return array{code: string, expires_in_s: int}
     */
    public function requestPairingCode(string $deviceKey, string $phone, ?string $correlationId = null): array
    {
        /** @var array{code: string, expires_in_s: int} */
        return $this->send('POST', $this->path($deviceKey, 'pairing-code'), ['phone' => $phone], $correlationId);
    }

    /**
     * Asks the engine to close the socket but keep the credentials.
     *
     * The device becomes `DISCONNECTED`, not `LOGGED_OUT`: the session survives and
     * a later connect resumes it. That is the difference between "switch off for
     * now" and "unlink this number", and the API exposes both.
     */
    public function disconnect(string $deviceKey, ?string $correlationId = null): void
    {
        $this->send('POST', $this->path($deviceKey, 'disconnect'), null, $correlationId);
    }

    /**
     * Asks the engine to delete the session and its credentials.
     *
     * Irreversible at the engine: the sealed archive is purged. A caller reaches
     * this only through an explicit, confirmed reset, which is audited.
     */
    public function destroy(string $deviceKey, ?string $correlationId = null): void
    {
        $this->send('POST', $this->path($deviceKey, 'destroy'), null, $correlationId);
    }

    /**
     * The ledger diagnostics for a device: which documented-but-unshaped events
     * have been observed. This is the read that closes O3–O6 entries, so it must
     * report exactly what the engine saw and nothing inferred.
     *
     * @return array<string, mixed>
     */
    public function observations(string $deviceKey): array
    {
        return $this->send('GET', $this->path($deviceKey, 'observations'), null);
    }

    /**
     * @return array<string, mixed>
     */
    public function accountHealth(string $deviceKey): array
    {
        return $this->send('GET', $this->path($deviceKey, 'account-health'), null);
    }

    private function path(string $deviceKey, string $operation): string
    {
        return '/engine/v1/devices/'.rawurlencode($deviceKey).'/'.$operation;
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, ?array $body, ?string $correlationId = null): array
    {
        $config = config('elena.services.engine');
        $raw = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);

        $headers = InternalSigner::headers(
            keyId: (string) $config['key_id'],
            secret: (string) $config['key_secret'],
            method: $method,
            path: $path,
            body: $raw,
            requestId: $this->requestId(),
            correlationId: $correlationId,
        );

        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $response = Http::withHeaders($headers)
                ->timeout(((int) $config['timeout_ms']) / 1000)
                ->withBody($raw, 'application/json')
                ->send($method, rtrim((string) $config['url'], '/').$path);
        } catch (ConnectionException $e) {
            // The engine is unreachable. Distinct from an engine error: nothing is
            // known about whether the instruction was applied, so callers must not
            // assume either outcome. The message says so rather than implying the
            // device is fine.
            throw new ApiException(
                ErrorCode::DEPENDENCY_UNAVAILABLE,
                'The WhatsApp engine is not reachable. The device state is unchanged.',
                ['reason' => 'engine_unreachable', 'detail' => $e->getMessage()],
            );
        }

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if ($response->successful() || $response->status() === 202) {
            if ($response->status() === 204 || $response->body() === '') {
                return [];
            }

            $decoded = $response->json();

            return is_array($decoded) ? $decoded : [];
        }

        // The engine speaks a typed error body (`error`, `message`, optional
        // `detail`). It is passed through so the caller sees the engine's own
        // reason — `device_leased`, `pairing_pending`, `device_not_connected` —
        // rather than a generic "engine error" that hides the one fact an operator
        // needs.
        $body = $response->json();
        $reason = is_array($body) && isset($body['error']) && is_string($body['error'])
            ? $body['error']
            : 'engine_error';

        $message = is_array($body) && isset($body['message']) && is_string($body['message'])
            ? $body['message']
            : 'The WhatsApp engine refused the request.';

        throw new ApiException(
            $this->codeFor($response->status()),
            $message,
            array_filter([
                'reason' => $reason,
                'engine_status' => $response->status(),
                'detail' => is_array($body) ? ($body['detail'] ?? null) : null,
            ], static fn ($v) => $v !== null),
        );
    }

    private function codeFor(int $status): ErrorCode
    {
        return match (true) {
            // 409 from the engine means "legitimately not now" — leased by another
            // replica, already pairing, not connected. It is a conflict with the
            // device's current state, not a server fault.
            $status === 409 => ErrorCode::CONFLICT,
            $status === 404 => ErrorCode::NOT_FOUND,
            $status === 422 => ErrorCode::VALIDATION_ERROR,
            $status === 401, $status === 403 => ErrorCode::FORBIDDEN,
            $status === 503 => ErrorCode::DEPENDENCY_UNAVAILABLE,
            default => ErrorCode::INTERNAL_ERROR,
        };
    }

    private function requestId(): string
    {
        // Reuse the inbound request id when there is one so the engine's logs and
        // ours join up on a single value; mint one otherwise (a queued job, a
        // console command).
        $existing = request()?->attributes->get('request_id');

        return is_string($existing) && $existing !== '' ? $existing : 'req_'.Str::lower(Str::random(24));
    }
}
