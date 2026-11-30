<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Plugs\StartPlugs;

return [
    Workflows::POST_PUBLISHED => [StartPlugs::TYPE],
];
