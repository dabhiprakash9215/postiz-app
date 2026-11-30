<?php

namespace Tests\Feature;

use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use RuntimeException;

class EngineTest extends TestCase
{
    use DatabaseTransactions;

    public static array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$calls = [];
        $this->freezeSecond();
        config([
            'workflows.test' => ['test.steps' => StepsWorkflow::class, 'test.flaky' => FlakyWorkflow::class, 'test.sub' => SubscriberWorkflow::class],
            'events.test' => ['test.happened' => ['test.sub', 'test.sub']],
        ]);
    }

    public function test_durable_sleep_keeps_state_and_waits_for_the_due_time(): void
    {
        $job = Workflows::start('test.steps', ['n' => 3]);

        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $job->refresh();
        $this->assertSame(['done' => 1], $job->state);
        $this->assertSame(0, $job->attempts);
        $this->assertTrue($job->available_at->equalTo(now()->addMinutes(5)));
        $this->assertNull($this->runner()->runOne($job->id), 'A sleeping job cannot be claimed.');

        $this->travel(5)->minutes();
        $this->assertSame('next', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame(['done' => 2], $job->refresh()->state);
        $this->travel(5)->minutes();
        $this->assertSame('completed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame(OrchestratorJob::COMPLETED, $job->refresh()->status);
        $this->assertNotNull($job->finished_at);
    }

    public function test_retries_with_backoff_then_fails_once_and_calls_the_failure_handler(): void
    {
        $job = Workflows::start('test.flaky', ['id' => 'x']);

        $this->assertSame('retry', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame('boom 1', $job->refresh()->last_error);
        $this->assertTrue($job->available_at->equalTo(now()->addSeconds(10)));
        $this->travel(10)->seconds();
        $this->assertSame('retry', $this->runner()->runOne($job->id)['outcome']);
        $this->travel(20)->seconds();
        $this->assertSame('failed', $this->runner()->runOne($job->id)['outcome']);

        $job->refresh();
        $this->assertSame(OrchestratorJob::FAILED, $job->status);
        $this->assertSame('boom 3', $job->last_error);
        $this->assertSame(['failed:boom 3'], self::$calls);
    }

    public function test_an_expired_lease_is_reclaimed_and_counts_as_an_attempt(): void
    {
        $job = Workflows::start('test.flaky', ['id' => 'crash']);
        // A worker claimed the job and died before settling it.
        OrchestratorJob::query()->whereKey($job->id)->update([
            'status' => OrchestratorJob::RUNNING, 'attempts' => 3, 'lease_id' => (string) Str::uuid(),
            'leased_until' => now()->addMinute(), 'last_error' => null,
        ]);
        $this->assertNull($this->runner()->runOne($job->id), 'A live lease cannot be stolen.');

        $this->travel(2)->minutes();
        $this->assertSame('failed', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame('A worker stopped during the last attempt.', $job->refresh()->last_error);
        $this->assertSame([], array_filter(self::$calls, fn ($call) => str_starts_with($call, 'handle')), 'The handler does not run past its attempts.');
    }

    public function test_a_step_settled_after_losing_its_lease_changes_nothing(): void
    {
        $job = Workflows::start('test.steps', ['n' => 1, 'steal' => true]);

        $this->assertSame('lost', $this->runner()->runOne($job->id)['outcome']);
        $this->assertSame('stolen', $job->refresh()->last_error);
        $this->assertSame(OrchestratorJob::RUNNING, $job->status);
    }

    public function test_unique_keys_keep_a_live_job_and_restart_a_finished_one(): void
    {
        $first = Workflows::start('test.steps', ['n' => 1], 'key-1', 600);
        $same = Workflows::start('test.steps', ['n' => 5], 'key-1');
        $this->assertSame($first->id, $same->id);
        $this->assertSame(['n' => 1], $same->refresh()->payload);

        Workflows::wake('test.steps', ['n' => 9], 'key-1');
        $this->assertTrue($first->refresh()->available_at->lte(now()), 'wake() runs a sleeping job now.');
        $this->assertSame('completed', $this->runner()->runOne($first->id)['outcome']);

        $again = Workflows::start('test.steps', ['n' => 3], 'key-1');
        $this->assertSame($first->id, $again->id);
        $this->assertSame(OrchestratorJob::QUEUED, $again->refresh()->status);
        $this->assertSame(['n' => 3], $again->payload);
        $this->assertNull($again->state);

        $this->assertTrue(Workflows::cancel('key-1'));
        $this->assertSame(OrchestratorJob::CANCELLED, $again->refresh()->status);
    }

    public function test_an_event_starts_each_subscriber_once_even_when_the_fanout_runs_again(): void
    {
        $event = Workflows::emit('test.happened', ['organization_id' => null, 'post_id' => 'p1']);
        $this->assertSame('completed', $this->runner()->runOne($event->id)['outcome']);
        $subscriber = OrchestratorJob::query()->where('type', 'test.sub')->sole();
        $this->assertSame(['organization_id' => null, 'post_id' => 'p1'], $subscriber->payload);
        $this->assertSame('completed', $this->runner()->runOne($subscriber->id)['outcome']);

        // A reclaimed fan-out does not run a finished subscriber again.
        OrchestratorJob::query()->whereKey($event->id)->update(['status' => OrchestratorJob::QUEUED]);
        $this->runner()->runOne($event->id);
        $this->assertSame(1, OrchestratorJob::query()->where('type', 'test.sub')->count());
        $this->assertSame(OrchestratorJob::COMPLETED, $subscriber->refresh()->status);
        $this->assertSame(['sub:p1'], self::$calls);
    }

    public function test_unknown_types_fail_visibly_and_the_command_reports_steps(): void
    {
        $unknown = Workflows::start('test.missing', []);
        $known = Workflows::start('test.steps', ['n' => 1]);

        $this->assertSame(0, Artisan::call('orchestrator:work', ['--limit' => 10, '--seconds' => 10]));
        $output = Artisan::output();
        $this->assertStringContainsString($known->id.' test.steps completed', $output);
        $this->assertStringContainsString($unknown->id.' test.missing unknown', $output);
        $this->assertSame('No workflow is registered for test.missing.', $unknown->refresh()->last_error);
        $this->assertNotNull(\DB::table('orchestrator_activity')->value('last_finished_at'));
    }

    private function runner(): Runner
    {
        return app(Runner::class);
    }
}

class StepsWorkflow extends Workflow
{
    public function handle(OrchestratorJob $job): Step
    {
        if ($job->payload['steal'] ?? false) {
            OrchestratorJob::query()->whereKey($job->id)->update(['lease_id' => (string) Str::uuid(), 'last_error' => 'stolen']);

            return Step::complete();
        }
        $done = ($job->state['done'] ?? 0) + 1;

        return $done >= $job->payload['n'] ? Step::complete() : Step::next(['done' => $done], now()->addMinutes(5));
    }
}

class FlakyWorkflow extends Workflow
{
    public function handle(OrchestratorJob $job): Step
    {
        EngineTest::$calls[] = 'handle';
        array_pop(EngineTest::$calls);

        throw new RuntimeException('boom '.$job->attempts);
    }

    public function retryDelay(int $attempt): int
    {
        return $attempt * 10;
    }

    public function failed(OrchestratorJob $job, string $error): void
    {
        EngineTest::$calls[] = 'failed:'.$error;
    }
}

class SubscriberWorkflow extends Workflow
{
    public function handle(OrchestratorJob $job): Step
    {
        EngineTest::$calls[] = 'sub:'.$job->payload['post_id'];

        return Step::complete();
    }
}
