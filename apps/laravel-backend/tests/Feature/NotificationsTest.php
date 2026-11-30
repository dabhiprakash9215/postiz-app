<?php

namespace Tests\Feature;

use App\Models\EmailOutbox;
use App\Models\Notification;
use App\Models\NotificationDigestItem;
use App\Models\Organization;
use App\Models\User;
use App\Orchestration\Mailer;
use App\Orchestration\Notifications;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

class NotificationsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_emails_follow_each_members_preferences_and_info_always_goes_out(): void
    {
        [$organization] = $this->team();

        Notifications::inApp($organization->id, 'Failed <b>', 'Error on x: <script>alert(1)</script>', true, false, Notifications::FAIL);
        $this->assertSame(['fails@example.test'], EmailOutbox::query()->pluck('to')->all());
        $email = EmailOutbox::query()->firstOrFail();
        $this->assertSame(['Failed <b>', EmailOutbox::TOP, EmailOutbox::QUEUED], [$email->subject, $email->priority, $email->status]);
        $this->assertSame('Error on x: &lt;script&gt;alert(1)&lt;/script&gt;', $email->html);
        $this->assertSame('Error on x: <script>alert(1)</script>', Notification::query()->value('content'), 'In-app text stays plain.');

        EmailOutbox::query()->delete();
        Notifications::inApp($organization->id, 'Published', 'Published on X', true, false, Notifications::SUCCESS);
        $this->assertSame(['successes@example.test'], EmailOutbox::query()->pluck('to')->all());

        EmailOutbox::query()->delete();
        Notifications::inApp($organization->id, 'Reconnect', 'Reconnect X', true, false, Notifications::INFO);
        $this->assertEqualsCanonicalizing(['fails@example.test', 'successes@example.test'], EmailOutbox::query()->pluck('to')->all());
    }

    public function test_digest_notifications_queue_an_item_instead_of_emails_and_no_email_flag_sends_nothing(): void
    {
        [$organization] = $this->team();

        Notifications::inApp($organization->id, 'Quiet', 'Only in the app');
        Notifications::inApp($organization->id, 'Your post has been published on X', 'Published at https://x.test/1', true, true);

        $this->assertSame(2, Notification::query()->where('organization_id', $organization->id)->count());
        $this->assertSame(0, EmailOutbox::query()->count());
        $item = NotificationDigestItem::query()->sole();
        $this->assertSame(['Your post has been published on X', 'Published at https://x.test/1', 'success'], [$item->title, $item->message, $item->type]);
    }

    public function test_the_bell_counts_unread_notifications_and_opening_the_list_marks_them_read(): void
    {
        $response = $this->register('bell@example.test', 'Bell Workspace');
        $headers = ['auth' => $response->getCookie('auth', false)->getValue()];
        $organizationId = $response->getCookie('showorg', false)->getValue();
        $other = Organization::create(['name' => 'Other']);
        $user = User::query()->where('email', 'bell@example.test')->firstOrFail();
        DB::table('users')->where('id', $user->id)->update(['last_read_notifications' => now()->subHour()]);

        $this->travel(-2)->hours();
        Notifications::inApp($organizationId, 'Old', 'Already read');
        $this->travel(2)->hours();
        Notifications::inApp($organizationId, 'New', 'Fresh one');
        Notifications::inApp($other->id, 'Other', 'Not for this organization');

        $this->getJson('/api/notifications', $headers)->assertOk()->assertExactJson(['total' => 1]);
        $this->getJson('/api/notifications/list', $headers)->assertOk()
            ->assertJsonPath('lastReadNotifications', now()->subHour()->toISOString())
            ->assertJsonCount(2, 'notifications')
            ->assertJsonPath('notifications.0.content', 'Fresh one')
            ->assertJsonPath('notifications.1.content', 'Already read');

        $this->travel(1)->second();
        $this->getJson('/api/notifications', $headers)->assertOk()->assertExactJson(['total' => 0]);
    }

    public function test_email_preferences_are_read_and_updated(): void
    {
        $response = $this->register('prefs@example.test', 'Prefs Workspace');
        $headers = ['auth' => $response->getCookie('auth', false)->getValue()];

        $this->getJson('/api/user/email-notifications', $headers)->assertOk()
            ->assertExactJson(['sendSuccessEmails' => true, 'sendFailureEmails' => true, 'sendStreakEmails' => true]);
        $this->postJson('/api/user/email-notifications', ['sendSuccessEmails' => false, 'sendFailureEmails' => true, 'sendStreakEmails' => false], $headers)->assertOk();
        $this->getJson('/api/user/email-notifications', $headers)->assertOk()
            ->assertExactJson(['sendSuccessEmails' => false, 'sendFailureEmails' => true, 'sendStreakEmails' => false]);
        $this->postJson('/api/user/email-notifications', ['sendSuccessEmails' => 'maybe'], $headers)->assertUnprocessable();
    }

    public function test_delivery_wraps_the_body_in_the_layout_and_escapes_the_subject(): void
    {
        config(['mail.default' => 'array', 'mail.from.name' => 'Postiz', 'postiz.frontend_url' => 'https://app.example.test']);
        $email = Mailer::send('someone@example.test', 'Hi <img src=x>', '<p>Body</p>', EmailOutbox::BOTTOM, 'reply@example.test');
        $this->assertNull(Mailer::send('', 'No recipient', '<p>x</p>'));

        Mailer::deliver($email);

        $sent = app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('Hi <img src=x>', $sent->getSubject());
        $this->assertSame('reply@example.test', $sent->getReplyTo()[0]->getAddress());
        $this->assertSame('<https://app.example.test/settings>', $sent->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertStringContainsString('Hi &lt;img src=x&gt;', $sent->getHtmlBody());
        $this->assertStringContainsString('<p>Body</p>', $sent->getHtmlBody());
    }

    /** @return array{0: Organization} an organization with one member per preference */
    private function team(): array
    {
        $organization = Organization::create(['name' => 'Team']);
        foreach (['fails' => [false, true], 'successes' => [true, false]] as $name => [$success, $failure]) {
            $user = User::create(['email' => "$name@example.test", 'provider_name' => 'LOCAL', 'timezone' => 0]);
            $user->forceFill(['send_success_emails' => $success, 'send_failure_emails' => $failure])->save();
            $organization->memberships()->create(['user_id' => $user->id]);
        }
        $disabled = User::create(['email' => 'disabled@example.test', 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $organization->memberships()->create(['user_id' => $disabled->id])->forceFill(['disabled' => true])->save();

        return [$organization];
    }

    private function register(string $email, string $company): TestResponse
    {
        return $this->postJson('/api/auth/register', ['email' => $email, 'company' => $company, 'password' => 'Example password', 'provider' => 'LOCAL']);
    }
}
