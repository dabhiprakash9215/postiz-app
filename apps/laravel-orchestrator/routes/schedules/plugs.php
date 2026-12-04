<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Plugs\AutopostSweep;

// autoPostWorkflow: one sweep job per hour starts a run for each active autopost.
$cron->callback('orchestrator-autopost', fn () => Workflows::start(AutopostSweep::TYPE, [], AutopostSweep::TYPE));
