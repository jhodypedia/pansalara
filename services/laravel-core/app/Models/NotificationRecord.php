<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;

/**
 * An in-app notification for a user inside a tenant.
 */
class NotificationRecord extends Model
{
    use BelongsToTenant, HasUuidV7;

    protected $table = 'notifications';

    /**
     * A notification is written once and then only marked read. The table has
     * `created_at` but no `updated_at` (DATABASE.md §12).
     */
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'body',
        'data',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }
}
