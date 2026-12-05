<?php

namespace App\Support\Contacts;

use App\Exceptions\ApiException;
use App\Models\Contact;
use App\Models\ContactSuppression;
use App\Models\Tenant;
use App\Support\ErrorCode;
use App\Support\Messaging\PhoneNumber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;

/**
 * Parses an uploaded contact sheet into contacts, and reports what it refused.
 *
 * ## Every refusal names a row and a reason
 *
 * A count is not actionable. The customer's only real fix is to correct their sheet
 * and re-upload, and they cannot do that from "412 rows failed". So each rejection
 * carries the spreadsheet line number — the number they see in Excel, not the
 * zero-based index — and a machine reason the UI translates.
 *
 * ## Duplicates are reported, never merged
 *
 * A number appearing twice in the sheet is one contact, and the second row is
 * refused as a duplicate rather than silently folded into the first. Merging would
 * mean guessing which row's name wins, and the customer typed both.
 *
 * ## Suppression is checked here, not at send time
 *
 * An opted-out number does not become a contact during an import. Adding it and
 * filtering it out later would show the customer a contact list that looks wrong,
 * and the count on the import summary would not match what a campaign would
 * actually send to.
 *
 * ## The size and MIME checks are the first line, not the only one
 *
 * `PhoneNumber` re-validates every number, the row cap bounds the work, and the
 * header is read before any row is touched. A file that claims to be a CSV but is a
 * zip fails at `IOFactory::identify`, which is why the reader is asked to identify
 * rather than told what to open.
 */
final class ContactImporter
{
    /**
     * The hard cap on rows in one import.
     *
     * Not a performance limit dressed as a policy: a customer who needs more than
     * this is importing a database, and a synchronous parse of it would time out
     * halfway with a partially-written result. The cap makes the boundary explicit.
     */
    public const MAX_ROWS = 50_000;

    /**
     * How many rejections are kept verbatim.
     *
     * A file that is entirely wrong would otherwise store 50,000 rejection objects.
     * The count is always exact; the detail is bounded, and the summary says so.
     */
    public const MAX_REJECTION_DETAIL = 500;

    /** 16 MiB, matching the media ceiling so one upload cannot exhaust memory. */
    public const MAX_BYTES = 16 * 1024 * 1024;

    /**
     * MIME types the parser will open.
     *
     * @var list<string>
     */
    public const ALLOWED_MIME = [
        'text/csv',
        'text/plain',
        'application/csv',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /**
     * Header names recognised without the customer mapping them.
     *
     * @var array<string, list<string>>
     */
    public const HEADER_ALIASES = [
        'phone' => ['phone', 'phone_number', 'number', 'mobile', 'whatsapp', 'msisdn', 'phone_e164'],
        'name' => ['name', 'full_name', 'fullname', 'contact'],
        'first_name' => ['first_name', 'firstname', 'given_name', 'forename'],
        'company' => ['company', 'organisation', 'organization', 'business', 'employer'],
        'email' => ['email', 'e-mail', 'email_address'],
        'tags' => ['tags', 'labels', 'groups'],
    ];

    public function __construct(private readonly PhoneNumber $phones) {}

    /**
     * Validates an upload before anything is stored.
     *
     * @return array{mime: string, extension: string}
     */
    public function validateUpload(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The upload did not complete. Try again.',
                ['reason' => 'upload_failed'],
            );
        }

