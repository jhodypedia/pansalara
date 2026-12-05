<?php

namespace App\Http\Controllers\Contacts;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\ContactImport;
use App\Support\ApiResponse;
use App\Support\Contacts\ContactImporter;
use App\Support\ErrorCode;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Audience import: upload, inspect, run, review, export.
 *
 * ## Two steps, not one
 *
 * Uploading stores the file and reads its header; running the import is a second
 * call. That split exists because the column mapping is a guess, and a guess the
 * customer can correct *before* fifty thousand rows are written is worth far more
 * than one they discover afterwards. It also means a re-run uses the mapping they
 * confirmed rather than re-guessing.
 *
 * ## The rejected rows are a first-class response
 *
 * `GET /contacts/imports/{id}` returns the failures with their spreadsheet line
 * numbers. The only action a customer can take is to fix the sheet, and they cannot
 * do that from a count.
 */
final class ContactImportController extends Controller
{
    public function __construct(private readonly ContactImporter $importer) {}

    /**
     * Uploads a file and returns the detected column mapping.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file'],
        ]);

        $file = $request->file('file');

        $validated = $this->importer->validateUpload($file);

        // Stored under a tenant-scoped path so a leaked path is not a cross-tenant
        // read, and so a cleanup job can delete a workspace's uploads wholesale.
        $path = $file->storeAs(
            'imports/'.app(TenantContext::class)->id(),
            Str::uuid7()->toString().'.'.$validated['extension'],
            'local',
        );

        $absolute = Storage::disk('local')->path($path);

        $inspection = $this->importer->inspect($absolute);

        $import = ContactImport::create([
            'filename' => $file->getClientOriginalName(),
            'mime_type' => $validated['mime'],
            'size_bytes' => $file->getSize(),
            'status' => 'pending',
            'column_map' => $inspection['map'],
            'storage_path' => $path,
            'created_by' => auth()->id(),
        ]);

        return ApiResponse::success([
            'import' => $import->summary(),
            'headers' => $inspection['headers'],
            'detected_map' => $inspection['map'],
            'unmapped_headers' => $inspection['unmapped'],
        ], 'File uploaded. Confirm the mapping and start the import.', status: 201);
    }

    /**
     * Runs a pending import.
     */
    public function run(string $import): JsonResponse
    {
        $record = $this->resolve($import);

        if ($record->status === 'parsing') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This import is already running.',
                ['reason' => 'already_parsing'],
            );
        }

        if ($record->status === 'completed') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This import has already completed. Upload the file again to re-import.',
                ['reason' => 'already_completed'],
            );
        }

        if ($record->storage_path === null || ! Storage::disk('local')->exists($record->storage_path)) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'The uploaded file is no longer available. Upload it again.',
                ['reason' => 'file_missing'],
            );
        }

        // A caller may override the mapping; otherwise the one detected at upload
        // is used, which is what the customer reviewed.
        $map = $record->column_map;

        if (request()->filled('column_map')) {
            $map = $this->validateMap((array) request()->input('column_map'), (array) $record->column_map);
        }

        $record->forceFill([
            'status' => 'parsing',
            'column_map' => $map,
            'started_at' => now(),
        ])->save();

        $path = Storage::disk('local')->path($record->storage_path);

        try {
            $result = $this->importer->parse($path, $record->tenant, $map);
        } catch (ApiException $e) {
            $record->forceFill([
                'status' => 'failed',
                'failure_reason' => $e->getMessage(),
                'completed_at' => now(),
            ])->save();

            throw $e;
        }

        $record->forceFill([
            'status' => 'completed',
            'total_rows' => $result['total_rows'],
            'imported_rows' => $result['imported_rows'],
            'duplicate_rows' => $result['duplicate_rows'],
            'suppressed_rows' => $result['suppressed_rows'],
            'rejected_rows_count' => $result['rejected_rows'],
            'rejected_rows' => $result['rejections'],
            'completed_at' => now(),
        ])->save();

        return ApiResponse::success(
            ['import' => $record->summary()],
            'Import completed.',
        );
    }

    public function index(Request $request): JsonResponse
    {
        $page = ContactImport::query()
            ->orderByDesc('created_at')
            ->paginate(min((int) $request->integer('per_page', 25), 100));

        return ApiResponse::success(
            ['imports' => collect($page->items())->map(fn (ContactImport $i) => $i->summary())->all()],
            meta: ['pagination' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ]],
        );
    }

    /**
     * The import, including every rejection kept.
     */
    public function show(string $import): JsonResponse
    {
        $record = $this->resolve($import);

        return ApiResponse::success([
            'import' => $record->summary() + [
                'column_map' => $record->column_map,
                'rejections' => $record->rejected_rows ?? [],
                // Stated rather than inferred: a customer looking at 500 rejections
                // needs to know whether that is all of them.
                'rejection_detail_truncated' => ($record->rejected_rows_count ?? 0) > count($record->rejected_rows ?? []),
            ],
        ]);
    }

    /**
     * Streams the rejections as CSV, so the customer can fix their sheet directly.
     */
    public function rejections(string $import): StreamedResponse
    {
        $record = $this->resolve($import);

        $rows = $record->rejected_rows ?? [];

        return response()->streamDownload(function () use ($rows): void {
            $handle = fopen('php://output', 'wb');

            fputcsv($handle, ['row', 'reason', 'detail'], escape: '\\');

            foreach ($rows as $rejection) {
                fputcsv($handle, [
                    $rejection['row'] ?? '',
                    $rejection['reason'] ?? '',
                    $rejection['detail'] ?? '',
                ], escape: '\\');
            }

            fclose($handle);
        }, 'import-'.$record->public_id.'-rejections.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    public function destroy(string $import): JsonResponse
    {
        $record = $this->resolve($import);

        // The contacts it created stay: deleting the import deletes the report, not
        // the people. Removing contacts a customer imported would be a data-loss
        // surprise with no confirmation step.
        if ($record->storage_path !== null) {
            Storage::disk('local')->delete($record->storage_path);
        }

        $record->delete();

        return ApiResponse::success(null, 'Import deleted. The contacts it created were kept.');
    }

    /**
     * A template with the accepted headers, so a customer does not have to guess.
     */
    public function template(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'wb');

            fputcsv($handle, ['phone', 'name', 'first_name', 'company', 'email', 'tags'], escape: '\\');
            fputcsv($handle, ['+15551234567', 'Ada Lovelace', 'Ada', 'Analytical Engines', 'ada@example.test', 'vip,newsletter'], escape: '\\');

            fclose($handle);
        }, 'contact-import-template.csv', ['Content-Type' => 'text/csv']);
    }

    private function resolve(string $publicId): ContactImport
    {
        return ContactImport::query()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * Validates a caller-supplied mapping.
     *
     * Only the known keys are accepted, and only integer column indexes. Letting an
     * arbitrary key through would write it into `contacts.attributes`, where it
     * becomes a placeholder nobody can resolve.
     *
     * @param  array<string, mixed>  $requested
     * @param  array<string, mixed>  $detected
     * @return array<string, int>
     */
    private function validateMap(array $requested, array $detected): array
    {
        $allowed = ['phone', 'name', 'first_name', 'company', 'email', 'tags'];

        $map = [];

        foreach ($requested as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                continue;
            }

            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                throw new ApiException(
                    ErrorCode::VALIDATION_ERROR,
                    'A column mapping value must be a column index.',
                    ['reason' => 'invalid_column_map', 'column' => $key],
                );
            }

            $map[$key] = (int) $value;
        }

        if (! isset($map['phone'])) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The mapping must include a phone column.',
                ['reason' => 'missing_phone_column'],
            );
        }

        return $map;
    }
}
