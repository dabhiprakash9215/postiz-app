<?php

namespace App\Admin;

use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Console\Output\OutputInterface;

class CronScheduler
{
    private array $runners = [];

    public function __construct(private CronCatalog $catalog, private CronTasks $tasks) {}

    public function boot(string $worker): self
    {
        $scheduler = $this;
        Artisan::command('postiz:managed-cron {task} {--manual}', function () use ($scheduler): int {
            return $scheduler->run($this->argument('task'), (bool) $this->option('manual'), $this->getOutput());
        })->purpose('Run one registered admin-managed scheduled job');

        Schedule::call(fn () => $this->tasks->heartbeat($worker))->name('admin-cron-heartbeat:'.$worker)->everyMinute();

        return $this;
    }

    public function command(string $key, string $command, array $arguments = [], bool $background = false): void
    {
        $this->register($key, fn (OutputInterface $output) => Artisan::call($command, $arguments, $output), $background);
    }

    public function callback(string $key, Closure $work): void
    {
        $this->register($key, static function (OutputInterface $output) use ($work): int {
            $work();
            $output->writeln('Workflow sweep requested.');

            return 0;
        }, false);
    }

    public function run(string $key, bool $manual, OutputInterface $output): int
    {
        if (! isset($this->runners[$key])) {
            return 1;
        }

        $capture = new CronRunOutput($output);

        return $this->tasks->run($key, $manual, fn () => ($this->runners[$key])($capture), $capture);
    }

    private function register(string $key, Closure $runner, bool $background): void
    {
        $definition = $this->catalog->find($key);
        $this->runners[$key] = $runner;
        $row = $this->tasks->installed() ? DB::table('admin_cron_tasks')->where('task', $key)->first() : null;
        $expression = $this->catalog->expression($key, $row?->cadence);

        $scheduled = Schedule::command('postiz:managed-cron', [$key])
            ->description($definition['label'])->timezone($this->catalog->timezone())
            ->cron($expression)->withoutOverlapping($definition['overlap'])
            ->when(fn () => ! $this->tasks->installed()
                || (bool) (DB::table('admin_cron_tasks')->where('task', $key)->value('enabled') ?? true));

        $manual = Schedule::command('postiz:managed-cron', [$key, '--manual'])
            ->description($definition['label'].' (on request)')->everyMinute()
            ->withoutOverlapping($definition['overlap'])
            ->when(fn () => $this->tasks->installed() && DB::table('admin_cron_tasks')
                ->where('task', $key)->where('enabled', true)->whereNotNull('requested_at')->exists());

        if ($background) {
            $scheduled->runInBackground();
            $manual->runInBackground();
        }
    }
}