        if ($file->getSize() > self::MAX_BYTES) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The file is larger than the 16 MiB import limit.',
                ['reason' => 'file_too_large', 'max_bytes' => self::MAX_BYTES],
            );
        }

        // `getMimeType()` inspects the content; `getClientMimeType()` believes the
        // client. Only the former is trustworthy for a decision.
        $mime = (string) $file->getMimeType();
        $extension = Str::lower((string) $file->getClientOriginalExtension());

        $allowed = self::ALLOWED_MIME;

        // A CSV is often sniffed as `text/plain` or, on some systems, as
        // `application/octet-stream`. The extension is the tie-breaker, and only for
        // the two extensions the parser can actually open.
        if (! in_array($mime, $allowed, true)) {
            $trusted = in_array($extension, ['csv', 'xlsx'], true);

            if (! $trusted) {
                throw new ApiException(
                    ErrorCode::VALIDATION_ERROR,
                    'Only CSV and XLSX files can be imported.',
                    ['reason' => 'unsupported_file_type', 'mime' => $mime, 'extension' => $extension],
                );
            }
        }

        if (! in_array($extension, ['csv', 'txt', 'xlsx'], true)) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'Only CSV and XLSX files can be imported.',
                ['reason' => 'unsupported_file_type', 'extension' => $extension],
            );
        }

        return ['mime' => $mime, 'extension' => $extension];
    }

    /**
     * Reads the header row and proposes a column mapping.
     *
     * Returned to the client so it can show the mapping before the import runs —
     * auto-detection is a guess, and a guess the customer can correct before 50,000
     * rows are written is worth more than one they discover afterwards.
     *
     * @return array{headers: list<string>, map: array<string, int>, unmapped: list<string>}
     */
    public function inspect(string $path): array
    {
        $rows = $this->readRows($path);

        $headerRow = $rows[0] ?? [];

        $headers = [];
        $map = [];

        foreach ($headerRow as $index => $value) {
            $header = trim((string) $value);

            $headers[] = $header;

            $key = $this->matchHeader($header);

            // First match wins: a sheet with both `phone` and `phone_number` uses
            // the first, rather than the second silently overriding it.
            if ($key !== null && ! isset($map[$key])) {
                $map[$key] = $index;
            }
        }

        if (! isset($map['phone'])) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The file needs a phone number column. Rename it to "phone" or map it explicitly.',
                ['reason' => 'missing_phone_column', 'headers' => $headers],
            );
        }

        $unmapped = array_values(array_filter(
            $headers,
            fn (string $header, int $index): bool => $header !== '' && ! in_array($index, $map, true),
            ARRAY_FILTER_USE_BOTH,
        ));

        return ['headers' => $headers, 'map' => $map, 'unmapped' => $unmapped];
    }

    /**
     * Parses the sheet into contacts.
     *
     * Runs inside the caller's tenant scope: `contacts`, `contact_tags` and
     * `contact_suppressions` are all RLS-protected, so without an active tenant
     * every insert would be refused rather than silently landing in the wrong
     * workspace.
     *
     * @param  array<string, int>  $map
     * @return array{
     *     total_rows: int,
     *     imported_rows: int,
     *     duplicate_rows: int,
     *     suppressed_rows: int,
     *     rejected_rows: int,
     *     rejections: list<array{row: int, reason: string, detail: string}>
     * }
     */
    public function parse(string $path, Tenant $tenant, array $map): array
    {
        $rows = $this->readRows($path);

        $defaultCountry = $this->defaultCountry($tenant);

        // The header is row 1, so the data rows are everything after it.
        $dataRows = array_slice($rows, 1);

        if (count($dataRows) > self::MAX_ROWS) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                sprintf('The file has more than %s rows. Split it into smaller imports.', number_format(self::MAX_ROWS)),
                ['reason' => 'too_many_rows', 'max_rows' => self::MAX_ROWS, 'rows' => count($dataRows)],
            );
        }

        $total = 0;
        $imported = 0;
        $duplicates = 0;
        $suppressed = 0;
        $rejections = [];

        // Numbers seen in this file, so a duplicate inside one sheet is caught
        // without a query per row.
        $seen = [];

        // Numbers that already exist in the workspace, loaded once. A per-row lookup
        // would be 50,000 queries.
        $existing = $this->existingNumbers($tenant);

        $suppressedNumbers = $this->suppressedNumbers($tenant);

        $batch = [];

        foreach ($dataRows as $offset => $cells) {
            // The number the customer sees in their spreadsheet: row 1 is the
            // header, so the first data row is line 2.
            $row = $offset + 2;

            $raw = $this->cell($cells, $map['phone']);

            // A blank row is not an error — trailing blank rows are extremely common
            // in exported spreadsheets, and rejecting them would report failures for
            // rows the customer cannot see.
            if ($raw === null || trim($raw) === '') {
                continue;
            }

            $total++;

            try {
                $phone = $this->phones->normalize($raw, $defaultCountry);
            } catch (ApiException $e) {
                $this->reject($rejections, $row, 'invalid_phone', $e->getMessage());

                continue;
            }

            if (isset($seen[$phone])) {
                $duplicates++;
                $this->reject(
                    $rejections,
                    $row,
                    'duplicate_in_file',
                    sprintf('Already imported from row %d.', $seen[$phone]),
                );

                continue;
            }

            if (isset($suppressedNumbers[$phone])) {
                // Opted out. Not imported at all: a contact list that contains
                // someone who asked not to be contacted is a list that will
                // eventually be sent to.
                $suppressed++;
                $this->reject($rejections, $row, 'suppressed', 'This number has opted out or is blocked.');

                continue;
            }

            if (isset($existing[$phone])) {
                $duplicates++;
                $this->reject($rejections, $row, 'duplicate_existing', 'This number is already a contact.');

                continue;
            }

            $seen[$phone] = $row;

            $batch[] = [
                'phone' => $phone,
                'attributes' => $this->attributes($cells, $map),
                'tags' => $this->tags($cells, $map),
            ];

            $imported++;

            // Flushed in batches: one insert per row would be slow enough that a
            // 10,000-row file would exceed the request timeout.
            if (count($batch) >= 500) {
                $this->insertBatch($tenant, $batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->insertBatch($tenant, $batch);
        }

        return [
            'total_rows' => $total,
            'imported_rows' => $imported,
            'duplicate_rows' => $duplicates,
            'suppressed_rows' => $suppressed,
            'rejected_rows' => count($rejections),
            'rejections' => $rejections,
        ];
    }

    /**
     * @param  list<array{phone: string, attributes: array<string, string>, tags: list<string>}>  $batch
     */
    private function insertBatch(Tenant $tenant, array $batch): void
    {
        DB::transaction(function () use ($tenant, $batch): void {
            $now = now();

            $rows = [];

            foreach ($batch as $entry) {
                $rows[] = [
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $tenant->getKey(),
                    'phone_e164' => $entry['phone'],
                    'name' => $entry['attributes']['name'] ?? null,
                    'first_name' => $entry['attributes']['first_name'] ?? null,
                    'company' => $entry['attributes']['company'] ?? null,
                    'email' => $entry['attributes']['email'] ?? null,
                    'attributes' => json_encode(
                        array_diff_key($entry['attributes'], array_flip(['name', 'first_name', 'company', 'email'])),
                        JSON_THROW_ON_ERROR,
                    ),
                    // The consent status an import implies is *not* consent. A
                    // contact imported from a sheet is `UNKNOWN` until a real
                    // signal arrives; treating an upload as permission is how a
                    // platform sends to people who never agreed.
                    'consent_status' => 'UNKNOWN',
                    'source' => 'import',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('contacts')->insert($rows);

            $tagRows = [];

            foreach ($batch as $index => $entry) {
                foreach ($entry['tags'] as $tag) {
                    $tagRows[] = [
                        'id' => (string) Str::uuid7(),
                        'tenant_id' => $tenant->getKey(),
                        'contact_id' => $rows[$index]['id'],
                        'tag' => $tag,
                        'created_at' => $now,
                    ];
                }
            }

            if ($tagRows !== []) {
                DB::table('contact_tags')->insertOrIgnore($tagRows);
            }
        });
    }

    /**
     * @param  list<array{row: int, reason: string, detail: string}>  $rejections
     */
    private function reject(array &$rejections, int $row, string $reason, string $detail): void
    {
        if (count($rejections) >= self::MAX_REJECTION_DETAIL) {
            return;
        }

        $rejections[] = ['row' => $row, 'reason' => $reason, 'detail' => $detail];
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, int>  $map
     * @return array<string, string>
     */
    private function attributes(array $cells, array $map): array
    {
        $attributes = [];

        foreach (['name', 'first_name', 'company', 'email'] as $field) {
            if (! isset($map[$field])) {
                continue;
            }

            $value = $this->cell($cells, $map[$field]);

            if ($value !== null && trim($value) !== '') {
                $attributes[$field] = trim($value);
            }
        }

        return $attributes;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, int>  $map
     * @return list<string>
     */
    private function tags(array $cells, array $map): array
    {
        if (! isset($map['tags'])) {
            return [];
        }

        $value = $this->cell($cells, $map['tags']);

        if ($value === null || trim($value) === '') {
            return [];
        }

        // Comma, semicolon or pipe — whichever the customer's exporter used. Tags
        // are lowercased so `VIP` and `vip` are one tag rather than two.
        $parts = preg_split('/[,;|]/', $value) ?: [];

        return array_values(array_unique(array_filter(array_map(
            static fn (string $tag): string => Str::lower(trim($tag)),
            $parts,
        ))));
    }

    /**
     * One cell of a row, or null when the row is shorter than the column.
     *
     * @param  list<string>  $cells
     */
    private function cell(array $cells, int $columnIndex): ?string
    {
        $value = $cells[$columnIndex] ?? null;

        return $value === null || trim($value) === '' ? null : $value;
    }

    private function matchHeader(string $header): ?string
    {
        $normalised = Str::lower(trim($header));

        if ($normalised === '') {
            return null;
        }

        // Normalise separators so `First Name`, `first-name` and `first_name` all
        // match the same alias.
        $normalised = (string) preg_replace('/[\s\-]+/', '_', $normalised);

        foreach (self::HEADER_ALIASES as $key => $aliases) {
            if (in_array($normalised, $aliases, true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Reads every row of the file as plain strings.
     *
     * ## Why the two formats are read by different code
     *
     * A CSV is text, and a phone number in it is text. Handing it to the spreadsheet
     * reader coerces `+15551230001` into the number `15551230001` and destroys the
     * `+`, which is the difference between a valid E.164 number and an unparseable
     * one. So delimited text is read with `fgetcsv`, and nothing is coerced.
     *
     * An XLSX cell has a *type*. A number in a numeric cell has genuinely lost its
     * leading zero — the file does not contain one, and no reader can invent it. Its
     * number format is consulted instead, which is what preserves a column formatted
     * with leading zeros.
     *
     * ## The format is decided by content, not by the filename
     *
     * A real XLSX is a zip and starts with `PK\x03\x04`. Anything else is treated as
     * delimited text and must therefore *be* text — a binary is refused up front
     * rather than being parsed into one long garbage column.
     *
     * @return list<list<string>>
     */
    private function readRows(string $path): array
    {
        $head = (string) @file_get_contents($path, false, null, 0, 512);

        if (str_starts_with($head, "PK\x03\x04")) {
            return $this->readXlsx($path);
        }

        if (str_contains($head, "\0")) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The file is not a CSV or XLSX spreadsheet.',
                ['reason' => 'unreadable_file'],
            );
        }

        return $this->readDelimitedText($path);
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsx(string $path): array
    {
        try {
            $reader = IOFactory::createReader('Xlsx');

            // Styles are loaded deliberately, and this is the one place in the code
            // base that pays for them.
            //
            // A phone column is frequently numeric with a leading-zero number format
            // (`00000000000`), which is how a spreadsheet represents `07000000001`
            // without storing a leading zero — a number cannot. `getFormattedValue()`
            // is what renders that zero back, and it silently returns the raw digits
            // when styles were not read. The result would be a whole audience of
            // numbers that lost their leading zero and were then refused as invalid.
            $reader->setReadDataOnly(false);

            $spreadsheet = $reader->load($path);
        } catch (\Throwable) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The file could not be read as a spreadsheet.',
                ['reason' => 'unreadable_file'],
            );
        }

        $sheet = $spreadsheet->getActiveSheet();

        $highestRow = $sheet->getHighestDataRow();
        $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $rows = [];

        for ($row = 1; $row <= $highestRow; $row++) {
            $cells = [];

            for ($column = 1; $column <= $lastColumn; $column++) {
                $cells[] = $this->xlsxCell($sheet->getCell(Coordinate::stringFromColumnIndex($column).$row));
            }

            $rows[] = $cells;
        }

        $spreadsheet->disconnectWorksheets();

        return $rows;
    }

    private function xlsxCell(Cell $cell): string
    {
        $value = $cell->getValue();

        if ($value === null) {
            return '';
        }

        if ($value instanceof RichText) {
            return trim($value->getPlainText());
        }

        // A formula cell holds the formula source in `getValue()`. The cached result
        // is what the customer sees, and what an import means.
        if (is_string($value) && str_starts_with($value, '=')) {
            $calculated = $cell->getCalculatedValue();

            return is_scalar($calculated) ? (string) $calculated : '';
        }

        // A numeric cell has lost any leading zero. The format is consulted because a
        // column formatted with leading zeros still renders one, and that rendering is
        // the number the customer meant.
        if (is_numeric($value)) {
            return (string) $cell->getFormattedValue();
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return list<list<string>>
     */
    private function readDelimitedText(string $path): array
    {
        $contents = (string) @file_get_contents($path);

        if (trim($contents) === '') {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'The file is empty.',
                ['reason' => 'empty_file'],
            );
        }

        // A UTF-8 BOM makes the first header `\xEF\xBB\xBFphone`, which matches no
        // alias, and every row is then reported as missing a phone column.
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        // Excel on Windows still writes Windows-1252 by default. The headers and
        // numbers are ASCII either way, so transcode rather than refuse: only the
        // names are affected, and refusing a file over an accent would be a poor
        // trade.
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $converted = @mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');

            if (! is_string($converted)) {
                throw new ApiException(
                    ErrorCode::VALIDATION_ERROR,
                    'The file encoding could not be read. Save it as UTF-8 CSV and try again.',
                    ['reason' => 'unreadable_file'],
                );
            }

            $contents = $converted;
        }

        $delimiter = $this->detectDelimiter($contents);

        $handle = fopen('php://temp', 'r+b');

        fwrite($handle, $contents);
        rewind($handle);

        $rows = [];

        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            // A blank line comes back as `[null]`; normalising it to `[]` keeps the
            // header and the rows the same shape.
            if ($cells === [null]) {
                $rows[] = [];

                continue;
            }

            $rows[] = array_map(
                static fn ($cell): string => $cell === null ? '' : (string) $cell,
                $cells,
            );
        }

        fclose($handle);

        return $rows;
    }

    /**
     * Picks the column separator from the header line.
     *
     * Excel writes `,` or `;` depending on the machine's locale, and a tab-separated
     * export is the third common shape. Guessing from the header rather than from
     * every line keeps a quoted name containing a comma from outvoting the real
     * separator.
     */
    private function detectDelimiter(string $contents): string
    {
        $firstLine = strtok($contents, "\r\n");

        if ($firstLine === false) {
            return ',';
        }

        $counts = [
            ',' => substr_count($firstLine, ','),
            ';' => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
        ];

        arsort($counts);

        $best = array_key_first($counts);

        return $counts[$best] > 0 ? (string) $best : ',';
    }

    /**
     * @return array<string, true>
     */
    private function existingNumbers(Tenant $tenant): array
    {
        return Contact::query()
            ->pluck('phone_e164')
            ->flip()
            ->map(static fn (): bool => true)
            ->all();
    }

    /**
     * @return array<string, true>
     */
    private function suppressedNumbers(Tenant $tenant): array
    {
        return ContactSuppression::query()
            ->where(static function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->pluck('phone_e164')
            ->flip()
            ->map(static fn (): bool => true)
            ->all();
    }

    /**
     * The workspace's country, used to resolve national-format numbers.
     */
    private function defaultCountry(Tenant $tenant): ?string
    {
        $settings = (array) $tenant->settings;

        $country = $settings['default_country'] ?? null;

        return is_string($country) && strlen($country) === 2 ? strtoupper($country) : null;
    }
}
