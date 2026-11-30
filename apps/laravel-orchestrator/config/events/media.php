<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Media\ProcessMedia;

return [
    // The API records the event only when the media service is configured.
    Workflows::MEDIA_UPLOADED => [ProcessMedia::TYPE],
];
