<?php

namespace App\Orchestrator\Google;

use App\Models\GoogleWorkspaceAccount;
use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\GoogleWorkspaceService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rewrites one account's spreadsheet with the organization's latest posts.
 * While this job runs, StartSheetsSync finds it live and does not queue
 * another, so a post event recorded during the rewrite runs it once more.
 */
class SyncSheet extends Workflow
{
    public const TYPE = GoogleWorkspaceService::SHEETS_WORKFLOW;

    private const RERUN_SECONDS = 30;

    public function __construct(private GoogleWorkspaceService $google) {}

    public function handle(OrchestratorJob $job): Step
    {
        $account = GoogleWorkspaceAccount::query()->active()->where('organization_id', $job->organization_id)
            ->where('sheets_enabled', true)->find($job->payload['account_id'] ?? null);
        if (! $account) {
            return Step::complete();
        }

        // A few seconds of margin covers events inserted just before their transaction committed.
        $startedAt = now()->subSeconds(5);
        try {
            $this->google->syncSheet($account);
        } catch (ConnectionException|RequestException $exception) {
            return Step::retry('Google Sheets is unavailable: '.$exception->getMessage());
        } catch (Throwable $exception) {
            Log::info('Google Sheets sync failed', ['account_id' => $account->id, 'error' => $exception->getMessage()]);
            $account->forceFill(['last_error' => Str::limit($exception->getMessage(), 250)])->save();

            return Step::complete();
        }

        $changed = OrchestratorJob::query()->where('organization_id', $job->organization_id)
            ->whereIn('type', array_map(fn (string $event) => Workflows::EVENT_PREFIX.$event, [
                Workflows::POST_CHANGED, Workflows::POST_ROOT_PUBLISHED, Workflows::POST_PUBLISHED, Workflows::POST_FAILED,
            ]))->where('created_at', '>=', $startedAt)->exists();

        return $changed ? Step::next(null, self::RERUN_SECONDS) : Step::complete();
    }
}
