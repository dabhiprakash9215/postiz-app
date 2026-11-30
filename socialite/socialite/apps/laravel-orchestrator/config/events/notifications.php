<?php

use App\Orchestration\Workflows;
use App\Orchestrator\Notifications\ChannelDisconnectedNotification;
use App\Orchestrator\Notifications\PostFailedNotification;
use App\Orchestrator\Notifications\PostPublishedNotification;
use App\Orchestrator\Notifications\StartPublishReminder;
use App\Orchestrator\Notifications\StartStreak;

return [
    Workflows::POST_CHANGED => [StartPublishReminder::TYPE],
    // NestJS sends the success notification and starts the streak when the
    // root post publishes, not after its comments.
    Workflows::POST_ROOT_PUBLISHED => [PostPublishedNotification::TYPE, StartStreak::TYPE],
    Workflows::POST_FAILED => [PostFailedNotification::TYPE],
    Workflows::CHANNEL_DISCONNECTED => [ChannelDisconnectedNotification::TYPE],
];
