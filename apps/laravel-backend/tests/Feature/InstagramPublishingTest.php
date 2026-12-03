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

class InstagramPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_facebook_login_connects_multiple_instagram_accounts_and_publishes_a_carousel(): void
    {
        $this->configure();
        config(['postiz.instagram_facebook_enabled' => true, 'postiz.facebook_app_id' => 'facebook-fixture',
            'postiz.facebook_app_secret' => 'fixture-secret', 'postiz.facebook_graph_version' => 'v26.0']);
        $base = 'https://graph.facebook.com/v26.0/';
        Http::fake([
            $base.'oauth/access_token?*' => Http::sequence()->push(['access_token' => 'short-meta'])->push(['access_token' => 'long-meta']),
            $base.'me/accounts?*' => Http::response(['data' => [
                ['id' => '111', 'name' => 'Connected page', 'access_token' => 'page-token', 'tasks' => ['CREATE_CONTENT'],
                    'instagram_business_account' => ['id' => '222', 'username' => 'fixture_instagram']],
                ['id' => '112', 'name' => 'Second connected page', 'access_token' => 'second-page-token', 'tasks' => ['CREATE_CONTENT'],
                    'instagram_business_account' => ['id' => '223', 'username' => 'second_instagram']],
                ['id' => '999', 'name' => 'Other page', 'access_token' => 'other-token', 'tasks' => ['CREATE_CONTENT']],
            ]]),
            $base.'222/media' => Http::sequence()->push(['id' => '301'])->push(['id' => '302'])->push(['id' => '303']),
            $base.'301?*' => Http::response(['status_code' => 'FINISHED']),
            $base.'302?*' => Http::response(['status_code' => 'FINISHED']),
            $base.'303?*' => Http::response(['status_code' => 'FINISHED']),
            $base.'222/media_publish' => Http::response(['id' => '401']),
            $base.'401?*' => Http::response(['permalink' => 'https://www.instagram.com/p/carousel/']),
        ]);
        $owner = $this->account('instagram-business@example.test');
        $oauth = $this->authorization($owner, 'instagram');
        $selection = $this->postJson('/api/integrations/social-connect/instagram', $oauth, $owner)->assertOk()
            ->assertJsonCount(2, 'pages')->assertJsonPath('pages.0.pageId', '111')->json('id');
        $connect = '/api/integrations/provider/'.$selection.'/connect';
        $this->postJson($connect, ['pages' => ['222', '999']], $owner)->assertUnprocessable();
        $this->assertDatabaseMissing('social_connections', ['provider' => 'instagram', 'account_id' => '222']);
        $response = $this->postJson($connect, ['pages' => ['222', '223']], $owner)
            ->assertOk()->assertJsonCount(2, 'connectedIds');
        $channel = $response->json('id');
        $this->assertSame('page-token', SocialConnection::findOrFail($channel)->access_token);
        $second = SocialConnection::findOrFail($response->json('connectedIds.1'));
        $this->assertSame('223', $second->account_id);
        $this->assertSame('second-page-token', $second->access_token);
        $images = [$this->image($owner), $this->image($owner)];
        $payload = $this->postPayload($channel, 'now', $images);
        $payload['posts'][0]['group'] = 'InstagramMediaCheck';

        config(['postiz.instagram_media_url' => 'https://127.0.0.1:8000']);
        $message = 'Set INSTAGRAM_MEDIA_URL to the public HTTPS origin serving the Instagram media endpoint.';
        $this->postJson('/api/posts/valid', $payload, $owner)->assertOk()->assertJsonPath('0.errors', $message);
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable()->assertJsonPath('message', $message);
        $this->assertDatabaseMissing('posts', ['social_connection_id' => $channel]);
        $this->postJson('/api/posts', array_replace($payload, ['type' => 'draft']), $owner)
            ->assertOk()->assertJsonPath('0.state', 'DRAFT');

        config(['postiz.instagram_media_url' => 'https://api.example.test']);
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseId', '401');
        Http::assertSent(fn (Request $request) => $request->url() === $base.'222/media' && $request->hasHeader('Authorization', 'Bearer page-token')
            && ($request['media_type'] ?? null) === 'CAROUSEL' && $request['children'] === '301,302');
        Http::assertSent(fn (Request $request) => $request->url() === $base.'222/media_publish' && $request['creation_id'] === '303');
    }

    public function test_instagram_login_uses_a_signed_jpeg_and_reuses_a_pending_container(): void
    {
        $this->freezeSecond();
        $this->configure();
        config(['postiz.instagram_app_id' => 'instagram-fixture', 'postiz.instagram_app_secret' => 'fixture-secret', 'postiz.instagram_graph_version' => 'v26.0']);
        $base = 'https://graph.instagram.com/v26.0/';
        Http::fake([
            'https://api.instagram.com/oauth/access_token' => Http::response(['data' => [[
                'access_token' => 'short-instagram', 'permissions' => 'instagram_business_basic,instagram_business_content_publish',
            ]]]),
            'https://graph.instagram.com/access_token?*' => Http::response(['access_token' => 'long-instagram', 'expires_in' => 5184000]),
            $base.'me?*' => Http::response(['user_id' => '505', 'username' => 'direct_fixture']),
            $base.'505/media' => Http::response(['id' => '601']),
            $base.'601?*' => Http::sequence()->push(['status_code' => 'IN_PROGRESS'])->push(['status_code' => 'FINISHED']),
            $base.'505/media_publish' => Http::response(['id' => '701']),
            $base.'701?*' => Http::response(['permalink' => 'https://www.instagram.com/p/single/']),
        ]);
        $owner = $this->account('instagram-standalone@example.test');
        $channel = $this->postJson('/api/integrations/social-connect/instagram-standalone', $this->authorization($owner, 'instagram-standalone'), $owner)->assertOk()->json('id');
        $date = ['date' => now()->addMinute()->toISOString()];
        $this->postJson('/api/posts', $this->postPayload($channel, 'schedule', []) + $date, $owner)->assertUnprocessable();
        $id = $this->postJson('/api/posts', $this->postPayload($channel, 'schedule', [$this->image($owner)]) + $date, $owner)->assertOk()->json('0.id');
        $this->travel(2)->minutes();
        $publisher = app(ScheduledPublishing::class);
        $this->assertSame('retry', $publisher->run($id));
        [$containerRequest] = Http::recorded(fn (Request $request) => $request->url() === $base.'505/media')->first();
        $url = $containerRequest['image_url'];
        $this->assertStringStartsWith('https://api.example.test/api/instagram-media/', $url);
        $jpeg = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($jpeg->getContent())[2]);
        $this->get(strtok($url, '?'))->assertForbidden();
        $this->travel(2)->minutes();
        $this->assertSame('published', $publisher->run($id));
        $this->get($url)->assertNotFound();
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $base.'505/media'));
    }

    private function configure(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.instagram_media_url' => 'https://api.example.test']);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function authorization(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/'.$provider, $params['redirect_uri']);

        return ['state' => $params['state'], 'code' => 'instagram-auth'];
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', ['email' => $email, 'company' => 'Instagram tests', 'provider' => 'LOCAL', 'password' => 'Local sample password'])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function image(array $owner): array
    {
        $id = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('fixture.png', 30, 30)])->assertCreated()->json('id');

        return ['id' => $id, 'alt' => 'Fixture'];
    }

    private function postPayload(string $channel, string $type, array $images): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => 'An Instagram caption', 'image' => $images]],
        ]]];
    }
}
