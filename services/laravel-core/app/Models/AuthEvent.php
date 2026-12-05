<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An authentication event — the login history.
 *
 * Append-only. The model exposes no update or delete path in the domain, and no
 * column here can hold a credential: a login history that leaks a token would be
 * worse than none.
 *
 * `user_id` is nullable because a failed login may name an email that matches no
 * account, and recording that attempt is exactly what makes credential stuffing
 * visible.
 */
class AuthEvent extends Model
{
    use HasUuidV7;

    public const EVENT_LOGIN = 'login';

    public const EVENT_LOGOUT = 'logout';

    public const EVENT_FAILED_LOGIN = 'failed_login';

    public const EVENT_PASSWORD_RESET = 'password_reset';

    public const EVENT_PASSWORD_CHANGED = 'password_changed';

    public const EVENT_EMAIL_VERIFIED = 'email_verified';

    public const EVENT_TWO_FACTOR_CHALLENGE = 'two_factor_challenge';

    public const EVENT_TWO_FACTOR_ENABLED = 'two_factor_enabled';

    public const EVENT_TWO_FACTOR_DISABLED = 'two_factor_disabled';

    public const EVENT_SESSION_REVOKED = 'session_revoked';

    public const EVENT_ACCOUNT_SUSPENDED = 'account_suspended';

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'email',
        'event',
        'status',
        'reason',
        'ip',
        'user_agent',
        'request_id',
        'device_fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
