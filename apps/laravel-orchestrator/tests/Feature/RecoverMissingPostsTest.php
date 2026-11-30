<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Orchestrator\Publishing\RecoverMissingPosts;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

class RecoverMissingPostsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_hourly_sweep_requeues_only_unclaimed_recent_scheduled_roots(): void
    {
        $this->freezeSecond();
        $organization = Organization::create(['name' => 'Missing posts']);
        $channel = $this->channel($organization);
        $missing = $this->scheduledPost($channel, now()->subHour());
        $live = $this->scheduledPost($channel, now()->subHour());
        ScheduledPublishJob::query()->create(['post_id' => $live->id, 'status' => ScheduledPublishJob::QUEUED, 'available_at' => now()->addMinute()]);
        $attempted = $this->scheduledPost($channel, now()->subHour(), ['record_key' => 'abcdefghijklm']);
        $old = $this->scheduledPost($channel, now()->subDays(3));
        $future = $this->scheduledPost($channel, now()->addHour());
        $draft = $this->scheduledPost($channel, now()->subHour(), ['state' => 'DRAFT']);
        $comment = $this->scheduledPost($channel, now()->subHour(), ['parent_post_id' => $missing->id]);
        $refresh = $this->scheduledPost($this->channel($organization, ['refresh_needed' => true]), now()->subHour());
        $disabled = $this->scheduledPost($this->channel($organization, ['disabled' => true]), now()->subHour());

        $this->assertSame([$missing->id], app(RecoverMissingPosts::class)->run());
        $job = ScheduledPublishJob::query()->findOrFail($missing->id);
        $this->assertSame(ScheduledPublishJob::QUEUED, $job->status);
        $this->assertTrue($job->available_at->equalTo(now()));
        foreach ([$attempted, $old, $future, $draft, $comment, $refresh, $disabled] as $post) {
            $this->assertDatabaseMissing('scheduled_publish_jobs', ['post_id' => $post->id]);
        }
        $this->assertTrue(ScheduledPublishJob::query()->findOrFail($live->id)->available_at->equalTo(now()->addMinute()));

        Artisan::call('publishing:recover-missing');
        $this->assertSame('{"queued":0}', trim(Artisan::output()));
    }

    private function channel(Organization $organization, array $attributes = []): SocialConnection
    {
        return SocialConnection::query()->create($attributes + [
            'organization_id' => $organization->id, 'provider' => 'telegram', 'account_id' => (string) Str::uuid(),
            'handle' => 'Missing', 'access_token' => '123456:missing-posts-token-abcdefgh', 'credential_version' => (string) Str::uuid(),
        ]);
    }

    private function scheduledPost(SocialConnection $channel, $date, array $attributes = []): Post
    {
        return Post::query()->create($attributes + [
            'organization_id' => $channel->organization_id, 'social_connection_id' => $channel->id, 'group_key' => (string) Str::uuid(),
            'content' => 'Scheduled', 'state' => 'QUEUE', 'publish_date' => $date,
        ]);
    }
}
