<?php

use App\Admin\CronScheduler;
use App\Models\GmailAccount;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Services\GmailService;
use App\Operations\PrismaImport;
use App\Operations\PublishDiagnostics;
use App\Operations\PublishDue;
use App\Operations\ReleaseVerification;
use App\Social\PublishException;
use App\Social\Twitch;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('whatsapp:send-due', function (\App\Services\WhatsAppCampaignRunner $runner): void {
    $runner->run();
})->purpose('Submit due WhatsApp campaign messages');

Schedule::command('whatsapp:send-due')->everyMinute()->withoutOverlapping(5);

Artisan::command('postiz:import-prisma {snapshot} {--database=} {--media-dir=} {--mastodon-origin=} {--apply}', function (PrismaImport $import): int {
    return $import->run(
        $this->argument('snapshot'), $this->option('database'), $this->option('media-dir'),
        $this->option('mastodon-origin'), $this->option('apply'), fn (array $event) => $this->line(json_encode($event, JSON_THROW_ON_ERROR)),
    );
})->purpose('Reconcile or import a private Prisma export into an empty MySQL database');

Artisan::command('postiz:publish-due {--limit=5} {--seconds=45}', function (PublishDue $publishDue): int {
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
    $seconds = filter_var($this->option('seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 60]]);
    if ($limit === false || $seconds === false) {
        $this->error('Use a limit of 1 to 20 jobs and a time budget of 1 to 60 seconds.');

        return 1;
    }

    if (! $publishDue->run($limit, $seconds, fn (string $line) => $this->line($line))) {
        $this->line('Publishing is already running.');
    }

    return 0;
})->purpose('Publish a bounded batch of due posts');

Artisan::command('postiz:publish-status {--stale-minutes=10}', function (PublishDiagnostics $diagnostics): int {
    $minutes = filter_var($this->option('stale-minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
    if ($minutes === false) {
        $this->error('Use a stale threshold of 1 to 1440 minutes.');

        return 1;
    }

    $activity = DB::table('publish_scheduler_activity')->where('id', 1)->first();
    $due = ScheduledPublishJob::query()->due();
    $count = (clone $due)->count();
    $oldest = $due->min(DB::raw("CASE WHEN status = 'running' THEN leased_until ELSE available_at END"));
    $failed = ScheduledPublishJob::query()->where('status', ScheduledPublishJob::FAILED)->count();
    $cutoff = now()->subMinutes($minutes);
    $interrupted = $diagnostics->interruptedCount($minutes);
    $stale = ! $activity?->last_finished_at || Carbon::parse($activity->last_finished_at)->lt($cutoff);
    $backlog = $oldest !== null && Carbon::parse($oldest)->lt($cutoff);

    $this->line(json_encode([
        'lastStartedAt' => $activity?->last_started_at, 'lastFinishedAt' => $activity?->last_finished_at,
        'due' => $count, 'oldestDueAt' => $oldest, 'failed' => $failed, 'staleCron' => $stale, 'backlog' => $backlog,
        'interruptedImmediate' => $interrupted,
    ], JSON_THROW_ON_ERROR));

    return $stale || $backlog || $failed > 0 || $interrupted > 0 ? 1 : 0;
})->purpose('Report cron liveness, due backlog and failed posts');

Artisan::command('postiz:publish-inspect {--post=} {--limit=20} {--stale-minutes=10}', function (PublishDiagnostics $diagnostics): int {
    $post = $this->option('post');
    $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    $minutes = filter_var($this->option('stale-minutes'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1440]]);
    if (($post !== null && ! Str::isUuid($post)) || $limit === false || $minutes === false) {
        $this->error('Use a post UUID, a limit of 1 to 100 and a stale threshold of 1 to 1440 minutes.');

        return 1;
    }

    $posts = $diagnostics->inspect($minutes, $limit, $post);
    $this->line(json_encode(['posts' => $posts], JSON_THROW_ON_ERROR));

    return $post !== null && $posts === [] ? 1 : 0;
})->purpose('Inspect publishing incidents or look up a single post without changing it');

Artisan::command('postiz:verify-release {--before-cron} {--stale-minutes=10}', function (ReleaseVerification $verification): int {
    $report = $verification->check();
    $this->line(json_encode($report, JSON_THROW_ON_ERROR));
    if (isset($report['error'])) {
        return 1;
    }
    $scheduler = $this->option('before-cron') ? 0 : $this->call('postiz:publish-status', [
        '--stale-minutes' => $this->option('stale-minutes'),
    ]);

    return $report['ok'] && $scheduler === 0 ? 0 : 1;
})->purpose('Verify public release endpoints and optionally check scheduler health');

Artisan::command('postiz:verify-admin-release {--config-only}', function (ReleaseVerification $verification): int {
    $report = $verification->checkAdmin((bool) $this->option('config-only'));
    $this->line(json_encode($report, JSON_THROW_ON_ERROR));

    return $report['ok'] ? 0 : 1;
})->purpose('Verify admin deployment configuration and the HTTPS console proxy');

Artisan::command('postiz:gmail-sync {--limit=25}', function (GmailService $gmail): int {
    $limit = max(1, min(100, (int) $this->option('limit')));
    $accounts = GmailAccount::query()->get();
    foreach ($accounts as $account) {
        try {
            $count = $gmail->syncMessages($account, $limit);
            $this->line("{$account->email}: synced {$count} messages");
        } catch (\Throwable $e) {
            $this->error("{$account->email}: {$e->getMessage()}");
        }
    }

    return 0;
})->purpose('Sync Gmail messages for all connected accounts');

Artisan::command('postiz:twitch-validate', function (Twitch $twitch): int {
    if (! $twitch->enabled()) {
        return 0;
    }
    $failed = false;
    foreach (SocialConnection::query()->connected()->where('provider', 'twitch')->where('disabled', false)->lazyById() as $channel) {
        try {
            if (! $twitch->checkAuthorization($channel)) {
                $this->warn($channel->id.' requires reconnecting to Twitch.');
            }
        } catch (ConnectionException|PublishException) {
            $this->warn($channel->id.' could not be validated by Twitch.');
            $failed = true;
        }
    }

    return $failed ? 1 : 0;
})->purpose('Check active Twitch authorizations and remove revoked sessions');

Artisan::command('postiz:admin-token-digest', function (\App\Admin\TokenExpiryDigest $digest, \App\Admin\ConsoleSettings $settings): int {
    $this->line($digest->send($settings) ? 'OAuth expiry digest sent.' : 'No OAuth expiry digest was sent.');

    return 0;
})->purpose('Send the admin OAuth expiry digest');

$cron = app(CronScheduler::class)->boot('backend');
$cron->command('admin-token-digest', 'postiz:admin-token-digest');
$cron->command('razorpay-payments', 'postiz:razorpay-reconcile');

Artisan::command('postiz:razorpay-reconcile', function (\App\Services\Billing\RazorpayBilling $billing): int {
    $counts = $billing->reconcilePendingOrders();
    $this->line(json_encode($counts, JSON_THROW_ON_ERROR));

    return $counts['errors'] > 0 ? 1 : 0;
})->purpose('Reconcile pending Razorpay payments and expire checkouts after 15 minutes');

// Set POSTIZ_BACKEND_SCHEDULER=false once apps/laravel-orchestrator runs the cron.
if (config('postiz.backend_scheduler')) {
    $cron->command('backend-publish', 'postiz:publish-due');
    $cron->command('backend-gmail', 'postiz:gmail-sync');
    $cron->command('backend-twitch', 'postiz:twitch-validate', background: true);
}
