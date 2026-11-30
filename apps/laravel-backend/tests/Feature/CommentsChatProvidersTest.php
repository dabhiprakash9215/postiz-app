<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class CommentsChatProvidersTest extends TestCase
{
    use DatabaseTransactions;

    private const DISCORD = 'https://discord.com/api/v10/webhooks/100000000000000001/comments-test-is-not-a-discord-token';

    public function test_discord_posts_the_comment_through_the_same_webhook(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            self::DISCORD => Http::response(['id' => '100000000000000001', 'type' => 1, 'guild_id' => '100000000000000002', 'channel_id' => '100000000000000003', 'name' => 'Test Discord']),
            self::DISCORD.'?wait=true' => Http::sequence()
                ->push(['id' => '100000000000000004', 'channel_id' => '100000000000000003'])
                ->push(['id' => '100000000000000005', 'channel_id' => '100000000000000003']),
        ]);
        $owner = $this->account('comments-discord@example.test');
        $state = $this->getJson('/api/integrations/social/discord', $owner)->assertOk()->json('url');
        $channel = $this->postJson('/api/integrations/social-connect/discord', ['state' => $state, 'webhook' => self::DISCORD], $owner)->assertOk()->json('id');
        $child = $this->publishThread($owner, $channel);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => '100000000000000005',
            'release_url' => 'https://discord.com/channels/100000000000000002/100000000000000003/100000000000000005']);
        Http::assertSent(fn (Request $request) => $request->url() === self::DISCORD.'?wait=true' && $request['content'] === 'Reply');
    }

    public function test_slack_threads_the_comment_under_the_root_message(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://slack.com/api/conversations.info?*' => Http::response(['ok' => true, 'channel' => ['id' => 'C123456', 'name' => 'updates', 'is_member' => true]]),
            'https://slack.com/api/chat.postMessage' => Http::sequence()
                ->push(['ok' => true, 'ts' => '1700000000.000100'])
                ->push(['ok' => true, 'ts' => '1700000000.000200']),
        ]);
        $owner = $this->account('comments-slack@example.test');
        $state = $this->getJson('/api/integrations/social/slack', $owner)->assertOk()->json('url');
        $channel = $this->postJson('/api/integrations/social-connect/slack', [
            'state' => $state, 'channel' => 'C123456', 'token' => 'xoxb-test-example-slack-token',
        ], $owner)->assertOk()->json('id');
        $child = $this->publishThread($owner, $channel);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => '1700000000.000200']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://slack.com/api/chat.postMessage'
            && $request['text'] === 'Reply' && $request['thread_ts'] === '1700000000.000100');
        Http::assertNotSent(fn (Request $request) => $request->url() === 'https://slack.com/api/chat.postMessage'
            && $request['text'] === 'Root' && isset($request['thread_ts']));
    }

    public function test_kick_replies_to_the_root_chat_message(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.kick_client_id' => 'kick-app', 'postiz.kick_secret' => 'secret']);
        $api = 'https://api.kick.com/public/v1/';
        $root = 'e01cb59c-c88e-4fb5-ba36-0158c6eacecb';
        $reply = 'f01cb59c-c88e-4fb5-ba36-0158c6eacecc';
        Http::preventStrayRequests();
        Http::fake([
            'https://id.kick.com/oauth/token' => Http::response(['access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
            $api.'channels' => Http::response(['data' => [['broadcaster_user_id' => 987, 'slug' => 'fixture-kick']]]),
            $api.'chat' => Http::sequence()
                ->push(['data' => ['is_sent' => true, 'message_id' => $root]])
                ->push(['data' => ['is_sent' => true, 'message_id' => $reply]]),
        ]);
        $owner = $this->account('comments-kick@example.test');
        $channel = $this->oauthConnect($owner, 'kick');
        $child = $this->publishThread($owner, $channel);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => $reply]);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'chat' && $request['content'] === 'Reply'
            && $request['reply_to_message_id'] === $root && $request['broadcaster_user_id'] === 987);
        Http::assertNotSent(fn (Request $request) => $request->url() === $api.'chat' && $request['content'] === 'Root' && isset($request['reply_to_message_id']));
    }

    public function test_twitch_replies_to_the_root_chat_message(): void
    {
        $api = $this->fakeTwitch();
        Http::fake([$api.'chat/messages' => Http::sequence()
            ->push(['data' => [['is_sent' => true, 'message_id' => 'chat-root']]])
            ->push(['data' => [['is_sent' => true, 'message_id' => 'chat-reply']]])]);
        $owner = $this->account('comments-twitch@example.test');
        $channel = $this->oauthConnect($owner, 'twitch');
        $child = $this->publishThread($owner, $channel);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => 'chat-reply']);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'chat/messages' && $request['message'] === 'Reply'
            && $request['reply_parent_message_id'] === 'chat-root');
    }

    public function test_twitch_announcement_comments_are_sent_without_a_reply_parent(): void
    {
        $api = $this->fakeTwitch();
        Http::fake([$api.'chat/announcements?*' => Http::response('', 204)]);
        $owner = $this->account('comments-twitch-announcement@example.test');
        $channel = $this->oauthConnect($owner, 'twitch');
        $this->publishThread($owner, $channel, ['messageType' => 'announcement']);
        $this->assertCount(2, Http::recorded(fn (Request $request) => str_starts_with($request->url(), $api.'chat/announcements')));
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), $api.'chat/announcements') && $request['message'] === 'Reply'
            && ! isset($request['reply_parent_message_id']));
        Http::assertNotSent(fn (Request $request) => $request->url() === $api.'chat/messages');
    }

    public function test_whop_replies_to_the_root_forum_post(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.whop_client_id' => 'app_id', 'postiz.whop_client_secret' => 'app_secret']);
        $api = 'https://api.whop.com/api/v1/';
        Http::preventStrayRequests();
        Http::fake([
            'https://api.whop.com/oauth/token' => Http::response(['access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
            'https://api.whop.com/oauth/userinfo' => Http::response(['sub' => 'user_fixture', 'name' => 'Whop owner']),
            $api.'forums?account_id=biz_one&first=50' => Http::response(['data' => [['id' => 'forum_one', 'experience' => ['id' => 'exp_one', 'name' => 'Main forum']]]]),
            $api.'forum_posts' => Http::sequence()->push(['id' => 'post_root'], 201)->push(['id' => 'post_reply'], 201),
        ]);
        $owner = $this->account('comments-whop@example.test');
        $channel = $this->oauthConnect($owner, 'whop');
        $child = $this->publishThread($owner, $channel, ['company' => 'biz_one', 'experience' => 'exp_one', 'title' => 'Forum update']);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => 'post_reply', 'release_url' => 'https://whop.com/experiences/exp_one/post_root']);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'forum_posts' && $request['content'] === 'Reply'
            && $request['parent_id'] === 'post_root' && $request['experience_id'] === 'exp_one' && ! isset($request['title']));
        Http::assertSent(fn (Request $request) => $request->url() === $api.'forum_posts' && $request['content'] === 'Root'
            && $request['title'] === 'Forum update' && ! isset($request['parent_id']));
    }

    public function test_skool_comments_on_the_root_post(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api2.skool.com/self' => Http::response(['id' => 'user-one', 'name' => 'Skool owner']),
            'https://api2.skool.com/groups/group-one/posts' => Http::response(['post' => ['id' => 'skool-root', 'name' => 'root-slug']]),
            'https://api2.skool.com/posts?follow=true' => Http::response(['id' => 'skool-reply', 'name' => 'reply-slug']),
        ]);
        $owner = $this->account('comments-skool@example.test');
        $state = $this->getJson('/api/integrations/social/skool', $owner)->assertOk()->json('url');
        $channel = $this->postJson('/api/integrations/social-connect/skool', [
            'state' => $state, 'auth_token' => 'fixture-auth-token', 'client_id' => 'fixture-client',
        ], $owner)->assertOk()->json('id');
        $child = $this->publishThread($owner, $channel, ['group' => 'group-one', 'title' => 'Group update']);
        $this->assertDatabaseHas('posts', ['id' => $child, 'release_id' => 'skool-reply', 'release_url' => 'https://www.skool.com/group-one/reply-slug']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api2.skool.com/posts?follow=true'
            && $request['post_type'] === 'comment' && $request['group_id'] === 'group-one' && $request['root_id'] === 'skool-root'
            && $request['parent_id'] === 'skool-root' && $request['metadata']['content'] === 'Reply'
            && $request->hasHeader('Cookie', 'auth_token=fixture-auth-token; client_id=fixture-client'));
    }

    private function publishThread(array $owner, string $channel, array $settings = []): string
    {
        $this->freezeSecond();
        $payload = ['type' => 'schedule', 'date' => now()->addMinute()->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => 'Root'], ['content' => 'Reply', 'delay' => 5]],
        ] + ($settings !== [] ? ['settings' => $settings] : [])]];
        $root = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(2)->minutes();
        $worker = app(ScheduledPublishing::class);
        $this->assertSame('published', $worker->run($root));
        $child = Post::where('parent_post_id', $root)->firstOrFail();
        $this->assertSame('Reply', $child->content);
        $job = ScheduledPublishJob::query()->findOrFail($child->id);
        $this->assertTrue($job->available_at->equalTo(now()->addMinutes(5)));
        $this->travel(6)->minutes();
        $this->assertSame('published', $worker->run($child->id));
        $this->assertDatabaseHas('posts', ['id' => $child->id, 'state' => 'PUBLISHED']);

        return $child->id;
    }

    private function fakeTwitch(): string
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.twitch_client_id' => 'twitch-app', 'postiz.twitch_client_secret' => 'secret']);
        Http::preventStrayRequests();
        Http::fake([
            'https://id.twitch.tv/oauth2/token' => Http::response(['access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
            'https://id.twitch.tv/oauth2/validate' => Http::response([
                'client_id' => 'twitch-app', 'user_id' => '1234', 'login' => 'channel_one', 'scopes' => ['user:write:chat', 'moderator:manage:announcements'],
            ]),
        ]);

        return 'https://api.twitch.tv/helix/';
    }

    private function oauthConnect(array $owner, string $provider): string
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        return $this->postJson('/api/integrations/social-connect/'.$provider, ['state' => $params['state'], 'code' => 'fixture-code'], $owner)
            ->assertOk()->json('id');
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Comment checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }
}
