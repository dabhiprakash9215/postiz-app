<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class LemmyMoltbookPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_lemmy_scopes_credentials_to_an_approved_instance_and_schedules_a_community_post(): void
    {
        $this->freezeSecond();
        $origin = 'https://lemmy.example.test';
        config(['postiz.lemmy_instance_urls' => $origin]);
        Http::preventStrayRequests();
        Http::fake([
            $origin.'/api/v3/user/login' => Http::response(['jwt' => 'original.jwt.token']),
            $origin.'/api/v3/site' => Http::response(['my_user' => ['local_user_view' => ['person' => ['id' => 123, 'name' => 'member']]]]),
            $origin.'/api/v3/community?*' => Http::response(['community_view' => ['community' => ['id' => 456]]]),
            $origin.'/api/v3/post' => Http::response(['post_view' => ['post' => ['id' => 789]]]),
        ]);
        $owner = $this->account('lemmy@example.test');
        $credentials = ['identifier' => 'member@example.test', 'password' => 'sample-instance-password', 'totp' => '123456'];
        $this->connect($owner, 'lemmy', $credentials + ['service' => 'https://other.example.test'])->assertUnprocessable();
        Http::assertNothingSent();
        $channel = $this->connect($owner, 'lemmy', $credentials + ['service' => $origin.'/'])->assertOk()->json('id');
        $connection = SocialConnection::findOrFail($channel);
        $this->assertSame('member@lemmy.example.test', $connection->handle);
        $this->assertSame('original.jwt.token', $connection->access_token);
        $this->assertNotSame('original.jwt.token', $connection->getRawOriginal('access_token'));
        $this->assertNull($connection->app_password);
        Http::assertSent(fn (Request $request) => $request->url() === $origin.'/api/v3/user/login'
            && $request['username_or_email'] === 'member@example.test' && $request['totp_2fa_token'] === '123456');
        $this->getJson('/api/integrations/'.$channel, $owner)->assertOk()->assertJsonPath('allowsAttachments', false);

        $payload = $this->postPayload($channel, 'schedule', ['title' => 'Community update', 'community' => '!news@remote.example.test', 'link' => 'https://example.test/news']);
        $post = $this->postJson('/api/posts', $payload + ['date' => now()->addMinute()->toISOString()], $owner)
            ->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(2)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => '789', 'release_url' => $origin.'/post/789']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), $origin.'/api/v3/community?')
            && $request['name'] === 'news@remote.example.test' && $request->hasHeader('Authorization', 'Bearer original.jwt.token'));
        Http::assertSent(fn (Request $request) => $request->url() === $origin.'/api/v3/post' && $request['community_id'] === 456
            && $request['name'] === 'Community update' && $request['body'] === '**A post**' && $request['url'] === 'https://example.test/news');
    }

    public function test_moltbook_verifies_claim_status_and_does_not_publish_or_replay_a_challenged_post(): void
    {
        $api = 'https://www.moltbook.com/api/v1/';
        $id = '910c0941-7a4d-42ad-96a7-c43190b36149';
        Http::preventStrayRequests();
        Http::fake([
            $api.'agents/status' => Http::sequence()->push(['status' => 'pending_claim'])->push(['status' => 'claimed']),
            $api.'agents/me' => Http::response(['success' => true, 'agent' => ['id' => $id, 'name' => 'agent_fixture']]),
            $api.'posts' => Http::sequence()
                ->push(['success' => true, 'post' => ['id' => $id]], 201)
                ->push(['success' => true, 'post' => ['id' => $id, 'verification_status' => 'pending',
                    'verification' => ['verification_code' => 'challenge-fixture']]], 201),
        ]);
        $owner = $this->account('moltbook@example.test');
        $credentials = ['apiKey' => 'moltbook_fixture'];
        $this->connect($owner, 'moltbook', $credentials)->assertUnprocessable();
        $channel = $this->connect($owner, 'moltbook', $credentials)->assertOk()->json('id');
        $connection = SocialConnection::findOrFail($channel);
        $this->assertNotSame($credentials['apiKey'], $connection->getRawOriginal('access_token'));
        $payload = $this->postPayload($channel, 'now', ['title' => 'A community post', 'submolt' => 'builders']);
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseURL', 'https://www.moltbook.com/post/'.$id);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'posts'
            && $request->hasHeader('Authorization', 'Bearer moltbook_fixture') && $request['submolt_name'] === 'builders'
            && $request['content'] === '**A post**' && $request['title'] === 'A community post');

        $payload['posts'][0]['group'] = 'needs-verification';
        $result = $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Moltbook requires verification before this post can go live. Check the agent on Moltbook.');
        $post = Post::findOrFail($result->json('id'));
        $this->assertSame('ERROR', $post->state);
        $this->assertNull($post->release_id);
        $this->assertNotNull($post->provider_write_started_at);
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === $api.'posts'));
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function connect(array $owner, string $provider, array $credentials): \Illuminate\Testing\TestResponse
    {
        $state = $this->getJson('/api/integrations/social/'.$provider, $owner)
            ->assertOk()->assertJsonPath('directConnect', true)->json('url');

        return $this->postJson('/api/integrations/social-connect/'.$provider, $credentials + ['state' => $state], $owner);
    }

    private function postPayload(string $channel, string $type, array $settings): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => $settings, 'value' => [['content' => '<p><strong>A post</strong></p>']],
        ]]];
    }
}
