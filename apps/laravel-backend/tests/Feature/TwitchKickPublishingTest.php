<?php

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

class TwitchKickPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_twitch_sends_chat_and_announcements_and_disables_a_revoked_session(): void
    {
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.twitch_client_id' => 'twitch-app', 'postiz.twitch_client_secret' => 'secret',
        ]);
        $identity = 'https://id.twitch.tv/oauth2/';
        $api = 'https://api.twitch.tv/helix/';
        $profile = [
            'client_id' => 'twitch-app', 'user_id' => '1234', 'login' => 'channel_one',
            'scopes' => ['user:write:chat', 'moderator:manage:announcements'],
        ];
        Http::preventStrayRequests();
        Http::fake([
            $identity.'token' => Http::response(['access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600]),
            $identity.'validate' => Http::sequence()->push($profile)->push($profile)->push($profile)->push($profile)->push($profile)->push([], 401),
            $api.'chat/messages' => Http::sequence()->push(['data' => [['is_sent' => true, 'message_id' => 'chat-one']]])
                ->push(['data' => [['is_sent' => false, 'message_id' => '', 'drop_reason' => ['code' => 'automod_held']]]]),
            $api.'chat/announcements?*' => Http::response('', 204),
        ]);
        $owner = $this->account('twitch@example.test');
        $params = $this->authorize($owner, 'twitch');
        $this->assertSame('user:write:chat moderator:manage:announcements', $params['scope']);
        $channel = $this->connect($owner, 'twitch', $params);
        $this->getJson('/api/integrations/'.$channel, $owner)->assertOk()->assertJsonPath('allowsAttachments', false);
        $payload = $this->payload($channel, 'now');
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseId', 'chat-one');
        $payload['posts'][0]['settings'] = ['messageType' => 'announcement', 'announcementColor' => 'purple'];
        $post = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseURL', 'https://www.twitch.tv/channel_one')->json('0');
        $this->assertSame('announcement:'.$post['id'], $post['releaseId']);
        unset($payload['posts'][0]['settings']);
        $payload['posts'][0]['group'] = 'automod-held';
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Twitch AutoMod is holding this message for review. Check the channel before sending it again.');
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Check Twitch for this post before sending it again.');
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === $api.'chat/messages'));
        Http::assertSent(fn (Request $request) => $request->url() === $api.'chat/messages' && $request['sender_id'] === '1234'
            && $request['broadcaster_id'] === '1234' && $request->hasHeader('Client-Id', 'twitch-app'));
        Http::assertSent(fn (Request $request) => $request->url() === $api.'chat/announcements?broadcaster_id=1234&moderator_id=1234'
            && $request['color'] === 'purple' && $request['message'] === 'Channel update');
        $this->assertSame(0, Artisan::call('postiz:twitch-validate'));
        $this->assertFalse(SocialConnection::findOrFail($channel)->canPublish());
        $this->assertNull(SocialConnection::findOrFail($channel)->refresh_token);
    }

    public function test_kick_uses_pkce_and_refreshes_authorization_for_scheduled_chat(): void
    {
        $this->freezeSecond();
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.kick_client_id' => 'kick-app', 'postiz.kick_secret' => 'secret',
        ]);
        $api = 'https://api.kick.com/public/v1/';
        $token = 'https://id.kick.com/oauth/token';
        $id = 'e01cb59c-c88e-4fb5-ba36-0158c6eacecb';
        Http::preventStrayRequests();
        Http::fake([
            $token => Http::sequence()->push(['access_token' => 'original', 'refresh_token' => 'refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'renewed', 'refresh_token' => 'rotated', 'expires_in' => 3600]),
            $api.'channels' => Http::response(['data' => [['broadcaster_user_id' => 987, 'slug' => 'fixture-kick']]]),
            $api.'chat' => Http::response(['data' => ['is_sent' => true, 'message_id' => $id]]),
        ]);
        $owner = $this->account('kick@example.test');
        $params = $this->authorize($owner, 'kick');
        $this->assertSame('S256', $params['code_challenge_method']);
        $channel = $this->connect($owner, 'kick', $params);
        Http::assertSent(fn (Request $request) => $request->url() === $token && $request['grant_type'] === 'authorization_code'
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $params['code_challenge']);
        $post = $this->postJson('/api/posts', $this->payload($channel, 'schedule') + ['date' => now()->addHours(2)->toISOString()], $owner)
            ->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(3)->hours();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => $id, 'release_url' => 'https://kick.com/fixture-kick']);
        $this->assertSame('rotated', SocialConnection::findOrFail($channel)->refresh_token);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'chat' && $request->hasHeader('Authorization', 'Bearer renewed')
            && $request['type'] === 'user' && $request['broadcaster_user_id'] === 987 && $request['content'] === 'Channel update');
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function authorize(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/'.$provider, $params['redirect_uri']);

        return $params;
    }

    private function connect(array $owner, string $provider, array $params): string
    {
        return $this->postJson('/api/integrations/social-connect/'.$provider, ['state' => $params['state'], 'code' => 'fixture-code'], $owner)
            ->assertOk()->json('id');
    }

    private function payload(string $channel, string $type): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => '<p>Channel update</p>']],
        ]]];
    }
}
