<?php

namespace Tests\Feature\Messaging;

use App\Models\DispatchAttempt;
use App\Models\Message;
use App\Models\ReconciliationTask;
use App\Models\Tenant;
use App\Models\WhatsAppDevice;
use App\Support\Messaging\DispatchReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The reconciler is the reason an ambiguous send is never silently retried.
 *
 * These tests deliberately construct the failure states by hand — an attempt
 * frozen in `DISPATCHING`, one frozen in `DISPATCHED` — because that is precisely
 * what a killed process leaves behind, and there is no honest way to produce it by
 * driving the happy path.
 */
final class DispatchReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private WhatsAppDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        ['tenant' => $this->tenant] = $this->createUserWithTenant();

        $this->inTenant($this->tenant, function (): void {
            $this->device = WhatsAppDevice::factory()->connected()->create();
        });
    }

    private function stuckAttempt(string $status, int $ageSeconds): DispatchAttempt
    {
        return $this->inTenant($this->tenant, function () use ($status, $ageSeconds): DispatchAttempt {
            $message = Message::factory()->create([
                'device_id' => $this->device->getKey(),
                // `PROCESSING` for both: the message's own status is irrelevant to
                // this class, and `SENT` would need a `sent_at` the schema enforces.
                'status' => 'PROCESSING',
                'engine_message_id' => 'wamid.STUCK'.bin2hex(random_bytes(4)),
            ]);

            $attempt = new DispatchAttempt;
            $attempt->forceFill([
                'message_id' => $message->getKey(),
                'device_id' => $this->device->getKey(),
                'command_id' => 'cmd-'.bin2hex(random_bytes(8)),
                'attempt_number' => 1,
                'status' => $status,
                'dispatch_at' => now()->subSeconds($ageSeconds),
                'correlation_id' => 'corr-'.bin2hex(random_bytes(4)),
            ]);
            $attempt->save();

            return $attempt;
        });
    }

    public function test_a_stale_dispatching_attempt_becomes_unknown_with_a_task(): void
    {
        $attempt = $this->stuckAttempt('DISPATCHING', 600);
        $message = $this->inTenant($this->tenant, fn () => Message::query()->findOrFail($attempt->message_id));

        $report = app(DispatchReconciler::class)->run();

        $this->assertSame(1, $report['dispatching']);
        $this->assertSame(1, $report['tasks_opened']);

        $this->inTenant($this->tenant, function () use ($attempt, $message): void {
            $attempt->refresh();
            $message->refresh();

            $this->assertSame('UNKNOWN', $attempt->status);
            $this->assertSame('AMBIGUOUS', $attempt->failure_class);
            $this->assertSame('DISPATCH_OUTCOME_UNKNOWN', $attempt->error_code);
            $this->assertNotNull($attempt->completed_at);

            // The message is ambiguous, not failed: `FAILED` would invite a retry
            // of something that may already have reached a person.
            $this->assertSame('UNKNOWN', $message->status);
            $this->assertSame('AMBIGUOUS', $message->failure_class);

            $task = ReconciliationTask::query()->where('message_id', $message->getKey())->firstOrFail();
            $this->assertSame('OPEN', $task->status);
            $this->assertSame('worker_died', $task->reason);

            // The history records who decided, so an operator can tell a machine's
            // guess from their own resolution.
            $this->assertSame(
                1,
                $message->statusHistory()->where('source', 'reconciler')->where('status', 'UNKNOWN')->count(),
            );
        });
    }

    public function test_a_stale_dispatched_attempt_becomes_unknown_for_a_different_reason(): void
    {
        $attempt = $this->stuckAttempt('DISPATCHED', 600);

        app(DispatchReconciler::class)->run();

        $this->inTenant($this->tenant, function () use ($attempt): void {
            $attempt->refresh();
            $this->assertSame('UNKNOWN', $attempt->status);

            // The engine took it and never reported. That is `no_outcome`, not
            // `worker_died` — the distinction tells an operator which side to
            // investigate.
            $task = ReconciliationTask::query()->firstOrFail();
            $this->assertSame('no_outcome', $task->reason);
        });
    }

    public function test_a_recent_attempt_is_left_alone(): void
    {
        $attempt = $this->stuckAttempt('DISPATCHING', 5);

        $report = app(DispatchReconciler::class)->run();

        $this->assertSame(0, $report['dispatching']);

        $this->inTenant($this->tenant, function () use ($attempt): void {
            $attempt->refresh();
            // A call that has been in flight for five seconds is a call that is
            // still in flight. Touching it would manufacture ambiguity.
            $this->assertSame('DISPATCHING', $attempt->status);
            $this->assertSame(0, ReconciliationTask::query()->count());
        });
    }

    public function test_a_completed_attempt_is_never_touched(): void
    {
        $attempt = $this->stuckAttempt('DISPATCHING', 600);

        // The dispatcher got there first, late but before the reconciler ran.
        $this->inTenant($this->tenant, function () use ($attempt): void {
            $attempt->forceFill(['status' => 'COMPLETED', 'completed_at' => now()])->save();
        });

        $report = app(DispatchReconciler::class)->run();

        $this->assertSame(0, $report['tasks_opened']);

        $this->inTenant($this->tenant, function () use ($attempt): void {
            $attempt->refresh();
            $this->assertSame('COMPLETED', $attempt->status);
            $this->assertSame(0, ReconciliationTask::query()->count());
        });
    }

    public function test_a_second_pass_does_not_open_a_second_task(): void
    {
        $this->stuckAttempt('DISPATCHING', 600);

        $first = app(DispatchReconciler::class)->run();
        $second = app(DispatchReconciler::class)->run();

        $this->assertSame(1, $first['tasks_opened']);

        // The attempt is no longer `DISPATCHING`, so the second scan does not even
        // find it. That is the concurrency guarantee, not a special case.
        $this->assertSame(0, $second['dispatching']);
        $this->assertSame(0, $second['tasks_opened']);

        $this->inTenant($this->tenant, function (): void {
            $this->assertSame(1, ReconciliationTask::query()->count());
        });
    }

    public function test_it_reconciles_attempts_from_more_than_one_workspace(): void
    {
        $this->stuckAttempt('DISPATCHING', 600);

        ['tenant' => $other] = $this->createUserWithTenant('owner', [
            'email' => 'other-'.bin2hex(random_bytes(4)).'@example.com',
        ]);

        $otherAttempt = $this->inTenant($other, function (): DispatchAttempt {
            $device = WhatsAppDevice::factory()->connected()->create();
            $message = Message::factory()->create([
                'device_id' => $device->getKey(),
                'status' => 'PROCESSING',
            ]);

            $attempt = new DispatchAttempt;
            $attempt->forceFill([
                'message_id' => $message->getKey(),
                'device_id' => $device->getKey(),
                'command_id' => 'cmd-'.bin2hex(random_bytes(8)),
                'attempt_number' => 1,
                'status' => 'DISPATCHING',
                'dispatch_at' => now()->subSeconds(600),
                'correlation_id' => 'corr-'.bin2hex(random_bytes(4)),
            ]);
            $attempt->save();

            return $attempt;
        });

        $report = app(DispatchReconciler::class)->run();

        $this->assertSame(2, $report['dispatching']);
        $this->assertSame(2, $report['tasks_opened']);

        // Each task landed in its own workspace. A platform-wide scan must not
        // file one tenant's ambiguity under another's.
        $this->inTenant($this->tenant, fn () => $this->assertSame(1, ReconciliationTask::query()->count()));
        $this->inTenant($other, fn () => $this->assertSame(1, ReconciliationTask::query()->count()));

        $this->inTenant($other, function () use ($otherAttempt): void {
            $otherAttempt->refresh();
            $this->assertSame('UNKNOWN', $otherAttempt->status);
        });
    }

    public function test_the_command_reports_what_it_did(): void
    {
        $this->stuckAttempt('DISPATCHING', 600);

        $this->artisan('elena:reconcile-dispatches')
            ->expectsOutputToContain('1 stale dispatching')
            ->assertSuccessful();
    }

    public function test_the_command_accepts_an_explicit_deadline(): void
    {
        // Ten seconds old: stale against a five-second deadline, fresh against the
        // default. The override is what an operator uses during an incident.
        $this->stuckAttempt('DISPATCHING', 10);

        $this->artisan('elena:reconcile-dispatches', ['--accept' => '5'])
            ->expectsOutputToContain('1 stale dispatching')
            ->assertSuccessful();
    }

    public function test_a_reason_outside_the_schema_vocabulary_is_impossible(): void
    {
        // Guards the mapping in this class against drifting from the CHECK
        // constraint: the column admits three values, and the reconciler only ever
        // writes two of them.
        $this->assertSame(['no_outcome', 'worker_died', 'ambiguous_error'], ReconciliationTask::REASONS);
    }
}
