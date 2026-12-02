<?php

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class MetaPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_facebook_uses_the_selected_pages_token_and_stages_photo_bytes(): void
    {
        config(['postiz.facebook_app_id' => 'app-fixture', 'postiz.facebook_app_secret' => 'app-secret',
            'postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.facebook_graph_version' => 'v26.0']);
        Storage::fake('local');
        Http::preventStrayRequests();
        $base = 'https://graph.facebook.com/v26.0/';
        Http::fake([
            $base.'oauth/access_token?*' => Http::sequence()->push(['access_token' => 'short-user'])->push(['access_token' => 'long-user']),
            $base.'me/accounts?*' => Http::response(['data' => [
                ['id' => '123', 'name' => 'Allowed page', 'access_token' => 'page-token', 'tasks' => ['CREATE_CONTENT']],
                ['id' => '321', 'name' => 'Analyst only', 'access_token' => 'restricted-token', 'tasks' => ['ANALYZE']],
            ]]),
            $base.'123/photos' => Http::response(['id' => '456']),
            $base.'123/feed?*' => Http::response(['id' => '123_789']),
        ]);
        $owner = $this->account('facebook@example.test');
        $other = $this->account('facebook-other@example.test');
        $authorization = $this->state($owner, 'facebook');
        $selection = $this->postJson('/api/integrations/social-connect/facebook', $authorization, $owner)->assertOk()
            ->assertJsonPath('inBetweenSteps', true)->assertJsonCount(1, 'pages')
            ->assertJsonPath('pages.0.picture.data.url', '/no-picture.jpg')->assertJsonMissingPath('pages.0.access_token')->json('id');
        $endpoint = '/api/integrations/provider/'.$selection.'/connect';
        $this->postJson($endpoint, ['page' => '123'], $other)->assertUnprocessable();
        $this->postJson($endpoint, ['page' => '321'], $owner)->assertUnprocessable();
        $id = $this->postJson($endpoint, ['page' => '123'], $owner)->assertOk()->json('id');
        $channel = SocialConnection::findOrFail($id);
        $this->assertSame('page-token', $channel->access_token);
        $this->assertNotSame('page-token', $channel->getRawOriginal('access_token'));

        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('facebook.png')])->assertCreated()->json('id');
        $this->postJson('/api/posts', $this->payload($id, 'now', [['id' => $image]]), $owner)->assertOk()->assertJsonPath('0.releaseURL', 'https://www.facebook.com/123/posts/789');
        Http::assertSent(fn (Request $request) => $request->url() === $base.'123/photos' && $request->hasFile('source') && $request->hasHeader('Authorization', 'Bearer page-token'));
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), $base.'123/feed?')
            && $request->hasHeader('Authorization', 'Bearer page-token') && $request['attached_media'] === [['media_fbid' => '456']]);
    }

    public function test_threads_schedules_a_text_post_and_renews_a_token_still_valid_but_close_to_expiry(): void
    {
        $this->freezeSecond();
        config(['postiz.threads_app_id' => 'threads-app', 'postiz.threads_app_secret' => 'threads-secret', 'postiz.frontend_url' => 'https://dashboard.example.test']);
        Http::preventStrayRequests();
        $base = 'https://graph.threads.net/';
        Http::fake([
            $base.'oauth/access_token' => Http::response(['access_token' => 'short-threads']),
            $base.'access_token?*' => Http::response(['access_token' => 'long-threads', 'expires_in' => 172800]),
            $base.'refresh_access_token?*' => Http::response(['access_token' => 'renewed-threads', 'expires_in' => 5184000]),
            $base.'v1.0/me?*' => Http::response(['id' => '444', 'username' => 'threads_fixture']),
            $base.'v1.0/me/threads' => Http::response(['id' => '555']),
            $base.'v1.0/555?*' => Http::response(['permalink' => 'https://www.threads.com/@threads_fixture/post/example']),
        ]);
        $owner = $this->account('threads@example.test');
        $id = $this->postJson('/api/integrations/social-connect/threads', $this->state($owner, 'threads'), $owner)->assertOk()->json('id');
        $this->getJson('/api/integrations/'.$id, $owner)->assertOk()->assertJsonPath('allowsAttachments', false);
        $image = ['id' => '7943fae8-36c5-4a83-a37b-21f2206aa123'];
        $this->postJson('/api/posts', $this->payload($id, 'now', [$image]), $owner)->assertUnprocessable();
        $id = $this->postJson('/api/posts', $this->payload($id, 'schedule') + ['date' => now()->addHours(36)->toISOString()], $owner)
            ->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(37)->hours();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($id));
        $this->assertDatabaseHas('posts', ['id' => $id, 'release_id' => '555', 'release_url' => 'https://www.threads.com/@threads_fixture/post/example']);
        Http::assertSent(fn (Request $request) => $request->url() === $base.'v1.0/me/threads' && $request->hasHeader('Authorization', 'Bearer renewed-threads')
            && $request['media_type'] === 'TEXT' && $request['auto_publish_text'] === 'true');
    }

    public function test_facebook_data_deletion_callback_verifies_signed_request_and_returns_status_url(): void
    {
        config([
            'postiz.facebook_app_secret' => 'app-secret',
            'postiz.frontend_url' => 'https://dashboard.example.test',
        ]);

        $payload = rtrim(strtr(base64_encode(json_encode([
            'algorithm' => 'HMAC-SHA256',
            'issued_at' => 1700000000,
            'user_id' => '99887766',
        ])), '+/', '-_'), '=');
        $sig = rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'app-secret', true)), '+/', '-_'), '=');

        $this->postJson('/api/integrations/facebook/data-deletion', [
            'signed_request' => 'invalid.'.$payload,
        ])->assertForbidden();

        $response = $this->postJson('/api/integrations/facebook/data-deletion', [
            'signed_request' => $sig.'.'.$payload,
        ])->assertOk();

        $code = $response->json('confirmation_code');
        $this->assertStringStartsWith('fb_del_', (string) $code);
        $response->assertJsonPath('url', 'https://dashboard.example.test/data-deletion?code='.$code);
    }

    private function state(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/'.$provider, $params['redirect_uri']);

        return ['state' => $params['state'], 'code' => 'oauth-code'];
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', ['email' => $email, 'company' => 'Meta checks', 'provider' => 'LOCAL', 'password' => 'Local sample password'])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function payload(string $channel, string $type, array $images = []): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => 'A publishing example', 'image' => $images]],
        ]]];
    }
}
