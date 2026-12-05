<?php

namespace App\Models;

use App\Models\Concerns\HasUuidV7;
use Illuminate\Database\Eloquent\Model;

/**
 * A stored idempotency key and the response it produced.
 *
 * Deliberately **not** tenant-scoped by the global scope: the row is keyed by
 * `(tenant_id, endpoint, idempotency_key)` and read by the middleware before the
 * tenant context may be fully established in every path. Isolation is still
 * enforced at the SQL layer by RLS, which is the layer that matters; the model has
 * no scope because a lookup by key must be able to run in the same transaction
 * that is about to write the response.
 */
class IdempotencyRecord extends Model
{
    use HasUuidV7;

    protected $table = 'idempotency_records';

    protected $fillable = [
        'tenant_id',
        'idempotency_key',
        'endpoint',
        'request_hash',
        'response_status',
        'response_body',
        'resource_type',
        'resource_id',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public const UPDATED_AT = null;
}
