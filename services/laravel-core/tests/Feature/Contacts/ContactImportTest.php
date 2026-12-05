<?php

namespace Tests\Feature\Contacts;

use App\Models\Contact;
use App\Models\ContactImport;
use App\Models\ContactSuppression;
use App\Models\ContactTag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Audience import, end to end over HTTP with real files.
 *
 * ## Real files, not fixtures in strings
 *
 * The tests generate an actual CSV and an actual XLSX and upload them, because the
 * failure modes that matter are the parsing ones: a phone stored as a number losing
 * its leading zero, a `.xlsx` that is really a zip, a header nobody expected. A test
 * that feeds the parser a PHP array proves none of those.
 *
 * ## The refusals are the subject
 *
 * Importing good rows is the easy case. These tests spend most of their assertions on
 * what the importer refuses and *why* — a duplicate in the file, an opt-out, an
 * unparseable number — because the report is the only thing the customer can act on.
 */
final class ContactImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        ['user' => $this->user, 'tenant' => $this->tenant] = $this->createUserWithTenant(
            'owner',
            ['email' => 'imports-'.Str::uuid().'@example.test'],
        );

        Storage::fake('local');
    }

    /**
     * Builds a CSV upload from rows, with a header line.
     *
     * @param  list<string>  $headers
     * @param  list<list<string|int|null>>  $rows
     */
    private function csv(array $headers, array $rows): UploadedFile
    {
        $handle = fopen('php://temp', 'r+b');

        fputcsv($handle, $headers, escape: '\\');

        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '\\');
        }

        rewind($handle);

        $contents = (string) stream_get_contents($handle);

        fclose($handle);

        return UploadedFile::fake()->createWithContent('contacts.csv', $contents);
    }

    /**
     * Builds a real XLSX upload.
     *
     * The cell type matters and is set the way a real spreadsheet sets it: a value
     * starting with `+` is written as *text*, which is how a phone column has to be
     * formatted to keep its plus sign. An integer is written as a number, which is
     * what Excel does when someone pastes digits into an unformatted column — and
     * which is why the importer has to cope with a column that lost its `+`.
     *
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<string, string>  $numberFormats  Cell reference => format code.
     */
    private function xlsx(array $rows, array $numberFormats = []): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                if ($value === null) {
                    continue;
                }

                $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1).($rowIndex + 1);

                if (is_int($value) || is_float($value)) {
                    $sheet->setCellValue($coordinate, $value);

                    continue;
                }

                $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
            }
        }

        foreach ($numberFormats as $coordinate => $format) {
            $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
        }

        $path = tempnam(sys_get_temp_dir(), 'elena-xlsx-').'.xlsx';

        (new Xlsx($spreadsheet))->save($path);

        $contents = (string) file_get_contents($path);

        unlink($path);

        return UploadedFile::fake()->createWithContent('contacts.xlsx', $contents);
    }

    private function upload(UploadedFile $file): TestResponse
    {
        return $this->actingAsToken($this->user, $this->tenant->public_id)
            ->post('/api/v1/contacts/imports', ['file' => $file]);
    }

    private function runImport(string $publicId): TestResponse
    {
        return $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/contacts/imports/{$publicId}/run");
    }

    public function test_a_csv_imports_its_contacts(): void
    {
        $file = $this->csv(
            ['phone', 'name', 'first_name', 'company'],
            [
                ['+15551230001', 'Ada Lovelace', 'Ada', 'Analytical Engines'],
                ['+15551230002', 'Grace Hopper', 'Grace', 'Navy'],
            ],
        );

        $upload = $this->upload($file);

        $upload->assertStatus(201);
        $upload->assertJsonPath('data.detected_map.phone', 0);
        $upload->assertJsonPath('data.detected_map.name', 1);

        $importId = $upload->json('data.import.id');

        $this->runImport($importId)
            ->assertStatus(200)
            ->assertJsonPath('data.import.total_rows', 2)
            ->assertJsonPath('data.import.imported_rows', 2)
            ->assertJsonPath('data.import.status', 'completed');

        $this->inTenant($this->tenant, function (): void {
            $contacts = Contact::query()->orderBy('phone_e164')->get();

            $this->assertCount(2, $contacts);
            $this->assertSame('+15551230001', $contacts[0]->phone_e164);
            $this->assertSame('Ada Lovelace', $contacts[0]->name);
            $this->assertSame('Ada', $contacts[0]->first_name);
            $this->assertSame('Analytical Engines', $contacts[0]->company);

            // An import is not consent. The contact exists, and the platform still
            // does not know whether they agreed to be messaged.
            $this->assertSame('UNKNOWN', $contacts[0]->consent_status);
            $this->assertSame('import', $contacts[0]->source);
        });
    }

    public function test_an_xlsx_imports_its_contacts(): void
    {
        $file = $this->xlsx([
            ['phone', 'name'],
            ['+15551230001', 'Ada Lovelace'],
            ['+15551230002', 'Grace Hopper'],
        ]);

        $importId = $this->upload($file)->assertStatus(201)->json('data.import.id');

        $this->runImport($importId)
            ->assertStatus(200)
            ->assertJsonPath('data.import.imported_rows', 2);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(2, Contact::query()->count());
        });
    }

    public function test_a_number_stored_as_a_spreadsheet_number_keeps_its_leading_zero(): void
    {
        // A spreadsheet cannot store a leading zero in a *number*. It represents
        // `07000000001` as the number 7000000001 with a leading-zero format, and the
        // format is the only place the zero exists. Reading cells as data only would
        // return `7000000001` and refuse the whole column as invalid.
        $file = $this->xlsx(
            [['phone', 'name'], [7000000001, 'Ada']],
            ['A2' => '00000000000'],
        );

        $this->inTenant($this->tenant, function (): void {
            $this->tenant->forceFill(['settings' => ['default_country' => 'GB']])->save();
        });

        $importId = $this->upload($file)->assertStatus(201)->json('data.import.id');

        $this->runImport($importId)->assertStatus(200)->assertJsonPath('data.import.imported_rows', 1);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame('+447000000001', Contact::query()->firstOrFail()->phone_e164);
        });
    }

    public function test_a_plus_number_written_as_text_keeps_its_plus(): void
    {
        // The cell is text (`TYPE_STRING`), which is how a phone column must be
        // formatted for the plus sign to survive a spreadsheet round trip.
        $file = $this->xlsx([['phone'], ['+15551230001'], ['+15551230002']]);

        $importId = $this->upload($file)->assertStatus(201)->json('data.import.id');

        $this->runImport($importId)->assertJsonPath('data.import.imported_rows', 2);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(
                ['+15551230001', '+15551230002'],
                Contact::query()->orderBy('phone_e164')->pluck('phone_e164')->all(),
            );
        });
    }

    public function test_duplicate_numbers_in_one_file_import_one_contact(): void
    {
        $file = $this->csv(
            ['phone'],
            [
                ['+15551230001'],
                ['+15551230001'],
                ['+15551230002'],
            ],
        );

        $importId = $this->upload($file)->json('data.import.id');

        $response = $this->runImport($importId);

        $response->assertStatus(200);
        $response->assertJsonPath('data.import.imported_rows', 2);
        $response->assertJsonPath('data.import.duplicate_rows', 1);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(2, Contact::query()->count());
        });

        // The report names the row and where the duplicate came from, because
        // "1 duplicate" is not something a customer can act on.
        $rejections = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson("/api/v1/contacts/imports/{$importId}")
            ->json('data.import.rejections');

        $this->assertSame(3, $rejections[0]['row']);
        $this->assertSame('duplicate_in_file', $rejections[0]['reason']);
        $this->assertStringContainsString('row 2', $rejections[0]['detail']);
    }

    public function test_a_number_already_in_the_workspace_is_a_duplicate(): void
    {
        $this->inTenant($this->tenant, fn () => Contact::factory()->create(['phone_e164' => '+15551230001']));

        $importId = $this->upload($this->csv(['phone'], [['+15551230001'], ['+15551230002']]))
            ->json('data.import.id');

        $this->runImport($importId)
            ->assertJsonPath('data.import.imported_rows', 1)
            ->assertJsonPath('data.import.duplicate_rows', 1);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(2, Contact::query()->count());
        });
    }

    public function test_an_opted_out_number_is_never_imported(): void
    {
        $this->inTenant($this->tenant, function (): void {
            ContactSuppression::create([
                'phone_e164' => '+15551239999',
                'reason' => 'opted_out',
                'source' => 'inbound',
            ]);
        });

        $importId = $this->upload($this->csv(['phone'], [['+15551239999'], ['+15551230001']]))
            ->json('data.import.id');

        $response = $this->runImport($importId);

        $response->assertJsonPath('data.import.imported_rows', 1);
        $response->assertJsonPath('data.import.suppressed_rows', 1);

        $this->inTenant($this->tenant, function (): void {
            // Not imported and filtered later — not imported at all. A contact list
            // that contains someone who asked not to be contacted is a list that
            // will eventually be sent to.
            $this->assertNull(Contact::query()->where('phone_e164', '+15551239999')->first());
        });

        $rejections = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson("/api/v1/contacts/imports/{$importId}")
            ->json('data.import.rejections');

        $this->assertSame('suppressed', $rejections[0]['reason']);
    }

    public function test_an_invalid_number_is_rejected_with_its_row(): void
    {
        $importId = $this->upload($this->csv(
            ['phone'],
            [['+15551230001'], ['not-a-number'], ['+15551230003']],
        ))->json('data.import.id');

        $response = $this->runImport($importId);

        $response->assertJsonPath('data.import.imported_rows', 2);
        $response->assertJsonPath('data.import.rejected_rows', 1);

        $rejections = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson("/api/v1/contacts/imports/{$importId}")
            ->json('data.import.rejections');

        $this->assertSame(3, $rejections[0]['row']);
        $this->assertSame('invalid_phone', $rejections[0]['reason']);
    }

    public function test_a_national_number_without_a_default_country_is_rejected(): void
    {
        // No `default_country` on the workspace: refusing is the correct answer.
        // Guessing is how 07700900123 becomes a message to the wrong country.
        $importId = $this->upload($this->csv(['phone'], [['07700900123']]))
            ->json('data.import.id');

        $this->runImport($importId)
            ->assertJsonPath('data.import.imported_rows', 0)
            ->assertJsonPath('data.import.rejected_rows', 1);
    }

    public function test_a_national_number_resolves_against_the_workspace_country(): void
    {
        $this->inTenant($this->tenant, function (): void {
            $this->tenant->forceFill(['settings' => ['default_country' => 'GB']])->save();
        });

        $importId = $this->upload($this->csv(['phone'], [['07700 900123']]))
            ->json('data.import.id');

        $this->runImport($importId)->assertJsonPath('data.import.imported_rows', 1);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame('+447700900123', Contact::query()->firstOrFail()->phone_e164);
        });
    }

    public function test_blank_rows_are_skipped_without_being_reported(): void
    {
        // Trailing blank rows are extremely common in exported spreadsheets.
        // Reporting them as failures would show the customer errors for rows they
        // cannot see.
        $importId = $this->upload($this->csv(
            ['phone'],
            [['+15551230001'], [''], [null], ['+15551230002']],
        ))->json('data.import.id');

        $response = $this->runImport($importId);

        $response->assertJsonPath('data.import.total_rows', 2);
        $response->assertJsonPath('data.import.imported_rows', 2);
        $response->assertJsonPath('data.import.rejected_rows', 0);
    }

    public function test_tags_are_imported_and_lowercased(): void
    {
        $importId = $this->upload($this->csv(
            ['phone', 'tags'],
            [['+15551230001', 'VIP;newsletter'], ['+15551230002', 'VIP']],
        ))->json('data.import.id');

        $this->runImport($importId)->assertJsonPath('data.import.imported_rows', 2);

        $this->inTenant($this->tenant, function (): void {
            // `VIP` and `vip` are one segment. A case difference producing two
            // segments is discovered only after a campaign went to half the
            // audience.
            $this->assertSame(2, ContactTag::query()->where('tag', 'vip')->count());
            $this->assertSame(1, ContactTag::query()->where('tag', 'newsletter')->count());
        });
    }

    public function test_a_file_without_a_phone_column_is_refused_at_upload(): void
    {
        $this->upload($this->csv(['name', 'email'], [['Ada', 'ada@example.test']]))
            ->assertStatus(422)
            ->assertJsonPath('error.reason', 'missing_phone_column');
    }

    public function test_an_arbitrary_column_mapping_is_refused(): void
    {
        $importId = $this->upload($this->csv(['phone'], [['+15551230001']]))->json('data.import.id');

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->postJson("/api/v1/contacts/imports/{$importId}/run", [
                'column_map' => ['phone' => 0, 'arbitrary_key' => 3],
            ])
            ->assertStatus(200);

        // The unknown key is dropped rather than written into `attributes`, where it
        // would become a placeholder nobody can resolve.
        $this->inTenant($this->tenant, function (): void {
            $contact = Contact::query()->firstOrFail();
            $this->assertArrayNotHasKey('arbitrary_key', (array) $contact->attributes);
        });
    }

    public function test_a_binary_file_renamed_to_csv_is_refused(): void
    {
        // A PNG renamed to `.csv`. The extension lies, and the bytes contain NULs,
        // which no delimited text file does — so it is refused rather than parsed
        // into one long garbage row.
        $file = UploadedFile::fake()->createWithContent(
            'contacts.csv',
            "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01",
        );

        $this->upload($file)
            ->assertStatus(422)
            ->assertJsonPath('error.reason', 'unreadable_file');
    }

    public function test_a_text_file_without_a_phone_column_is_refused(): void
    {
        // Text that is not a contact sheet is indistinguishable from a CSV with
        // unexpected headers — there is no content check that separates them. The
        // refusal that actually protects the customer is the missing phone column,
        // which is reported at upload with the headers that were found.
        $file = UploadedFile::fake()->createWithContent('contacts.csv', "%PDF-1.4\nnot a spreadsheet\n");

        $this->upload($file)
            ->assertStatus(422)
            ->assertJsonPath('error.reason', 'missing_phone_column');
    }

    public function test_an_oversized_file_is_refused(): void
    {
        $file = UploadedFile::fake()->create('huge.csv', 20_000);

        $this->upload($file)
            ->assertStatus(422)
            ->assertJsonPath('error.reason', 'file_too_large');
    }

    public function test_an_upload_into_another_tenants_import_is_a_404(): void
    {
        $importId = $this->upload($this->csv(['phone'], [['+15551230001']]))->json('data.import.id');

        ['user' => $other, 'tenant' => $otherTenant] = $this->createUserWithTenant(
            'owner',
            ['email' => 'other-import-'.Str::uuid().'@example.test'],
        );

        $this->actingAsToken($other, $otherTenant->public_id)
            ->getJson("/api/v1/contacts/imports/{$importId}")
            ->assertStatus(404);
    }

    public function test_an_import_cannot_be_run_twice(): void
    {
        $importId = $this->upload($this->csv(['phone'], [['+15551230001']]))->json('data.import.id');

        $this->runImport($importId)->assertStatus(200);

        $this->runImport($importId)
            ->assertStatus(409)
            ->assertJsonPath('error.reason', 'already_completed');
    }

    public function test_rejections_download_as_csv(): void
    {
        $importId = $this->upload($this->csv(
            ['phone'],
            [['+15551230001'], ['bad']],
        ))->json('data.import.id');

        $this->runImport($importId);

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->get("/api/v1/contacts/imports/{$importId}/rejections");

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $csv = $response->streamedContent();

        $this->assertStringContainsString('row,reason,detail', $csv);
        $this->assertStringContainsString('invalid_phone', $csv);
    }

    public function test_deleting_an_import_keeps_the_contacts(): void
    {
        $importId = $this->upload($this->csv(['phone'], [['+15551230001']]))->json('data.import.id');

        $this->runImport($importId);

        $this->actingAsToken($this->user, $this->tenant->public_id)
            ->deleteJson("/api/v1/contacts/imports/{$importId}")
            ->assertStatus(200);

        $this->inTenant($this->tenant, function (): void {
            // Deleting the report must not delete the people.
            $this->assertSame(1, Contact::query()->count());
            $this->assertSame(0, ContactImport::query()->count());
        });
    }

    public function test_a_viewer_cannot_import(): void
    {
        ['user' => $viewer, 'tenant' => $viewerTenant] = $this->createUserWithTenant(
            'viewer',
            ['email' => 'viewer-import-'.Str::uuid().'@example.test'],
        );

        $this->actingAsToken($viewer, $viewerTenant->public_id)
            ->post('/api/v1/contacts/imports', ['file' => $this->csv(['phone'], [['+15551230001']])])
            ->assertStatus(403);
    }

    public function test_the_template_downloads(): void
    {
        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->get('/api/v1/contacts/imports/template');

        $response->assertStatus(200);

        $csv = $response->streamedContent();

        $this->assertStringContainsString('phone,name,first_name,company,email,tags', $csv);
    }

    public function test_the_contact_list_shows_consent_state(): void
    {
        $this->inTenant($this->tenant, function (): void {
            Contact::factory()->create(['phone_e164' => '+15551230001', 'consent_status' => 'OPTED_IN']);
            Contact::factory()->create(['phone_e164' => '+15551230002', 'consent_status' => 'UNKNOWN']);
        });

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->getJson('/api/v1/contacts');

        $response->assertStatus(200);
        $response->assertJsonCount(2, 'data.contacts');
        // A contact shown without its consent state is a phone number the platform
        // will refuse to send to, and the refusal would look like a bug.
        $response->assertJsonPath('data.contacts.0.consent_status', 'OPTED_IN');
    }

    public function test_the_contact_export_streams_csv(): void
    {
        $this->inTenant($this->tenant, function (): void {
            Contact::factory()->create(['phone_e164' => '+15551230001', 'name' => 'Ada']);
        });

        $response = $this->actingAsToken($this->user, $this->tenant->public_id)
            ->get('/api/v1/contacts/export');

        $response->assertStatus(200);

        $csv = $response->streamedContent();

        $this->assertStringContainsString('+15551230001', $csv);
        $this->assertStringContainsString('Ada', $csv);
    }
}
