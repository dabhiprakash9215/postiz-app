<?php

namespace App\Admin;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

class CronTasks
{
    private ?bool $installed = null;
    private bool $unavailable = false;

    public function __construct(private CronCatalog $catalog) {}

    public function installed(): bool
    {
        if ($this->installed === null) {
            try {
                $this->installed = Schema::hasTable('admin_cron_tasks')
                    && Schema::hasTable('admin_cron_runs') && Schema::hasTable('admin_cron_workers');
            } catch (PDOException) {
                $this->installed = false;
                $this->unavailable = true;
            }
        }
        return $this->installed;
    }

    public function heartbeat(string $worker): void
    {
        if ($this->installed()) {
            DB::table('admin_cron_workers')->upsert([
                ['worker' => $worker, 'last_seen_at' => $this->now()],
            ], ['worker'], ['last_seen_at']);
        }
    }

    public function locked(string $task): object
    {
        DB::table('admin_cron_tasks')->insertOrIgnore(['task' => $task]);

        return DB::table('admin_cron_tasks')->where('task', $task)->lockForUpdate()->first();
    }

    public function run(string $task, bool $manual, Closure $work, ?CronRunOutput $output = null): int
    {
        if (! $this->installed()) {
            if ($this->unavailable) {
                return 1;
            }
            // Existing jobs continue to run during the deployment before migrations apply.
            return $manual ? 0 : $work();
        }

        $run = $this->claim($task, $manual);
        if ($run === null) {
            return 0;
        }

        try {
            $result = $work();
        } catch (Throwable $exception) {
            $output?->failure($exception);
            $this->finish($task, $run, 1, $output);
            throw $exception;
        }
        $this->finish($task, $run, $result, $output);

        return $result;
    }

    private function claim(string $task, bool $manual): ?string
    {
        return DB::transaction(function () use ($task, $manual): ?string {
            $row = $this->locked($task);
            $now = $this->now();
            if (! $row->enabled || ($manual && ! $row->requested_at)
                || ($row->leased_until && $now->lt($row->leased_until))
                || ($row->last_started_at && $now->copy()->startOfMinute()->lte($row->last_started_at))) {
                return null;
            }

            if ($row->active_run) {
                DB::table('admin_cron_runs')->where('id', $row->active_run)->where('status', 'running')
                    ->update(['status' => 'interrupted', 'finished_at' => $now]);
            }

            $id = (string) Str::uuid();
            DB::table('admin_cron_runs')->insert([
                'id' => $id, 'task' => $task, 'trigger' => $row->requested_at ? 'manual' : 'scheduled',
                'requested_by' => $row->requested_by, 'status' => 'running', 'started_at' => $now,
            ]);
            DB::table('admin_cron_tasks')->where('task', $task)->update([
                'active_run' => $id, 'leased_until' => $now->copy()->addMinutes($this->catalog->find($task)['overlap']),
                'last_started_at' => $now,
                'requested_at' => null, 'requested_by' => null,
            ]);

            return $id;
        }, attempts: 3);
    }

    private function finish(string $task, string $run, int $result, ?CronRunOutput $output): void
    {
        DB::transaction(function () use ($task, $run, $result, $output): void {
            $state = DB::table('admin_cron_tasks')->where('task', $task)->lockForUpdate()->first();
            if ($state?->active_run !== $run) {
                return;
            }
            DB::table('admin_cron_runs')->where('id', $run)->update([
                'status' => $result === 0 ? 'succeeded' : 'failed', 'finished_at' => $this->now(), 'exit_code' => $result,
            ]);
            if ($output && Schema::hasTable('admin_cron_run_logs')) {
                DB::table('admin_cron_run_logs')->insert(['run_id' => $run] + $output->capture());
            }
            DB::table('admin_cron_tasks')->where('task', $task)->update(['active_run' => null, 'leased_until' => null]);
        }, attempts: 3);
    }

    private function now(): Carbon
    {
        return Carbon::now('UTC');
    }
}
