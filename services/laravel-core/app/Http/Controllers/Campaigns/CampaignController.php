<?php

namespace App\Http\Controllers\Campaigns;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Campaigns\StoreCampaignRequest;
use App\Models\Campaign;
use App\Models\CampaignDevice;
use App\Models\CampaignEvent;
use App\Models\CampaignRecipient;
use App\Models\CampaignRun;
use App\Models\CampaignSchedule;
use App\Models\WhatsAppDevice;
use App\Support\ApiResponse;
use App\Support\Audit\AuditLogger;
use App\Support\Campaigns\AudienceResolver;
use App\Support\Campaigns\CampaignEstimator;
use App\Support\Campaigns\CampaignLifecycle;
use App\Support\Campaigns\CampaignMaterializer;
use App\Support\Campaigns\MessageComposer;
use App\Support\ErrorCode;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Campaign definition, lifecycle and preview.
 *
 * ## Every route resolves through the tenant scope
 *
 * A campaign id from another workspace is a 404, not someone else's campaign. That
 * is why `findOrFail` is used with no extra tenant argument — adding one would
 * suggest the scope might not apply.
 *
 * ## The preview and the materialisation share one query
 *
 * `AudienceResolver` is used by both, and it queries the eligibility view. A
 * preview that says 1,000 and a run that writes 987 is a bug nobody can explain;
 * here there is one number.
 */
