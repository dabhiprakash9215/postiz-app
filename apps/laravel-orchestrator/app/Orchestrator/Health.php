<?php

namespace App\Orchestrator;

use App\Models\OrchestratorJob;
use App\Models\SocialConnection;
use App\Orchestrator\Engine\Registry;
use App\Orchestration\Workflows;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class Health
{
    public function __construct(private Registry $registry) {}

    public function report(int $staleMinutes): array
    {
        try {
            $activity = DB::table('orchestrator_activity')->where('id', 1)->first();
            $publishing = DB::table('publish_scheduler_activity')->where('id', 1)->first();
        } catch (Throwable) {
            return ['ok' => false, 'database' => false];
        }

        $cutoff = now()->subMinutes($staleMinutes);
        $due = OrchestratorJob::query()->due();
        $oldest = (clone $due)->min('available_at');
        $known = array_keys($this->registry->workflows());
        $unknown = OrchestratorJob::query()->whereIn('status', OrchestratorJob::LIVE)
            ->where('type', 'not like', Workflows::EVENT_PREFIX.'%')->whereNotIn('type', $known ?: [''])
            ->distinct()->pluck('type')->all();

        $report = [
            'database' => true,
            'lastStartedAt' => $activity?->last_started_at, 'lastFinishedAt' => $activity?->last_finished_at,
            'publishLastFinishedAt' => $publishing?->last_finished_at,
            'staleCron' => ! $activity?->last_finished_at || Carbon::parse($activity->last_finished_at)->lt($cutoff),
            'stalePublishing' => ! $publishing?->last_finished_at || Carbon::parse($publishing->last_finished_at)->lt($cutoff),
            'due' => (clone $due)->count(),
            'backlog' => $oldest !== null && Carbon::parse($oldest)->lt($cutoff),
            'failedLastDay' => OrchestratorJob::query()->where('status', OrchestratorJob::FAILED)->where('finished_at', '>=', now()->subDay())->count(),
            'unknownTypes' => $unknown,
            'sharedKey' => $this->sharedKey(),
            'storage' => is_dir(Storage::disk('local')->path('')),
        ];
        $report['ok'] = ! $report['staleCron'] && ! $report['stalePublishing'] && ! $report['backlog']
            && $report['failedLastDay'] === 0 && $unknown === [] && $report['sharedKey'] !== false && $report['storage'];

        return ['ok' => $report['ok']] + $report;
    }

    /** The APP_KEY must match the API's, or every stored credential is unreadable. */
    private function sharedKey(): ?bool
    {
        $channel = SocialConnection::query()->whereNotNull('access_token')->orWhereNotNull('app_password')->first();
        if (! $channel) {
            return null;
        }
        try {
            $channel->access_token ?? $channel->app_password;

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
}
