<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * A platform account.
 *
 * A user is global, not tenant-owned: the same person may belong to several
 * tenants. Nothing tenant-scoped hangs off this model directly — it hangs off
 * `tenant_members`, which is what the tenant resolver reads.
 *
 * `password_hash` rather than `password`: the column name makes it obvious in a
 * query log that the value is a digest, and it is in `$hidden` so a careless
 * `toArray()` cannot leak it.
 */
#[Hidden(['password_hash', 'remember_token', 'two_factor_secret'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuidV7, Notifiable;

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'password_hash',
    ];

    /**
     * The authenticatable password column.
     *
     * Laravel's guard reads `getAuthPassword()`, which returns `$this->password`
     * by default. The column is `password_hash`, so both the getter and the
     * mutator are overridden rather than adding a second, shadow column.
     */
    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'deleted_at' => 'datetime',
            // Encrypted at rest with the application key. A dump of the table
            // alone does not yield a usable TOTP seed.
            'two_factor_secret' => 'encrypted',
        ];
    }

    /**
     * Hashing is configured in `config/hashing.php` (argon2id). Setting the
     * attribute through this mutator means every write path hashes, including a
     * factory or a seeder that assigns a plaintext value.
     */
    public function setPasswordHashAttribute(?string $value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['password_hash'] = null;

            return;
        }

        // Already a digest (e.g. re-saving a loaded model) — do not double-hash.
        if (password_get_info($value)['algo'] !== null && password_get_info($value)['algo'] !== 0) {
            $this->attributes['password_hash'] = $value;

            return;
        }

        $this->attributes['password_hash'] = app('hash')->make($value);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMember::class);
    }

    public function tenants()
    {
        return $this->belongsToMany(Tenant::class, 'tenant_members')
            ->using(TenantMember::class)
            ->withPivot(['status', 'joined_at'])
            ->wherePivot('status', 'ACTIVE');
    }

    public function authEvents(): HasMany
    {
        return $this->hasMany(AuthEvent::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'ACTIVE' && $this->deleted_at === null;
    }

    public function hasTwoFactorEnabled(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /**
     * The password reset mail.
     *
     * Overridden because Laravel's default notification links to a route named
     * `password.reset`, which this API-only application does not define — sending
     * it would throw `Route [password.reset] not defined` at the moment a user
     * asks for help recovering their account, i.e. the worst possible time.
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * The verification mail.
     *
     * Same reason: the default builds a `verification.verify` URL that does not
     * exist here, so a verification email could never be sent.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }
}
