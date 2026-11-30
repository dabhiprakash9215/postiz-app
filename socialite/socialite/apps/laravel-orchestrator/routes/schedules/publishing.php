<?php

use App\Orchestrator\Publishing\RecoverMissingPosts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('publishing:recover-missing', function (RecoverMissingPosts $recover): int {
    $ids = $recover->run();
    $this->line(json_encode(['queued' => count($ids)], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Queue scheduled posts of the last two days that have no publishing job');

// missingPostWorkflow: an hourly sweep.
Schedule::command('publishing:recover-missing')->hourly()->withoutOverlapping(30);
