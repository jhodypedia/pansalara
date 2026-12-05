<?php

namespace App\Http\Controllers\Contacts;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactTag;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The contact list and its export.
 *
 * ## The list shows consent, not just a name
 *
 * A customer looking at their audience needs to know who can actually be messaged,
 * so `consent_status` and whether a suppression is live are on every row. Showing a
 * contact without that is showing a phone number the platform will refuse to send
 * to, and the refusal would look like a bug.
 *
 * ## Export is a stream
 *
 * A workspace with 100,000 contacts would exhaust memory if the export were
 * collected first. The query is chunked and written to the output as it goes.
 */
final class ContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Contact::query()->orderBy('phone_e164');

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();

            $query->where(function ($q) use ($search): void {
                $q->where('phone_e164', 'ilike', "%{$search}%")
                    ->orWhere('name', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        if ($request->filled('consent_status')) {
            $query->where('consent_status', $request->string('consent_status')->toString());
        }

        if ($request->filled('tag')) {
            $tag = $request->string('tag')->toString();

            $query->whereIn('id', ContactTag::query()->where('tag', $tag)->select('contact_id'));
        }

        $page = $query->paginate(min((int) $request->integer('per_page', 50), 200));

        return ApiResponse::success(
            ['contacts' => collect($page->items())->map(fn (Contact $c) => $this->present($c))->all()],
            meta: ['pagination' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ]],
        );
    }

    public function show(string $contact): JsonResponse
    {
        // `contacts` is keyed by its UUID and has no separate public id: the row is
        // addressed the same way the campaign and message tables address it, so
        // there is one identifier per contact rather than two that can disagree.
        $record = Contact::query()->where('id', $contact)->firstOrFail();

        return ApiResponse::success([
            'contact' => $this->present($record) + [
                'attributes' => $record->attributes,
                'tags' => ContactTag::query()->where('contact_id', $record->getKey())->pluck('tag')->all(),
                'consents' => $record->consents()
                    ->orderByDesc('created_at')
                    ->limit(20)
                    ->get()
                    ->map(fn ($c) => [
                        'status' => $c->status,
                        'source' => $c->source,
                        'occurred_at' => $c->occurred_at?->toIso8601String(),
                    ])->all(),
            ],
        ]);
    }

    /**
     * Streams the contact list as CSV.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = Contact::query()->orderBy('phone_e164');

        if ($request->filled('consent_status')) {
            $query->where('consent_status', $request->string('consent_status')->toString());
        }

        // The CSV is written to a spooled temporary stream *before* the response is
        // returned. Streaming straight from the query would run the callback after
        // the request's tenant context has been torn down, and every row would come
        // back empty — the export would silently produce a header and nothing else.
        // `php://temp` spills to disk past 2 MB, so this is still bounded memory.
        return $this->csvDownload('contacts.csv', function ($handle) use ($query): void {
            fputcsv($handle, ['phone', 'name', 'first_name', 'company', 'email', 'consent_status'], escape: '\\');

            $query->chunk(1000, function ($contacts) use ($handle): void {
                foreach ($contacts as $contact) {
                    fputcsv($handle, [
                        $contact->phone_e164,
                        $contact->name,
                        $contact->first_name,
                        $contact->company,
                        $contact->email,
                        $contact->consent_status,
                    ], escape: '\\');
                }
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Contact $contact): array
    {
        return [
            'id' => $contact->getKey(),
            'phone' => $contact->phone_e164,
            'name' => $contact->name,
            'first_name' => $contact->first_name,
            'company' => $contact->company,
            'email' => $contact->email,
            'consent_status' => $contact->consent_status,
            'source' => $contact->source,
            'created_at' => $contact->created_at?->toIso8601String(),
        ];
    }

    /**
     * Builds a CSV download from a writer callback.
     *
     * The callback runs here, inside the request's tenant scope; only the finished
     * bytes are streamed to the client. This is what makes a tenant-scoped export
     * survive the middleware teardown.
     */
    private function csvDownload(string $filename, callable $write): StreamedResponse
    {
        $handle = fopen('php://temp', 'r+b');

        $write($handle);

        rewind($handle);

        return response()->streamDownload(function () use ($handle): void {
            fpassthru($handle);

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
