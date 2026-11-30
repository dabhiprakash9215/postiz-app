<?php

namespace App\Orchestrator\Plugs;

use App\Models\OrchestratorJob;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;

/** post.published: starts the plugs timeline of the post, once per post. */
class StartPlugs extends Workflow
{
    public const TYPE = 'plugs.start';

    public function handle(OrchestratorJob $job): Step
    {
        $postId = $job->payload['post_id'] ?? null;
        if (is_string($postId) && $postId !== '') {
            Workflows::startOnce(Plugs::TYPE, ['post_id' => $postId, 'organization_id' => $job->organization_id], Plugs::TYPE.':'.$postId, null, $job->organization_id);
        }

        return Step::complete();
    }
}
