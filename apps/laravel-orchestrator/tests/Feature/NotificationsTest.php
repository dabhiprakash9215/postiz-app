<?php

namespace Tests\Feature;

use App\Models\EmailOutbox;
use App\Models\Notification;
use App\Models\NotificationDigestItem;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\User;
use App\Orchestration\Mailer;
use App\Orchestration\Notifications;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Notifications\Digest;
use App\Orchestrator\Notifications\EmailSender;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

class NotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $organization;

    private SocialConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['mail.default' => 'array', 'notifications.mail_per_second' => 1000, 'postiz.frontend_url' => 'https://app.example.test']);
        $this->organization = Organization::create(['name' => 'Notified']);
        foreach (['all' => [true, true, true], 'none' => [false, false, false]] as $name => [$success, $failure, $streak]) {
            $user = User::create(['email' => "$name@example.test", 'provider_name' => 'LOCAL', 'timezone' => 0]);
            $user->forceFill(['send_success_emails' => $success, 'send_failure_emails' => $failure, 'send_streak_emails' => $streak])->save();
            $this->organization->memberships()->create(['user_id' => $user->id]);
        }
        $this->connection = SocialConnection::create([
            'organization_id' => $this->organization->id, 'provider' => 'mastodon', 'account_id' => '1', 'handle' => 'alice<b>@example.social',
        ]);
    }

    public function test_a_published_post_notifies_in_app_feeds_the_digest_and_starts_one_streak(): void
    {
        $post = $this->makePost('PUBLISHED', ['release_url' => 'https://example.social/@alice/1']);

        $this->emit(Workflows::POST_ROOT_PUBLISHED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);

        $this->assertSame('Your post has been published on Mastodon at https://example.social/@alice/1', Notification::query()->where('organization_id', $this->organization->id)->value('content'));
        $this->assertSame('Your post has been published on Mastodon', NotificationDigestItem::query()->sole()->title);
        $this->assertSame(0, EmailOutbox::query()->count(), 'Published notifications go through the digest.');
        $streak = OrchestratorJob::query()->where('unique_key', 'streak:'.$this->organization->id)->sole();
        $this->assertSame(OrchestratorJob::QUEUED, $streak->status);
        $this->assertSame('next', $this->runner()->runOne($streak->id)['outcome']);
        $this->assertNotNull($this->organization->refresh()->streak_since);

        // A second publish keeps the running streak.
        $this->emit(Workflows::POST_ROOT_PUBLISHED, ['post_id' => $this->makePost('PUBLISHED')->id, 'organization_id' => $this->organization->id]);
        $this->assertSame(1, OrchestratorJob::query()->where('type', 'streak')->count());
    }

    public function test_a_failed_post_and_a_disconnected_channel_email_members_by_preference(): void
    {
        $post = $this->makePost('ERROR', ['last_error' => 'Rejected <script>']);

        $this->emit(Workflows::POST_FAILED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);

        $this->assertSame('An error occurred while posting on mastodon: Rejected <script>', Notification::query()->value('content'));
        $email = EmailOutbox::query()->sole();
        $this->assertSame(['all@example.test', 'Error posting on mastodon for alice<b>@example.social', EmailOutbox::TOP], [$email->to, $email->subject, $email->priority]);
        $this->assertSame('An error occurred while posting on mastodon: Rejected &lt;script&gt;', $email->html);

        EmailOutbox::query()->delete();
        $this->emit(Workflows::CHANNEL_DISCONNECTED, ['social_connection_id' => $this->connection->id, 'organization_id' => $this->organization->id, 'reason' => 'token revoked']);

        $this->assertSame(['all@example.test', 'none@example.test'], EmailOutbox::query()->orderBy('to')->pluck('to')->all(), 'Refresh notices ignore preferences.');
        $this->assertTrue(Notification::query()->where('organization_id', $this->organization->id)->where(
            'content', 'Could not refresh your mastodon channel token revoked. Please go back to the system and connect it again https://app.example.test/launches',
        )->exists());
        $this->assertSame('Could not refresh your mastodon channel', EmailOutbox::query()->value('subject'));
    }

    public function test_failure_kinds_use_the_post_workflow_texts(): void
    {
        $cases = [
            'Refresh channel needed' => ["We couldn't post to mastodon for alice<b>@example.social", "We couldn't post to mastodon for alice<b>@example.social because you need to reconnect it. Please enable it and try again.", ['all@example.test', 'none@example.test']],
            'Channel disabled' => ["We couldn't post to mastodon for alice<b>@example.social", "We couldn't post to mastodon for alice<b>@example.social because it's disabled. Please enable it and try again.", ['all@example.test', 'none@example.test']],
            'Could not confirm the post status. Check the channel before posting it again.' => ["We couldn't confirm your post on Mastodon", "Your post was sent to Mastodon, but we couldn't confirm it was published. Please check your alice<b>@example.social account before posting again to avoid duplicates.", ['all@example.test']],
            'Mastodon did not confirm the post. Check the channel before sending it again.' => ["We couldn't confirm your post on Mastodon", "Your post was sent to Mastodon, but we couldn't confirm it was published. Please check your alice<b>@example.social account before posting again to avoid duplicates.", ['all@example.test']],
        ];
        foreach ($cases as $error => [$subject, $content, $recipients]) {
            Notification::query()->delete();
            EmailOutbox::query()->delete();
            $post = $this->makePost('ERROR', ['last_error' => $error]);

            $this->emit(Workflows::POST_FAILED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);

            $this->assertSame($content, Notification::query()->value('content'), $error);
            $this->assertSame($recipients, EmailOutbox::query()->orderBy('to')->pluck('to')->all(), $error);
            $this->assertSame($subject, EmailOutbox::query()->value('subject'), $error);
        }
    }

    public function test_the_digest_waits_an_hour_then_sends_one_filtered_email_per_member_and_clears_the_batch(): void
    {
        Notifications::inApp($this->organization->id, 'Published on X', 'Post <1>', true, true);
        $this->travel(30)->minutes();
        Notifications::inApp($this->organization->id, 'Reconnect', 'Reconnect X', true, true, Notifications::INFO);
        $this->travel(29)->minutes();

        $this->assertSame(0, app(Digest::class)->run(), 'Nothing is sent before the first item is an hour old.');

        $this->travel(1)->minutes();
        $this->assertSame(1, app(Digest::class)->run());
        $emails = EmailOutbox::query()->orderBy('to')->get();
        $this->assertSame(['all@example.test', 'none@example.test'], $emails->pluck('to')->all());
        $this->assertSame(['[Postiz] Your latest notifications', 'Post &lt;1&gt;<br/>Reconnect X', EmailOutbox::BOTTOM], [$emails[0]->subject, $emails[0]->html, $emails[0]->priority]);
        $this->assertSame(['Reconnect', 'Reconnect X'], [$emails[1]->subject, $emails[1]->html], 'A single item uses its own title.');
        $this->assertSame(0, NotificationDigestItem::query()->count());
        $this->assertSame(0, app(Digest::class)->run());
    }

    public function test_the_streak_ends_a_day_after_the_last_publish_unless_a_newer_post_published(): void
    {
        $first = $this->makePost('PUBLISHED', ['publish_date' => now()]);
        $this->emit(Workflows::POST_ROOT_PUBLISHED, ['post_id' => $first->id, 'organization_id' => $this->organization->id]);
        $streak = OrchestratorJob::query()->where('type', 'streak')->sole();
        $this->assertSame('next', $this->runner()->runOne($streak->id)['outcome']);
        $since = $this->organization->refresh()->streak_since;
        $this->assertTrue($streak->refresh()->available_at->equalTo(now()->addDay()));

        $this->travel(20)->hours();
        $this->makePost('PUBLISHED', ['publish_date' => now()]);
        $this->travel(4)->hours();
        $this->assertSame('next', $this->runner()->runOne($streak->id)['outcome'], 'A newer publish keeps the streak.');
        $this->assertTrue($streak->refresh()->available_at->equalTo(now()->addHours(20)));
        $this->assertSame($since, $this->organization->refresh()->streak_since);
        $this->assertSame(0, EmailOutbox::query()->count());

        $this->travel(20)->hours();
        $this->assertSame('completed', $this->runner()->runOne($streak->id)['outcome']);
        $this->assertNull($this->organization->refresh()->streak_since);
        $email = EmailOutbox::query()->sole();
        $this->assertSame(['all@example.test', 'Streak Ended', EmailOutbox::BOTTOM], [$email->to, $email->subject, $email->priority]);
    }

    public function test_the_sender_claims_each_email_once_retries_with_backoff_and_gives_up(): void
    {
        $bottom = Mailer::send('later@example.test', 'Digest', '<p>later</p>', EmailOutbox::BOTTOM);
        $top = Mailer::send('first@example.test', 'Alert', '<p>now</p>');
        $invalid = Mailer::send('not-an-address', 'Bad', '<p>x</p>');

        $this->assertSame(0, Artisan::call('notifications:send-emails', ['--seconds' => 120]));
        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertSame(['first@example.test', 'later@example.test'], $sent->map(fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress())->all(), 'Top priority goes first.');
        $this->assertSame(EmailOutbox::SENT, $top->refresh()->status);
        $this->assertNotNull($top->sent_at);
        $this->assertSame(EmailOutbox::SENT, $bottom->refresh()->status);
        $this->assertSame(EmailOutbox::FAILED, $invalid->refresh()->status);
        $this->assertNull(app(EmailSender::class)->sendOne($top->id), 'A sent email is never claimed again.');

        // A live lease belongs to another sender.
        $busy = Mailer::send('busy@example.test', 'Busy', '<p>x</p>');
        $busy->update(['status' => EmailOutbox::SENDING, 'lease_id' => (string) Str::uuid(), 'leased_until' => now()->addMinute(), 'attempts' => 1]);
        $this->assertNull(app(EmailSender::class)->sendOne($busy->id));

        config(['notifications.mail_max_attempts' => 2]);
        $flaky = Mailer::send('flaky@example.test', 'Flaky', '<p>x</p>');
        Mail::extend('failing', fn () => new FailingTransport);
        config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
        $this->assertSame('retried', app(EmailSender::class)->sendOne($flaky->id));
        $flaky->refresh();
        $this->assertSame([EmailOutbox::QUEUED, 1, 'SMTP down'], [$flaky->status, $flaky->attempts, $flaky->last_error]);
        $this->assertTrue($flaky->available_at->equalTo(now()->addMinute()));
        $this->assertNull(app(EmailSender::class)->sendOne($flaky->id), 'It waits for the backoff.');
        $this->travel(1)->minutes();
        $this->assertSame('failed', app(EmailSender::class)->sendOne($flaky->id));
        $this->assertSame(EmailOutbox::FAILED, $flaky->refresh()->status);
    }

    public function test_a_failed_comment_reports_the_comment_error_while_the_root_stays_published(): void
    {
        $root = $this->makePost('PUBLISHED', ['release_url' => 'https://example.social/@alice/9']);
        $comment = $this->makePost('ERROR', ['parent_post_id' => $root->id, 'last_error' => 'Reply rejected']);

        $this->emit(Workflows::POST_FAILED, ['post_id' => $root->id, 'organization_id' => $this->organization->id, 'failed_post_id' => $comment->id]);

        $this->assertSame('An error occurred while posting comments on mastodon: Reply rejected', Notification::query()->value('content'));
        $this->assertSame('Error posting comments on mastodon for alice<b>@example.social', EmailOutbox::query()->value('subject'));
    }

    public function test_top_and_bottom_emails_share_the_rate_three_to_two(): void
    {
        foreach (range(1, 6) as $index) {
            Mailer::send("top$index@example.test", 'Alert', '<p>now</p>');
        }
        foreach (range(1, 4) as $index) {
            Mailer::send("bottom$index@example.test", 'Digest', '<p>later</p>', EmailOutbox::BOTTOM);
        }

        app(EmailSender::class)->run(5, 30);

        $sent = app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress())->all();
        $this->assertSame(['top1@example.test', 'top2@example.test', 'top3@example.test', 'bottom1@example.test', 'bottom2@example.test'], $sent);
    }

    private function emit(string $event, array $payload): void
    {
        $event = Workflows::emit($event, $payload);
        $this->assertSame('completed', $this->runner()->runOne($event->id)['outcome']);
        // Other features subscribe to the same events; only this feature's jobs run here.
        $types = array_keys(config('workflows.notifications'));
        foreach (OrchestratorJob::query()->whereIn('type', $types)->where('unique_key', 'like', '%:'.$event->id)->pluck('id') as $id) {
            $this->assertSame('completed', $this->runner()->runOne($id)['outcome']);
        }
    }

    private function makePost(string $state, array $values = []): Post
    {
        return Post::create($values + [
            'organization_id' => $this->organization->id, 'social_connection_id' => $this->connection->id,
            'group_key' => Str::random(20), 'content' => 'Hello', 'state' => $state, 'publish_date' => now(),
        ]);
    }

    private function runner(): Runner
    {
        return app(Runner::class);
    }
}

class FailingTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        throw new RuntimeException('SMTP down');
    }

    public function __toString(): string
    {
        return 'failing';
    }
}
