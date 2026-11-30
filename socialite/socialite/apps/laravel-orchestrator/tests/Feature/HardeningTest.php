<?php

namespace Tests\Feature;

use App\Models\OrchestratorJob;
use App\Orchestration\Redact;
use App\Orchestration\SafeUrl;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use RuntimeException;

class HardeningTest extends TestCase
{
    use DatabaseTransactions;

    public function test_credentials_are_redacted_from_step_errors_before_they_are_stored(): void
    {
        $this->assertSame(
            'cURL error 28 for [url] Authorization: Bearer [redacted] key=[redacted]&a=1',
            Redact::message('cURL error 28 for https://graph.threads.net/refresh_access_token?access_token=SECRET123 Authorization: Bearer abc.def~g key=xyz&a=1'),
        );

        config(['workflows.hardening' => ['test.leaky' => LeakyWorkflow::class]]);
        $job = Workflows::start('test.leaky', []);
        app(Runner::class)->runOne($job->id);

        $this->assertSame('Could not reach [url] with access_token=[redacted]', $job->refresh()->last_error);
        $this->assertStringNotContainsString('SECRET', (string) $job->last_error);
    }

    public function test_size_limited_clients_keep_the_address_pin(): void
    {
        $safe = new SafeUrl;
        $target = ['url' => 'https://feeds.example.test/rss', 'host' => 'feeds.example.test', 'port' => 443, 'ip' => '93.184.216.34'];

        $options = $safe->client($target)->withOptions(['curl' => $safe->sizeLimit(100)])->getOptions();

        $this->assertSame(['feeds.example.test:443:93.184.216.34'], $options['curl'][CURLOPT_RESOLVE]);
        $this->assertFalse($options['curl'][CURLOPT_NOPROGRESS]);
        $this->assertArrayNotHasKey('stream', $options, 'Streaming would switch to a handler that drops the pin.');
        $abort = $options['curl'][CURLOPT_PROGRESSFUNCTION];
        $this->assertSame(0, $abort(null, 0, 100));
        $this->assertSame(1, $abort(null, 0, 101));
        $this->assertSame(1, $abort(null, 5000, 0), 'A declared size over the limit aborts before the body arrives.');
    }

    public function test_a_finished_unique_job_restarts_once_and_a_live_one_is_kept(): void
    {
        config(['workflows.hardening' => ['test.leaky' => LeakyWorkflow::class]]);
        $first = Workflows::start('test.leaky', ['n' => 1], 'hardening-key');
        OrchestratorJob::query()->whereKey($first->id)->update(['status' => OrchestratorJob::COMPLETED, 'finished_at' => now()]);

        $restarted = Workflows::start('test.leaky', ['n' => 2], 'hardening-key');
        $kept = Workflows::start('test.leaky', ['n' => 3], 'hardening-key');

        $this->assertSame($first->id, $restarted->id);
        $this->assertSame($first->id, $kept->id);
        $this->assertSame(OrchestratorJob::QUEUED, $kept->refresh()->status);
        $this->assertSame(['n' => 2], $kept->payload);
        $this->assertSame(1, OrchestratorJob::query()->where('unique_key', 'hardening-key')->count());
    }
}

class LeakyWorkflow extends Workflow
{
    public function handle(OrchestratorJob $job): Step
    {
        throw new RuntimeException('Could not reach https://graph.threads.net/me?access_token=SECRET with access_token=SECRET');
    }
}
