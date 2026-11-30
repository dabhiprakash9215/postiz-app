<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Integrations\RefreshTokens;
use Illuminate\Support\Facades\Schedule;

// refreshTokenWorkflow: one sweep job per run; a live sweep is kept.
Schedule::call(fn () => Workflows::start(RefreshTokens::TYPE, [], RefreshTokens::TYPE))
    ->name('integrations:refresh-tokens')->everyFifteenMinutes();
