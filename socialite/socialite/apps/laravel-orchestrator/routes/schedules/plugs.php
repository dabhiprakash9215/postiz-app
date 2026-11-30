<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Plugs\AutopostSweep;
use Illuminate\Support\Facades\Schedule;

// autoPostWorkflow: one sweep job per hour starts a run for each active autopost.
Schedule::call(fn () => Workflows::start(AutopostSweep::TYPE, [], AutopostSweep::TYPE))
    ->name('plugs:autopost-sweep')->hourly();
