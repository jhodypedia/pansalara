<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single-use two-factor recovery code.
 *
 * Only the hash is stored. The plaintext is shown to the user once, at enrolment
 * or regeneration, and is unrecoverable afterwards — which is the correct
 * behaviour for a credential, and the reason the UI must offer a download.
 */
class TwoFactorRecoveryCode extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'code_hash',
        'used_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
