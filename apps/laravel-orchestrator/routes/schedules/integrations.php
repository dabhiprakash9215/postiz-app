<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Integrations\RefreshTokens;

// refreshTokenWorkflow: one sweep job per run; a live sweep is kept.
$cron->callback('orchestrator-refresh-tokens', fn () => Workflows::start(RefreshTokens::TYPE, [], RefreshTokens::TYPE));
