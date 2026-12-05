<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidV7;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One uploaded audience file and what became of it.
 *
 * ## The rejected rows are the useful part
 *
 * A count alone tells the customer their file was wrong; the rows tell them how. So
 * the failures are stored with their spreadsheet line number and a reason, and the
 * review screen is built on them rather than re-deriving anything.
 *
 * ## Import is not transactional across the whole file
 *
 * A file with 49,000 good rows and 1,000 bad ones imports the good ones and reports
 * the rest. Rejecting the entire file because of one malformed line would make a
 * 50,000-row import useless, and the customer's real fix — remove the bad rows — is
 * already expressed by the report.
 */
class ContactImport extends Model
{
    use BelongsToTenant, HasUuidV7;

    public const STATUSES = ['pending', 'parsing', 'completed', 'failed'];

    protected $table = 'contact_imports';

    protected $fillable = [
        'filename',
        'mime_type',
        'size_bytes',
        'status',
        'column_map',
        'total_rows',
        'imported_rows',
        'duplicate_rows',
        'rejected_rows_count',
        'suppressed_rows',
        'rejected_rows',
        'failure_reason',
        'storage_path',
        'created_by',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'column_map' => 'array',
            'rejected_rows' => 'array',
            'total_rows' => 'integer',
            'imported_rows' => 'integer',
            'duplicate_rows' => 'integer',
            'rejected_rows_count' => 'integer',
            'suppressed_rows' => 'integer',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ContactImport $import): void {
            if ($import->public_id === null) {
                $import->public_id = PublicId::generate('contact_import');
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isComplete(): bool
    {
        return $this->status === 'completed';
    }

    /**
     * The summary row the UI shows.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'id' => $this->public_id,
            'filename' => $this->filename,
            'status' => $this->status,
            'total_rows' => $this->total_rows,
            'imported_rows' => $this->imported_rows,
            'duplicate_rows' => $this->duplicate_rows,
            'rejected_rows' => $this->rejected_rows_count,
            'suppressed_rows' => $this->suppressed_rows,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
