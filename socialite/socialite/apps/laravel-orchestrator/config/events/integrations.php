<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Integrations\SendWebhooks;

return [
    Workflows::POST_PUBLISHED => [SendWebhooks::TYPE],
];
