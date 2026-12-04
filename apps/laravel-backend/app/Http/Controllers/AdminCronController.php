<?php

namespace App\Http\Controllers;

use App\Admin\ConsoleAudit;
use App\Admin\CronCatalog;
use App\Admin\CronTasks;
use Cron\CronExpression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class AdminCronController
{
    public function __construct(private CronTasks $tasks, private CronCatalog $catalog, private ConsoleAudit $audit) {}

    public function index(): JsonResponse
    {
        $this->requireSchema();
        $states = DB::table('admin_cron_tasks')->get()->keyBy('task');
        $heartbeats = DB::table('admin_cron_workers')->pluck('last_seen_at', 'worker');
        $now = Carbon::now('UTC');
        $timezone = $this->catalog->timezone();
        $jobs = [];

        foreach ($this->catalog->all() as $key) {
            $definition = $this->catalog->find($key);
            $state = $states->get($key);
            $enabled = (bool) ($state->enabled ?? true);
            $expression = $this->catalog->expression($key, $state?->cadence);
            $lastSeen = $heartbeats[$definition['worker']] ?? null;
            $recentRun = DB::table('admin_cron_runs')->where('task', $key)->latest('started_at')->first();
            $jobs[] = [
                'id' => $key, 'name' => $definition['label'], 'worker' => $definition['worker'],
                'workerOnline' => $lastSeen !== null && $now->copy()->subMinutes(3)->lt($lastSeen),
                'workerLastSeenAt' => $this->date($lastSeen),
                'enabled' => $enabled, 'available' => $definition['available'],
                'cadence' => $state?->cadence ?? 'default', 'cadences' => $definition['cadences'],
                'expression' => $expression,
                'nextAt' => $enabled && $definition['available']
                    ? (new CronExpression($expression))->getNextRunDate($now, 0, false, $timezone)->format(DATE_ATOM) : null,
                'requestedAt' => $this->date($state?->requested_at),
                'requiresConfirmation' => $definition['confirm'],
                'lastRun' => $recentRun ? $this->presentRun($recentRun, $state, $now) : null,
            ];
        }

        return response()->json(['items' => $jobs, 'timezone' => $timezone]);
    }

    public function history(Request $request): JsonResponse
    {
        $this->requireSchema();
        $filters = $request->validate([
            'task' => ['nullable', 'string', Rule::in($this->catalog->all())],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
        ]);
        $query = DB::table('admin_cron_runs')->latest('started_at')->orderByDesc('id');
        if (! empty($filters['task'])) {
            $query->where('task', $filters['task']);
        }
        $page = $query->paginate(25);
        $states = DB::table('admin_cron_tasks')->whereIn('task', collect($page->items())->pluck('task')->unique()->all())->get()->keyBy('task');
        $now = Carbon::now('UTC');

        return response()->json([
            'items' => $page->through(fn (object $row) => $this->presentRun($row, $states->get($row->task), $now))->items(),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(),
        ]);
    }

    public function runLog(string $run): JsonResponse
    {
        $this->requireSchema();
        abort_unless(Schema::hasTable('admin_cron_run_logs'), 503, 'Run logs require the latest database migration.');
        $row = DB::table('admin_cron_runs')->where('id', $run)->first();
        abort_unless($row, 404, 'Scheduled task run not found.');
        $state = DB::table('admin_cron_tasks')->where('task', $row->task)->first();
        $log = DB::table('admin_cron_run_logs')->where('run_id', $run)->first();

        return response()->json([
            'run' => $this->presentRun($row, $state, Carbon::now('UTC')),
            'captured' => $log !== null,
            'output' => $log?->output ?? '',
            'withheldLines' => (int) ($log?->withheld_lines ?? 0),
            'truncated' => (bool) ($log?->truncated ?? false),
            'exceptionType' => $log?->exception_type,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $task): JsonResponse
    {
        $this->requireSchema();
        $definition = $this->catalog->find($task);
        $data = $request->validate([
            'enabled' => ['required_without:cadence', 'boolean'],
            'cadence' => ['required_without:enabled', 'string', Rule::in(array_keys($definition['cadences']))],
        ]);

        DB::transaction(function () use ($request, $task, $data): void {
            $state = $this->tasks->locked($task);
            $changes = [];
            if (array_key_exists('enabled', $data) && (bool) $data['enabled'] !== (bool) $state->enabled) {
                $changes['enabled'] = (bool) $data['enabled'];
                if (! $changes['enabled']) {
                    $changes['requested_at'] = null;
                    $changes['requested_by'] = null;
                }
                $this->audit->record($request->user()->id, $changes['enabled'] ? 'cron.resumed' : 'cron.paused', reason: $task);
            }
            if (array_key_exists('cadence', $data) && $data['cadence'] !== ($state->cadence ?? 'default')) {
                $changes['cadence'] = $data['cadence'] === 'default' ? null : $data['cadence'];
                $this->audit->record($request->user()->id, 'cron.cadence_updated', reason: $task.' → '.$data['cadence']);
            }
            if ($changes !== []) {
                DB::table('admin_cron_tasks')->where('task', $task)->update($changes);
            }
        }, attempts: 3);

        return response()->json(['updated' => true]);
    }

    public function requestRun(Request $request, string $task): JsonResponse
    {
        $this->requireSchema();
        $definition = $this->catalog->find($task);
        abort_unless($definition['available'], 409, 'This worker configuration disables this task.');
        if ($definition['confirm']) {
            $request->validate(['confirm' => ['required', 'accepted']]);
        }

        DB::transaction(function () use ($request, $task): void {
            $state = $this->tasks->locked($task);
            abort_unless($state->enabled, 409, 'Resume this task before requesting a run.');
            abort_if($state->requested_at, 409, 'A run is already queued.');
            DB::table('admin_cron_tasks')->where('task', $task)->update([
                'requested_at' => Carbon::now('UTC'), 'requested_by' => $request->user()->id,
            ]);
            $this->audit->record($request->user()->id, 'cron.run_requested', reason: $task);
        }, attempts: 3);

        return response()->json(['queued' => true], 202);
    }

    public function cancelRun(Request $request, string $task): JsonResponse
    {
        $this->requireSchema();
        $this->catalog->find($task);
        DB::transaction(function () use ($request, $task): void {
            $state = $this->tasks->locked($task);
            abort_unless($state->requested_at, 409, 'There is no waiting request to cancel.');
            DB::table('admin_cron_tasks')->where('task', $task)->update(['requested_at' => null, 'requested_by' => null]);
            $this->audit->record($request->user()->id, 'cron.run_cancelled', reason: $task);
        }, attempts: 3);

        return response()->json(['cancelled' => true]);
    }

    private function requireSchema(): void
    {
        abort_unless($this->tasks->installed(), 503, 'Scheduled task management requires the latest database migration.');
    }

    private function presentRun(object $row, ?object $state, Carbon $now): array
    {
        $expired = $row->status === 'running'
            && (! $state?->leased_until || $state->active_run !== $row->id || $now->gte($state->leased_until));

        return [
            'id' => $row->id, 'task' => $row->task, 'trigger' => $row->trigger,
            'status' => $expired ? 'interrupted' : $row->status, 'exitCode' => $row->exit_code,
            'startedAt' => $this->date($row->started_at), 'finishedAt' => $this->date($row->finished_at),
        ];
    }

    private function date(?string $value): ?string
    {
        return $value ? Carbon::parse($value, 'UTC')->toISOString() : null;
    }
}
