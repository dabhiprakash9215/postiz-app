<?php

use App\Orchestrator\Notifications\Digest;
use App\Orchestrator\Notifications\EmailSender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// The email sender and the digest are commands, not workflow jobs: the sender
// paces itself through most of a minute, which a workflow step must not do.
Artisan::command('notifications:send-emails {--limit=250} {--seconds=50}', function (EmailSender $sender): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    $seconds = filter_var($this->option('seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 300]]);
    if ($limit === false || $seconds === false) {
        $this->error('Use a limit of 1 to 1000 emails and a time budget of 1 to 300 seconds.');

        return 1;
    }

    $counts = $sender->run($limit, $seconds);
    $this->line($counts === null ? 'The email sender is already running.' : json_encode($counts, JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Deliver queued emails with the configured rate limit');

Artisan::command('notifications:digest', function (Digest $digest): int {
    $this->line(json_encode(['organizations' => $digest->run()], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Send the digest email of organizations whose first pending item is an hour old');

// The sender paces itself through most of the minute, so it runs beside the
// other commands instead of delaying them.
// Foreground with a short budget: shared hosts often disable proc_open, which
// runInBackground needs, and the minute is shared with publishing.
if (config('notifications.mail_background')) {
    Schedule::command('notifications:send-emails', ['--seconds' => 50])->everyMinute()->withoutOverlapping(4)->runInBackground();
} else {
    Schedule::command('notifications:send-emails', ['--seconds' => config('notifications.mail_seconds')])->everyMinute()->withoutOverlapping(4);
}
// Checked every five minutes so a digest leaves about an hour after its first item.
Schedule::command('notifications:digest')->everyFiveMinutes()->withoutOverlapping(10);
