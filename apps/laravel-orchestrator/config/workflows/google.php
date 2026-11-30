<?php

use App\Orchestrator\Google\StartSheetsSync;
use App\Orchestrator\Google\SyncCalendarEvent;
use App\Orchestrator\Google\SyncSheet;

return [
    SyncCalendarEvent::TYPE => SyncCalendarEvent::class,
    StartSheetsSync::TYPE => StartSheetsSync::class,
    SyncSheet::TYPE => SyncSheet::class,
];
