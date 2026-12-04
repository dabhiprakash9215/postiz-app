<?php

use App\Admin\CronScheduler;
use App\Models\OrchestratorJob;
use App\Operations\PublishDue;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Health;
use Illuminate\Support\Facades\Artisan;

Artisan::command('orchestrator:work {--limit=} {--seconds=}', function (Runner $runner): int {
    $limit = filter_var($this->option('limit') ?? config('orchestrator.batch_limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
    $seconds = filter_var($this->option('seconds') ?? config('orchestrator.batch_seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
    if ($limit === false || $seconds === false) {
        $this->error('Use a limit of 1 to 200 steps and a time budget of 1 to 300 seconds.');

        return 1;
    }

    $results = $runner->run($limit, $seconds);
    if ($results === null) {
        $this->line('The orchestrator is already running.');

        return 0;
    }
    foreach ($results as $result) {
        $this->line($result['id'].' '.$result['type'].' '.$result['outcome']);
    }

    return 0;
})->purpose('Run a bounded batch of due workflow steps');

Artisan::command('orchestrator:publish {--limit=100} {--seconds=20}', function (PublishDue $publishDue): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
    $seconds = filter_var($this->option('seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
    if ($limit === false || $seconds === false) {
        $this->error('Use a limit of 1 to 500 jobs and a time budget of 1 to 60 seconds.');

        return 1;
    }

    if (! $publishDue->run($limit, $seconds, fn (string $line) => $this->line($line))) {
        $this->line('Publishing is already running.');
    }

    return 0;
})->purpose('Publish a bounded batch of due posts');

Artisan::command('orchestrator:status {--stale-minutes=10}', function (Health $health): int {
    $minutes = filter_var($this->option('stale-minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
    if ($minutes === false) {
        $this->error('Use a stale threshold of 1 to 1440 minutes.');

        return 1;
    }

    $report = $health->report($minutes);
    $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

    return $report['ok'] ? 0 : 1;
})->purpose('Report cron liveness, backlog, failed workflows and shared configuration');

Artisan::command('orchestrator:prune {--days=30}', function (): int {
    $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
    if ($days === false) {
        $this->error('Use a retention of 1 to 3650 days.');

        return 1;
    }

    // Failed jobs are kept three times longer so incidents stay traceable.
    $completed = OrchestratorJob::query()->whereIn('status', [OrchestratorJob::COMPLETED, OrchestratorJob::CANCELLED])
        ->where('finished_at', '<', now()->subDays($days))->delete();
    $failed = OrchestratorJob::query()->where('status', OrchestratorJob::FAILED)
        ->where('finished_at', '<', now()->subDays($days * 3))->delete();
    $this->line(json_encode(['completed' => $completed, 'failed' => $failed], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Delete finished workflow rows past the retention period');

// One cron entry runs everything: * * * * * php artisan schedule:run
// Publishing (20s), workflow steps (20s) and email delivery (10s) share the
// minute, so their budgets add up to less than 60 seconds.
$cron = app(CronScheduler::class)->boot('orchestrator');
$cron->command('orchestrator-publish', 'orchestrator:publish');
$cron->command('orchestrator-work', 'orchestrator:work');
$cron->command('orchestrator-prune', 'orchestrator:prune');

// Recurring sweeps of each feature (replacing Temporal's long-running
// workflows) live in routes/schedules/*.php.
foreach (glob(__DIR__.'/schedules/*.php') ?: [] as $schedule) {
    require $schedule;
}
