<?php

namespace App\Support\Auth;

use App\Models\AuthEvent;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Writes the login history.
 *
 * Every authentication attempt — success or failure — produces a row. The two
 * properties that matter:
 *
 *  - It never records a credential. There is no field for a password, token, or
 *    code, and `reason` is a fixed vocabulary.
 *  - It records a failed login for an email that matches no user. That is exactly
 *    the signal for credential-stuffing detection; skipping it would hide the
 *    attack.
 */
final class AuthEventLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function record(
        string $event,
        string $status,
        ?User $user = null,
        ?string $email = null,
        ?string $reason = null,
        ?Request $request = null,
        array $context = [],
    ): AuthEvent {
        $request ??= app()->bound('request') ? app('request') : null;

        $log = new AuthEvent;
        $log->forceFill([
            'user_id' => $user?->getKey(),
            // Normalise so the history is searchable regardless of how the caller
            // typed their address.
            'email' => $email !== null ? mb_strtolower(trim($email)) : null,
            'event' => $event,
            'status' => $status,
            'reason' => $reason,
            'ip' => $request?->ip(),
            'user_agent' => $this->boundedUserAgent($request),
            'request_id' => app()->bound('request_id') ? app('request_id') : null,
            'device_fingerprint' => $this->fingerprint($request),
            'created_at' => now(),
        ]);
        $log->save();

        return $log;
    }

    public function success(string $event, ?User $user, ?Request $request = null): AuthEvent
    {
        return $this->record($event, 'SUCCESS', $user, $user?->email, null, $request);
    }

    public function failure(string $event, ?string $email, string $reason, ?User $user = null, ?Request $request = null): AuthEvent
    {
        return $this->record($event, 'FAILURE', $user, $email, $reason, $request);
    }

    /**
     * A stable, non-reversible marker for "this device".
     *
     * A hash of user agent + a salt, not the raw pair: the goal is to notice that
     * a login came from somewhere new, not to build a device graph. The salt is
     * the application key, so the value cannot be dictionary-attacked from the
     * table alone.
     */
    private function fingerprint(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $agent = $request->userAgent();

        if (! is_string($agent) || $agent === '') {
            return null;
        }

        return hash_hmac('sha256', $agent, (string) config('app.key'));
    }

    private function boundedUserAgent(?Request $request): ?string
    {
        $agent = $request?->userAgent();

        return is_string($agent) ? mb_substr($agent, 0, 500) : null;
    }

    /**
     * Whether a successful login came from a device never seen before for this
     * user. Used to raise a "new device" signal; never used to block a login,
     * because a legitimate user on a new phone must still get in.
     */
    public function isNewDevice(User $user, ?Request $request = null): bool
    {
        $fingerprint = $this->fingerprint($request ?? (app()->bound('request') ? app('request') : null));

        if ($fingerprint === null) {
            return false;
        }

        return ! AuthEvent::query()
            ->where('user_id', $user->getKey())
            ->where('event', AuthEvent::EVENT_LOGIN)
            ->where('status', 'SUCCESS')
            ->where('device_fingerprint', $fingerprint)
            ->exists();
    }
}
