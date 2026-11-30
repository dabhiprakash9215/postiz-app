<?php

return [
    'backend_path' => env('POSTIZ_BACKEND_PATH') ?: dirname(__DIR__, 2).'/laravel-backend',

    // One cron run (schedule:run every minute) works through bounded batches.
    'batch_limit' => (int) env('ORCHESTRATOR_BATCH_LIMIT', 25),
    'batch_seconds' => (int) env('ORCHESTRATOR_BATCH_SECONDS', 20),

    // Workflow keys map to handlers in config/workflows/*.php, and domain
    // events map to the workflow keys that subscribe to them in
    // config/events/*.php. Each feature owns its own file.
];
