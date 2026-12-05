<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;

/**
 * An append-only audit record.
 *
 * There is no update or delete method in the domain layer, and none should be
 * added: an audit log that can be edited is not an audit log. Retention is
 * handled by partition detach, not by `DELETE`.
 *
 * `before`/`after` hold only the attributes that changed. Copying the whole row
 * would put password hashes and 2FA seeds into a log that operators read.
 */
class AuditLog extends Model
{
    use HasUuidV7;

    public $timestamps = false;

    protected $fillable = [
        'tenant_id',
        'actor_type',
        'actor_id',
        'action',
        'resource_type',
        'resource_id',
        'before',
        'after',
        'ip',
        'user_agent',
        'request_id',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
