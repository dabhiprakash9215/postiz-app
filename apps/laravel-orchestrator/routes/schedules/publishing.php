<?php

use App\Orchestrator\Publishing\RecoverMissingPosts;
use Illuminate\Support\Facades\Artisan;

Artisan::command('publishing:recover-missing', function (RecoverMissingPosts $recover): int {
    $ids = $recover->run();
    $this->line(json_encode(['queued' => count($ids)], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Queue scheduled posts of the last two days that have no publishing job');

// missingPostWorkflow: an hourly sweep.
$cron->command('orchestrator-recover-publishing', 'publishing:recover-missing');
