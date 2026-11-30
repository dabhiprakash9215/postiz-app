<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Google\StartSheetsSync;
use App\Orchestrator\Google\SyncCalendarEvent;

return [
    Workflows::POST_CHANGED => [SyncCalendarEvent::TYPE, StartSheetsSync::TYPE],
    // The root publishing marks the event "Published" without waiting for its comments.
    Workflows::POST_ROOT_PUBLISHED => [SyncCalendarEvent::TYPE, StartSheetsSync::TYPE],
    Workflows::POST_PUBLISHED => [SyncCalendarEvent::TYPE, StartSheetsSync::TYPE],
    Workflows::POST_FAILED => [SyncCalendarEvent::TYPE, StartSheetsSync::TYPE],
];
