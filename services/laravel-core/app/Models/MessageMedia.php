<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A media attachment. Metadata only — the bytes live in object storage.
 *
 * `sha256` is the digest of the stored file, used for integrity checking and for
 * deduplication: the same file sent to 500 recipients is stored once and
 * referenced 500 times, which is the difference between a 2 MB campaign and a
 * 1 GB one.
 */
class MessageMedia extends Model
{
    use BelongsToTenant, HasUuidV7;

    protected $table = 'message_media';

    protected $fillable = [
        'message_id',
        'bucket',
        'object_key',
        'mime',
        'bytes',
        'sha256',
        'width',
        'height',
        'duration_ms',
        'caption',
    ];

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
