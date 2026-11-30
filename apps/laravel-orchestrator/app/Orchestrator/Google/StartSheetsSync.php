<?php

namespace App\Orchestrator\Google;

use App\Models\GoogleWorkspaceAccount;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;

/**
 * post.changed / post.published / post.failed: queues a rewrite of the
 * spreadsheets the post's author connected (each sheet lists only its
 * owner's posts). The rewrite waits a little and keeps one live job per
 * account, so a burst of changes writes the sheet once.
 */
class StartSheetsSync extends Workflow
{
    public const TYPE = 'google.sheets-sync-start';

    private const DEBOUNCE_SECONDS = 30;

    public function handle(OrchestratorJob $job): Step
    {
        $authorId = Post::query()->where('organization_id', $job->organization_id)
            ->whereKey($job->payload['post_id'] ?? null)->value('created_by_user_id') ?? ($job->payload['user_id'] ?? null);
        if ($authorId === null) {
            return Step::complete();
        }

        GoogleWorkspaceAccount::query()->active()->where('organization_id', $job->organization_id)
            ->where('user_id', $authorId)->where('sheets_enabled', true)
            ->pluck('id')->each(fn (string $id) => Workflows::start(SyncSheet::TYPE, [
                'account_id' => $id, 'organization_id' => $job->organization_id,
            ], SyncSheet::TYPE.':'.$id, self::DEBOUNCE_SECONDS, $job->organization_id));

        return Step::complete();
    }
}
