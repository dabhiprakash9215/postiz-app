<?php

namespace Tests\Feature;

use App\Models\EmailOutbox;
use App\Models\GoogleWorkspaceAccount;
use App\Models\Notification;
use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\User;
use App\Orchestration\Workflows;
use App\Orchestrator\Engine\Runner;
use App\Orchestrator\Google\SyncSheet;
use App\Orchestrator\Notifications\PublishReminder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GoogleWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private Organization $organization;

    private SocialConnection $connection;

    private GoogleWorkspaceAccount $account;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config([
            'mail.default' => 'array', 'postiz.frontend_url' => 'https://app.example.test', 'postiz.publish_reminder_minutes' => 15,
            'postiz.google_client_id' => 'client', 'postiz.google_client_secret' => 'secret',
        ]);
        $this->organization = Organization::create(['name' => 'Google']);
        $user = User::create(['email' => 'owner@example.test', 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $this->organization->memberships()->create(['user_id' => $user->id])->forceFill(['role' => 'ADMIN'])->save();
        // A plain member: never sees, nor is emailed about, the admin's Google account.
        $this->member = User::create(['email' => 'member@example.test', 'provider_name' => 'LOCAL', 'timezone' => 0]);
        $this->organization->memberships()->create(['user_id' => $this->member->id]);
        $this->connection = SocialConnection::create([
            'organization_id' => $this->organization->id, 'provider' => 'mastodon', 'account_id' => '1', 'handle' => 'alice@example.social',
        ]);
        $this->account = new GoogleWorkspaceAccount([
            'organization_id' => $this->organization->id, 'user_id' => $user->id, 'email' => 'owner@gmail.test',
            'token_expires_at' => now()->addHour(), 'spreadsheet_id' => 'sheet-1',
        ]);
        $this->account->setRawTokens('google-token', 'google-refresh');
        $this->account->save();
    }

    public function test_a_scheduled_post_is_reminded_fifteen_minutes_before_it_publishes(): void
    {
        Http::fake();
        $post = $this->makePost('QUEUE', now()->addHour());

        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();

        $reminder = OrchestratorJob::query()->where('type', PublishReminder::TYPE)->sole();
        $this->assertTrue($reminder->available_at->equalTo(now()->addMinutes(45)));
        $this->assertSame(0, EmailOutbox::query()->count());

        $this->travel(45)->minutes();
        $this->drain();

        // Only the admin who connected the calendar is reminded, by email; nothing org-wide.
        $email = EmailOutbox::query()->sole();
        $this->assertSame('owner@example.test', $email->to);
        $this->assertStringContainsString('will be published in 15 minutes', $email->subject);
        $this->assertSame(0, Notification::query()->where('organization_id', $this->organization->id)->count());
    }

    public function test_there_is_no_reminder_without_a_connected_google_calendar(): void
    {
        Http::fake();
        $this->account->update(['calendar_enabled' => false]);
        $post = $this->makePost('QUEUE', now()->addHour());

        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();

        $this->assertSame(0, OrchestratorJob::query()->where('type', PublishReminder::TYPE)->count());
    }

    public function test_a_queued_reminder_is_skipped_once_the_calendar_is_disconnected(): void
    {
        Http::fake();
        $post = $this->makePost('QUEUE', now()->addHour());
        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();

        $this->account->delete();
        $this->travel(45)->minutes();
        $this->drain();

        $this->assertSame(0, Notification::query()->where('organization_id', $this->organization->id)->count());
        $this->assertSame(0, EmailOutbox::query()->count());
    }

    public function test_another_members_post_never_reaches_the_owners_calendar_sheet_or_inbox(): void
    {
        Http::fake([
            'www.googleapis.com/calendar/*' => Http::response(['id' => 'x']),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);
        $own = $this->makePost('QUEUE', now()->addDays(2), 'Mine');
        $theirs = $this->makePost('QUEUE', now()->addHour(), 'Not mine', $this->member->id);
        $unowned = $this->makePost('QUEUE', now()->addHour(), 'Public API', null);
        $unowned->forceFill(['created_by_user_id' => null])->save();
        foreach ([$own, $theirs, $unowned] as $post) {
            Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id, 'user_id' => $post->created_by_user_id]);
        }
        $this->drain();
        $this->travel(45)->minutes();
        $this->drain();

        $calendar = Http::recorded(fn (Request $request) => str_contains($request->url(), '/calendar/'));
        $this->assertCount(1, $calendar);
        $this->assertStringEndsWith('/events/p'.str_replace('-', '', $own->id), $calendar->first()[0]->url());

        [$write] = Http::recorded(fn (Request $request) => $request->method() === 'PUT' && str_contains($request->url(), 'sheets.googleapis.com'))->first();
        $this->assertCount(2, $write['values'], 'The header and the owner\'s one post.');
        $this->assertSame($own->id, $write['values'][1][0]);

        $this->assertSame(0, EmailOutbox::query()->count(), 'Only the author is reminded, and the member has no calendar.');
    }

    public function test_a_plain_user_who_connected_a_calendar_gets_their_own_reminder(): void
    {
        Http::fake();
        OrganizationMembership::query()->where('organization_id', $this->organization->id)
            ->where('user_id', $this->account->user_id)->update(['role' => 'USER']);
        $post = $this->makePost('QUEUE', now()->addHour());

        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();
        $this->travel(45)->minutes();
        $this->drain();

        $this->assertSame('owner@example.test', EmailOutbox::query()->sole()->to);
    }

    public function test_an_account_whose_owner_was_disabled_stops_syncing_and_reminding(): void
    {
        Http::fake();
        OrganizationMembership::query()->where('organization_id', $this->organization->id)
            ->where('user_id', $this->account->user_id)->update(['disabled' => true]);
        $post = $this->makePost('QUEUE', now()->addHour());

        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();
        $this->travel(45)->minutes();
        $this->drain();

        Http::assertNothingSent();
        $this->assertSame(0, OrchestratorJob::query()->where('type', PublishReminder::TYPE)->count());
        $this->assertSame(0, EmailOutbox::query()->count());
    }

    public function test_a_rescheduled_post_is_reminded_once_at_the_new_time(): void
    {
        Http::fake();
        $post = $this->makePost('QUEUE', now()->addHour());
        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        // Saving the same schedule again does not add a second reminder.
        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();
        $this->assertSame(1, OrchestratorJob::query()->where('type', PublishReminder::TYPE)->count());

        $post->update(['publish_date' => now()->addHours(2)]);
        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();

        $this->travel(45)->minutes();
        $this->drain();
        $this->assertSame(0, EmailOutbox::query()->count(), 'The stale reminder is skipped.');

        $this->travel(60)->minutes();
        $this->drain();
        $this->assertSame(1, EmailOutbox::query()->count());
    }

    public function test_a_scheduled_post_becomes_a_calendar_event_with_a_fifteen_minute_reminder_and_is_removed_when_deleted(): void
    {
        Http::fake([
            'www.googleapis.com/calendar/*' => Http::response(['id' => 'x']),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);
        $post = $this->makePost('QUEUE', now()->addDay());
        $eventId = 'p'.str_replace('-', '', $post->id);

        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && $request->url() === 'https://www.googleapis.com/calendar/v3/calendars/primary/events/'.$eventId
            && $request['id'] === $eventId
            && $request['reminders'] === ['useDefault' => false, 'overrides' => [['method' => 'popup', 'minutes' => 15], ['method' => 'email', 'minutes' => 15]]]
            && $request['start']['dateTime'] === $post->publish_date->copy()->utc()->toRfc3339String()
            && $request->hasHeader('Authorization', 'Bearer google-token'));

        $post->delete();
        // Like PostController::deleteDraft, the event names the deleted post's author.
        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id, 'user_id' => $this->account->user_id]);
        $this->drain();

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request->url() === 'https://www.googleapis.com/calendar/v3/calendars/primary/events/'.$eventId);
    }

    public function test_a_calendar_error_is_recorded_on_the_account_without_failing_the_job(): void
    {
        Http::fake([
            'www.googleapis.com/calendar/*' => Http::response(['error' => ['message' => 'Insufficient Permission']], 403),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);
        $post = $this->makePost('QUEUE', now()->addDay());

        Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        $this->drain();

        $this->assertStringContainsString('Insufficient Permission', $this->account->refresh()->last_error);
        $this->assertSame(0, OrchestratorJob::query()->where('status', OrchestratorJob::FAILED)->count());
    }

    public function test_the_spreadsheet_is_rewritten_once_for_a_burst_of_changes_as_raw_values(): void
    {
        Http::fake([
            'www.googleapis.com/calendar/*' => Http::response(['id' => 'x']),
            'sheets.googleapis.com/*' => Http::response([]),
        ]);
        $first = $this->makePost('QUEUE', now()->addDay(), '=HYPERLINK("https://evil.test")');
        $second = $this->makePost('QUEUE', now()->addDays(2));
        foreach ([$first, $second] as $post) {
            Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $this->organization->id]);
        }
        $this->drain();
        $this->assertSame(1, OrchestratorJob::query()->where('type', SyncSheet::TYPE)->count());

        $this->travel(31)->seconds();
        $this->drain();

        $writes = Http::recorded(fn (Request $request) => $request->method() === 'PUT' && str_contains($request->url(), 'sheets.googleapis.com'));
        $this->assertCount(1, $writes);
        [$write] = $writes->first();
        $this->assertStringContainsString('valueInputOption=RAW', $write->url());
        $this->assertSame('Post ID', $write['values'][0][0]);
        $this->assertCount(3, $write['values']);
        $this->assertSame('=HYPERLINK("https://evil.test")', $write['values'][2][6]);
        $this->assertNotNull($this->account->refresh()->last_synced_at);
    }

    private function drain(): void
    {
        for ($i = 0; $i < 10 && OrchestratorJob::query()->due()->exists(); $i++) {
            app(Runner::class)->run(50, 10);
        }
    }

    /** A root post, written by the Google account's owner unless another author is given. */
    private function makePost(string $state, $date, string $content = 'Hello', ?string $author = null): Post
    {
        return Post::create([
            'organization_id' => $this->organization->id, 'social_connection_id' => $this->connection->id,
            'created_by_user_id' => $author ?? $this->account->user_id,
            'group_key' => Str::random(20), 'content' => $content, 'state' => $state, 'publish_date' => $date,
        ]);
    }
}
