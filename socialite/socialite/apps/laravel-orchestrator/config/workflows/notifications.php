<?php

use App\Orchestrator\Notifications\ChannelDisconnectedNotification;
use App\Orchestrator\Notifications\PostFailedNotification;
use App\Orchestrator\Notifications\PostPublishedNotification;
use App\Orchestrator\Notifications\PublishReminder;
use App\Orchestrator\Notifications\StartPublishReminder;
use App\Orchestrator\Notifications\StartStreak;
use App\Orchestrator\Notifications\Streak;

return [
    PostPublishedNotification::TYPE => PostPublishedNotification::class,
    StartPublishReminder::TYPE => StartPublishReminder::class,
    PublishReminder::TYPE => PublishReminder::class,
    PostFailedNotification::TYPE => PostFailedNotification::class,
    ChannelDisconnectedNotification::TYPE => ChannelDisconnectedNotification::class,
    StartStreak::TYPE => StartStreak::class,
    Streak::TYPE => Streak::class,
];