final class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignLifecycle $lifecycle,
        private readonly CampaignMaterializer $materializer,
        private readonly AudienceResolver $audience,
        private readonly CampaignEstimator $estimator,
        private readonly MessageComposer $composer,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = Campaign::query()->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('category')) {
            $query->where('category', $request->string('category')->toString());
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $query->where('name', 'ilike', "%{$search}%");
        }

        // Archived campaigns are excluded unless asked for. They are readable, but
        // they should not clutter the default view.
        $query->when(
            ! $request->boolean('include_archived'),
            fn ($q) => $q->whereNull('archived_at'),
        );

        $page = $query->paginate(min((int) $request->integer('per_page', 25), 100));

        return ApiResponse::success(
            ['campaigns' => collect($page->items())->map(fn (Campaign $c) => $this->summarise($c))->all()],
            meta: ['pagination' => $this->pagination($page)],
        );
    }

    public function store(StoreCampaignRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $campaign = DB::transaction(function () use ($validated): Campaign {
            $campaign = new Campaign;
            $campaign->forceFill([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'tags' => $validated['tags'] ?? [],
                'category' => $validated['category'] ?? null,
                'status' => 'DRAFT',
                'message_type' => $validated['message_type'],
                'message_body' => $validated['message_body'],
                'audience_def' => $validated['audience'],
                'exclusion_def' => $validated['exclusions'] ?? [],
                'max_attempts' => $validated['max_attempts']
                    ?? (int) config('elena.scheduling.default_max_attempts', 3),
                'expires_at' => $validated['expires_at'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $campaign->save();

            $this->syncDevices($campaign, $validated['devices']);

            $this->lifecycle->recordEvent($campaign, 'created', 'user', auth()->id());

            return $campaign;
        });

        $this->audit->record(
            action: 'campaign.created',
            resourceType: Campaign::class,
            resourceId: (string) $campaign->getKey(),
            after: ['name' => $campaign->name, 'message_type' => $campaign->message_type],
            tenantId: $campaign->tenant_id,
        );

        return ApiResponse::success(
            ['campaign' => $this->detail($campaign)],
            'Campaign created.',
            status: 201,
        );
    }

    public function show(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        return ApiResponse::success(['campaign' => $this->detail($campaign)]);
    }

    public function update(StoreCampaignRequest $request, string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        // Editing a running campaign would change what an in-flight run is sending
        // halfway through. The template was snapshotted at materialisation, so the
        // edit would not take effect for the live run anyway — refusing is clearer
        // than silently applying it to the next one.
        if (! $campaign->isEditable()) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                "A campaign in state {$campaign->status} cannot be edited.",
                ['reason' => 'not_editable', 'status' => $campaign->status],
            );
        }

        $validated = $request->validated();

        DB::transaction(function () use ($campaign, $validated): void {
            $before = $campaign->only(['name', 'description', 'message_type', 'message_body']);

            $campaign->forceFill([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'tags' => $validated['tags'] ?? [],
                'category' => $validated['category'] ?? null,
                'message_type' => $validated['message_type'],
                'message_body' => $validated['message_body'],
                'audience_def' => $validated['audience'],
                'exclusion_def' => $validated['exclusions'] ?? [],
                'max_attempts' => $validated['max_attempts'] ?? $campaign->max_attempts,
                'expires_at' => $validated['expires_at'] ?? null,
            ])->save();

            $this->syncDevices($campaign, $validated['devices']);

            $this->lifecycle->recordEvent($campaign, 'updated', 'user', auth()->id(), [
                'before' => $before,
                'after' => $campaign->only(['name', 'description', 'message_type', 'message_body']),
            ]);
        });

        $this->audit->recordModelChange('campaign.updated', $campaign);

        return ApiResponse::success(['campaign' => $this->detail($campaign->refresh())], 'Campaign updated.');
    }

    /**
     * Deletes a campaign.
     *
     * Only a draft can be hard-deleted. Anything that has run keeps its history —
     * deleting it would delete the record of what was sent to real people, and the
     * recipient rows cascade. A campaign that has run is archived instead.
     */
    public function destroy(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        if ($campaign->status !== 'DRAFT') {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'Only a draft campaign can be deleted. Archive it instead.',
                ['reason' => 'not_a_draft', 'status' => $campaign->status],
            );
        }

        if ($campaign->runs()->exists()) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This campaign has runs and cannot be deleted. Archive it instead.',
                ['reason' => 'has_runs'],
            );
        }

        $this->audit->record(
            action: 'campaign.deleted',
            resourceType: Campaign::class,
            resourceId: (string) $campaign->getKey(),
            before: ['name' => $campaign->name, 'status' => $campaign->status],
            tenantId: $campaign->tenant_id,
        );

        $campaign->delete();

        return ApiResponse::success(null, 'Campaign deleted.');
    }

    public function archive(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        if ($campaign->isArchived()) {
            return ApiResponse::success(['campaign' => $this->detail($campaign)], 'Campaign already archived.');
        }

        $campaign->forceFill(['archived_at' => now()])->save();

        $this->lifecycle->recordEvent($campaign, 'archived', 'user', auth()->id());
        $this->audit->recordModelChange('campaign.archived', $campaign);

        return ApiResponse::success(['campaign' => $this->detail($campaign->refresh())], 'Campaign archived.');
    }

    /**
     * Duplicates a campaign as a fresh draft.
     *
     * The devices and their intervals are copied, because they are part of the
     * campaign's definition; the runs are not, because they are history.
     */
    public function duplicate(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        $copy = DB::transaction(function () use ($campaign): Campaign {
            $copy = new Campaign;
            $copy->forceFill([
                'name' => Str::limit($campaign->name.' (copy)', 250, ''),
                'description' => $campaign->description,
                'tags' => $campaign->tags,
                'category' => $campaign->category,
                'status' => 'DRAFT',
                'message_type' => $campaign->message_type,
                'message_body' => $campaign->message_body,
                'audience_def' => $campaign->audience_def,
                'exclusion_def' => $campaign->exclusion_def,
                'max_attempts' => $campaign->max_attempts,
                'expires_at' => null,
                'created_by' => auth()->id(),
            ]);
            $copy->save();

            foreach ($campaign->devices as $device) {
                CampaignDevice::create([
                    'campaign_id' => $copy->getKey(),
                    'device_id' => $device->device_id,
                    'delay_mode' => $device->delay_mode,
                    'delay_min_ms' => $device->delay_min_ms,
                    'delay_max_ms' => $device->delay_max_ms,
                    'delay_default_ms' => $device->delay_default_ms,
                    'concurrency' => $device->concurrency,
                    'daily_quota' => $device->daily_quota,
                    'quiet_hours' => $device->quiet_hours,
                ]);
            }

            $this->lifecycle->recordEvent($copy, 'created', 'user', auth()->id(), [
                'duplicated_from' => $campaign->public_id,
            ]);

            return $copy;
        });

        return ApiResponse::success(
            ['campaign' => $this->detail($copy)],
            'Campaign duplicated.',
            status: 201,
        );
    }

    /**
     * The audience preview: how many people, and how long it will take.
     *
     * Labelled approximate throughout, because it is: the estimate assumes a mean
     * transmission latency and a cadence, and neither is a promise.
     */
    public function preview(Request $request, string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        $definition = $request->filled('audience')
            ? (array) $request->input('audience')
            : (array) $campaign->audience_def;

        $exclusions = $request->filled('exclusions')
            ? (array) $request->input('exclusions')
            : (array) $campaign->exclusion_def;

        $eligible = $this->audience->count($definition);

        $devices = $campaign->devices()->get();

        $estimate = $this->estimator->estimate($eligible, $devices);

        // Placeholders the template uses, and which of them cannot be resolved for
        // the sample contact. Shown before scheduling so a broken template is found
        // here rather than recipient by recipient at send time.
        $placeholders = $this->composer->placeholders((array) $campaign->message_body);
        $unknown = $this->composer->unknownPlaceholders((array) $campaign->message_body);

        $sample = $this->audience->sampleContact($definition);

        $sampleRender = $sample === null
            ? null
            : $this->composer->render((array) $campaign->message_body, $sample);

        return ApiResponse::success([
            'eligible_count' => $eligible,
            'excluded_count' => $this->audience->countExcluded($definition, $exclusions),
            'devices' => $devices->map(fn (CampaignDevice $d) => [
                'device_id' => $d->device?->public_id,
                'delay_mode' => $d->delay_mode,
                'interval_ms' => $d->meanIntervalMs(),
                'daily_quota' => $d->daily_quota,
            ])->all(),
            'estimate' => $estimate,
            'approximate' => true,
            'personalization' => [
                'placeholders' => $placeholders,
                'unknown' => $unknown,
                'sample_rendered' => $sampleRender === null ? null : [
                    'body' => $sampleRender['body'],
                    'missing' => $sampleRender['missing'],
                ],
            ],
        ]);
    }

    /**
     * Starts a campaign: materialise, then hand it to the scheduler.
     */
    public function start(Request $request, string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        $scheduled = $request->input('mode', 'IMMEDIATE') === 'SCHEDULED';

        if ($scheduled && ! $request->filled('start_at')) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'A scheduled campaign needs a start time.',
                ['reason' => 'start_at_required'],
            );
        }

        if ($campaign->devices()->count() === 0) {
            throw new ApiException(
                ErrorCode::VALIDATION_ERROR,
                'A campaign needs at least one device before it can start.',
                ['reason' => 'no_devices'],
            );
        }

        $run = DB::transaction(function () use ($campaign, $request, $scheduled): CampaignRun {
            $this->lifecycle->transition($campaign, 'PREPARING', 'user', auth()->id());

            $runNumber = (int) $campaign->runs()->max('run_number') + 1;

            $run = CampaignRun::create([
                'campaign_id' => $campaign->getKey(),
                'run_number' => $runNumber,
                'status' => 'PREPARING',
                'scheduled_start_at' => $scheduled ? $request->date('start_at') : null,
                'correlation_id' => (string) Str::ulid(),
            ]);

            CampaignSchedule::create([
                'campaign_id' => $campaign->getKey(),
                'mode' => $scheduled ? 'SCHEDULED' : 'IMMEDIATE',
                'start_at' => $scheduled ? $request->date('start_at') : null,
                'timezone' => $request->string('timezone')->toString() ?: 'UTC',
            ]);

            $this->materializer->materialize($campaign, $run);

            // Only an immediate campaign becomes RUNNING now. A scheduled one stays
            // QUEUED until its time, and the scheduler promotes it.
            $this->lifecycle->transition(
                $campaign,
                $scheduled ? 'SCHEDULED' : 'QUEUED',
                'user',
                auth()->id(),
            );

            $run->forceFill([
                'status' => $scheduled ? 'QUEUED' : 'RUNNING',
                'started_at' => $scheduled ? null : now(),
            ])->save();

            if (! $scheduled) {
                $this->lifecycle->transition($campaign, 'RUNNING', 'system');
            }

            return $run;
        });

        $this->audit->record(
            action: 'campaign.started',
            resourceType: Campaign::class,
            resourceId: (string) $campaign->getKey(),
            after: [
                'run_id' => $run->getKey(),
                'total_recipients' => $run->total_recipients,
                'scheduled' => $scheduled,
            ],
            tenantId: $campaign->tenant_id,
        );

        return ApiResponse::success(
            [
                'campaign' => $this->summarise($campaign->refresh()),
                'run' => $this->summariseRun($run->refresh()),
            ],
            $scheduled ? 'Campaign scheduled.' : 'Campaign started.',
            status: 202,
        );
    }

    public function pause(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);
        $run = $this->liveRun($campaign);

        $this->lifecycle->pause($campaign, $run, 'user', auth()->id());

        return ApiResponse::success(
            ['campaign' => $this->summarise($campaign->refresh()), 'run' => $this->summariseRun($run->refresh())],
            'Campaign pausing. In-flight attempts will finish.',
        );
    }

    public function resume(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);
        $run = $this->liveRun($campaign);

        $this->lifecycle->resume($campaign, $run, 'user', auth()->id());

        return ApiResponse::success(
            ['campaign' => $this->summarise($campaign->refresh()), 'run' => $this->summariseRun($run->refresh())],
            'Campaign resumed.',
        );
    }

    public function cancel(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);
        $run = $this->liveRun($campaign);

        $this->lifecycle->cancel($campaign, $run, 'user', auth()->id());

        $this->audit->recordModelChange('campaign.cancelled', $campaign);

        return ApiResponse::success(
            ['campaign' => $this->summarise($campaign->refresh()), 'run' => $this->summariseRun($run->refresh())],
            'Campaign cancelled. In-flight attempts will finish and be recorded.',
        );
    }

    /**
     * The recipient log.
     *
     * Filterable by status, device and phone — the three things a support engineer
     * asks for when a customer says "did Jane get it".
     */
    public function recipients(Request $request, string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        $run = $campaign->latestRun;

        if ($run === null) {
            return ApiResponse::success(['recipients' => []], meta: ['pagination' => null]);
        }

        $query = $run->recipients()->orderBy('position');

        foreach (['status', 'failure_class'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->string($field)->toString());
            }
        }

        if ($request->filled('phone')) {
            $query->where('phone_e164', 'ilike', '%'.$request->string('phone')->toString().'%');
        }

        $page = $query->paginate(min((int) $request->integer('per_page', 50), 200));

        return ApiResponse::success(
            ['recipients' => collect($page->items())->map(fn ($r) => $this->summariseRecipient($r))->all()],
            meta: ['pagination' => $this->pagination($page)],
        );
    }

    /**
     * Statistics for the latest run.
     *
     * Read from `campaign_statistics`, which is a recomputed cache of a `GROUP BY`
     * over the recipients. If it ever disagrees with the base table, the base table
     * wins — which is what makes a progress bar trustworthy.
     */
    public function statistics(string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        $run = $campaign->latestRun;

        if ($run === null) {
            return ApiResponse::success(['statistics' => null, 'run' => null]);
        }

        $this->materializer->recomputeStatistics($run);

        return ApiResponse::success([
            'run' => $this->summariseRun($run->refresh()),
            'statistics' => $this->statisticsSnapshot($run),
            // Stated plainly on every statistics response: the ladder stops at SENT
            // until the ledger confirms the receipt event shape.
            'delivered_supported' => false,
        ]);
    }

    /**
     * Streams the recipient log as CSV.
     *
     * The log is what a customer exports to reconcile against their own records, so
     * it carries the outcome and the reason rather than only the phone number. It is
     * built inside the request's tenant scope and streamed afterwards — see
     * `csvDownload()` for why the two are separate.
     */
    public function exportRecipients(string $campaign): StreamedResponse
    {
        $campaign = $this->resolve($campaign);

        $run = $campaign->latestRun;

        return $this->csvDownload(
            'campaign-'.$campaign->public_id.'-recipients.csv',
            function ($handle) use ($run): void {
                fputcsv($handle, [
                    'position', 'phone', 'status', 'attempts', 'failure_class',
                    'failure_reason', 'dispatch_at', 'completed_at',
                ], escape: '\\');

                if ($run === null) {
                    return;
                }

                $run->recipients()
                    ->orderBy('position')
                    ->chunk(1000, function ($recipients) use ($handle): void {
                        foreach ($recipients as $recipient) {
                            fputcsv($handle, [
                                $recipient->position,
                                $recipient->phone_e164,
                                $recipient->status,
                                $recipient->attempt_count,
                                $recipient->failure_class,
                                $recipient->failure_reason,
                                $recipient->dispatch_at?->toIso8601String(),
                                $recipient->completed_at?->toIso8601String(),
                            ], escape: '\\');
                        }
                    });
            },
        );
    }

    /**
     * The campaign's event log.
     *
     * `?after=` returns only events with a higher `seq`, which is how a client that
     * reconnected catches up: it sends the last sequence it applied and applies the
     * rest in order. Without it the newest 200 are returned, newest first.
     */
    public function events(Request $request, string $campaign): JsonResponse
    {
        $campaign = $this->resolve($campaign);

        $query = $campaign->events();

        $after = $request->integer('after');

        if ($request->filled('after')) {
            $events = $query->where('seq', '>', $after)
                ->orderBy('seq')
                ->limit(500)
                ->get();
        } else {
            $events = $query->orderByDesc('seq')->limit(200)->get();
        }

        return ApiResponse::success([
            'events' => $events->map(fn (CampaignEvent $e) => [
                'seq' => (int) $e->seq,
                'event_type' => $e->event_type,
                'actor_type' => $e->actor_type,
                'payload' => $e->payload,
                'occurred_at' => $e->occurred_at?->toIso8601String(),
            ])->all(),
            // The client's resume point. `null` when the log is empty, so a caller
            // does not store 0 and then ask for everything again.
            'last_seq' => $events->isEmpty() ? null : (int) $events->max('seq'),
        ]);
    }

    /**
     * The statistics a progress event carries.
     *
     * @return array<string, mixed>|null
     */
    private function statisticsSnapshot(CampaignRun $run): ?array
    {
        $statistics = $run->statistics()->first();

        if ($statistics === null) {
            return null;
        }

        return [
            'total' => $statistics->total,
            'eligible' => $statistics->eligible,
            'queued' => $statistics->queued,
            'processing' => $statistics->processing,
            'attempted' => $statistics->attempted,
            'sent' => $statistics->sent,
            'delivered' => $statistics->delivered,
            'read' => $statistics->read,
            'failed' => $statistics->failed,
            'skipped' => $statistics->skipped,
            'cancelled' => $statistics->cancelled,
            'unknown' => $statistics->unknown,
            'remaining' => $statistics->remaining,
            'computed_at' => $statistics->computed_at?->toIso8601String(),
        ];
    }

    /**
     * Builds a CSV download from a writer callback.
     *
     * The callback runs here, while the request's tenant context is still active;
     * only the finished bytes are handed to `streamDownload`. A callback that ran
     * later would execute after `EstablishTenantContext` had cleared the context, and
     * every tenant-scoped query inside it would be refused — the export would come
     * back as a header with no rows.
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

    /**
     * @param  array<int, array<string, mixed>>  $devices
     */
    private function syncDevices(Campaign $campaign, array $devices): void
    {
        // Device public ids are resolved inside the tenant scope, so an id from
        // another workspace is a 404 rather than a campaign pointing at a phone the
        // tenant does not own.
        $resolved = [];

        foreach ($devices as $entry) {
            $device = WhatsAppDevice::query()
                ->where('public_id', $entry['device_id'])
                ->firstOrFail();

            $resolved[$device->getKey()] = $entry;
        }

        $campaign->devices()->whereNotIn('device_id', array_keys($resolved))->delete();

        foreach ($resolved as $deviceId => $entry) {
            CampaignDevice::updateOrCreate(
                ['campaign_id' => $campaign->getKey(), 'device_id' => $deviceId],
                [
                    'delay_mode' => $entry['delay_mode'],
                    'delay_min_ms' => (int) $entry['delay_min_ms'],
                    'delay_max_ms' => (int) $entry['delay_max_ms'],
                    'delay_default_ms' => (int) ($entry['delay_default_ms'] ?? $entry['delay_min_ms']),
                    'concurrency' => (int) ($entry['concurrency'] ?? 1),
                    'daily_quota' => (int) $entry['daily_quota'],
                    'quiet_hours' => $entry['quiet_hours'] ?? [],
                ],
            );
        }
    }

    private function liveRun(Campaign $campaign): CampaignRun
    {
        $run = $campaign->runs()
            ->whereIn('status', CampaignRun::LIVE_STATUSES)
            ->orderByDesc('run_number')
            ->first();

        if ($run === null) {
            throw new ApiException(
                ErrorCode::CONFLICT,
                'This campaign has no live run to act on.',
                ['reason' => 'no_live_run', 'status' => $campaign->status],
            );
        }

        return $run;
    }

    private function resolve(string $publicId): Campaign
    {
        return Campaign::query()->where('public_id', $publicId)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function summarise(Campaign $campaign): array
    {
        $run = $campaign->latestRun;

        return [
            'id' => $campaign->public_id,
            'name' => $campaign->name,
            'description' => $campaign->description,
            'status' => $campaign->status,
            'message_type' => $campaign->message_type,
            'tags' => $campaign->tags,
            'category' => $campaign->category,
            'device_count' => $campaign->devices()->count(),
            'total_recipients' => $run?->total_recipients ?? 0,
            'scheduled_start_at' => $run?->scheduled_start_at?->toIso8601String(),
            'started_at' => $run?->started_at?->toIso8601String(),
            'completed_at' => $run?->completed_at?->toIso8601String(),
            'archived_at' => $campaign->archived_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Campaign $campaign): array
    {
        return $this->summarise($campaign) + [
            'message_body' => $campaign->message_body,
            'audience' => $campaign->audience_def,
            'exclusions' => $campaign->exclusion_def,
            'max_attempts' => $campaign->max_attempts,
            'expires_at' => $campaign->expires_at?->toIso8601String(),
            'devices' => $campaign->devices()->get()->map(fn (CampaignDevice $d) => [
                'device_id' => $d->device?->public_id,
                'delay_mode' => $d->delay_mode,
                'delay_min_ms' => $d->delay_min_ms,
                'delay_max_ms' => $d->delay_max_ms,
                'delay_default_ms' => $d->delay_default_ms,
                'concurrency' => $d->concurrency,
                'daily_quota' => $d->daily_quota,
                'quiet_hours' => $d->quiet_hours,
                'recipient_count' => $d->recipient_count,
            ])->all(),
            'runs' => $campaign->runs()
                ->orderByDesc('run_number')
                ->limit(10)
                ->get()
                ->map(fn (CampaignRun $r) => $this->summariseRun($r))
                ->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summariseRun(CampaignRun $run): array
    {
        return [
            'id' => $run->getKey(),
            'run_number' => $run->run_number,
            'status' => $run->status,
            'total_recipients' => $run->total_recipients,
            'scheduled_start_at' => $run->scheduled_start_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'paused_at' => $run->paused_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'estimated_end_at' => $run->estimated_end_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summariseRecipient(CampaignRecipient $recipient): array
    {
        return [
            'phone' => $recipient->phone_e164,
            'position' => $recipient->position,
            'status' => $recipient->status,
            'attempt_count' => $recipient->attempt_count,
            'failure_class' => $recipient->failure_class,
            'failure_reason' => $recipient->failure_reason,
            'sent_at' => $recipient->sent_at?->toIso8601String(),
            'completed_at' => $recipient->completed_at?->toIso8601String(),
            'message_id' => $recipient->message?->public_id,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pagination(LengthAwarePaginator $page): array
    {
        return [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ];
    }
}
