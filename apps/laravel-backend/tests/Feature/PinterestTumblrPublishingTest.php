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

class PinterestTumblrPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_pinterest_lists_workspace_boards_and_publishes_a_scheduled_image_pin(): void
    {
        $this->freezeSecond();
        Storage::fake('local');
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.pinterest_client_id' => 'pin-app', 'postiz.pinterest_client_secret' => 'pin-secret',
        ]);
        $api = 'https://api.pinterest.com/v5/';
        Http::preventStrayRequests();
        Http::fake([
            $api.'oauth/token' => Http::sequence()
                ->push(['access_token' => 'pin-token', 'refresh_token' => 'pin-refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'pin-renewed', 'refresh_token' => 'pin-rotated', 'expires_in' => 3600]),
            $api.'user_account' => Http::response(['username' => 'pin_fixture']),
            $api.'boards?page_size=250&bookmark=next' => Http::response(['items' => [['id' => '222', 'name' => 'Second board']]]),
            $api.'boards?page_size=250' => Http::response(['items' => [['id' => '111', 'name' => 'First board']], 'bookmark' => 'next']),
            $api.'pins' => Http::sequence()->push(['id' => '333'], 201)->push(['id' => '444'], 201),
        ]);
        $owner = $this->account('pin-owner@example.test');
        $other = $this->account('pin-other@example.test');
        $authorization = $this->authorization($owner, 'pinterest');
        $channel = $this->postJson('/api/integrations/social-connect/pinterest', $authorization, $owner)->assertOk()->json('id');
        $boards = ['name' => 'boards', 'id' => $channel];
        $this->postJson('/api/integrations/function', $boards, $other)->assertNotFound();
        $this->postJson('/api/integrations/function', $boards, $owner)->assertOk()
            ->assertExactJson([['id' => '111', 'name' => 'First board'], ['id' => '222', 'name' => 'Second board']]);

        $payload = ['type' => 'schedule', 'date' => now()->addHours(2)->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => ['board' => '222', 'title' => 'Image Pin'],
            'value' => [['content' => 'Pin description']],
        ]]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable()->assertJsonPath('message', 'Attach at least one image for Pinterest.');
        $image = $this->upload($owner, 'pin.png');
        $payload['posts'][0]['value'][0]['image'] = [['id' => $image, 'alt' => 'Accessible description']];
        $post = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(3)->hours();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        $this->assertSame('pin-rotated', SocialConnection::findOrFail($channel)->refresh_token);
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => '333', 'release_url' => 'https://www.pinterest.com/pin/333/']);
        Http::assertSent(fn (Request $request) => $request->url() === $api.'pins' && $request->hasHeader('Authorization', 'Bearer pin-renewed')
            && $request['board_id'] === '222' && $request['title'] === 'Image Pin' && $request['alt_text'] === 'Accessible description'
            && $request['media_source']['source_type'] === 'image_base64' && $request['media_source']['content_type'] === 'image/png'
            && str_starts_with(base64_decode($request['media_source']['data']), "\x89PNG"));

        $payload['type'] = 'now';
        $payload['posts'][0]['value'][0]['image'][] = ['id' => $this->upload($owner, 'pin-second.jpg')];
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseId', '444');
        Http::assertSent(fn (Request $request) => $request->url() === $api.'pins'
            && $request['media_source']['source_type'] === 'multiple_image_base64'
            && array_column($request['media_source']['items'], 'content_type') === ['image/png', 'image/jpeg']);
    }

    public function test_tumblr_selects_an_authorized_blog_and_publishes_text_and_images(): void
    {
        Storage::fake('local');
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.tumblr_client_id' => 'tumblr-app', 'postiz.tumblr_client_secret' => 'tumblr-secret',
        ]);
        $api = 'https://api.tumblr.com/v2/';
        Http::preventStrayRequests();
        Http::fake([
            $api.'oauth2/token' => Http::response(['access_token' => 'tumblr-token', 'refresh_token' => 'tumblr-refresh', 'expires_in' => 3600]),
            $api.'user/info' => Http::response(['response' => ['user' => ['blogs' => [
                ['name' => 'primary-blog', 'title' => 'Primary', 'primary' => true],
                ['name' => 'selected-blog', 'title' => 'Photo blog'],
            ]]]]),
            $api.'blog/selected-blog/posts' => Http::sequence()
                ->push(['response' => ['id_string' => '11111']], 201)
                ->push(['response' => ['id_string' => '22222']], 201),
        ]);
        $owner = $this->account('tumblr-owner@example.test');
        $other = $this->account('tumblr-other@example.test');
        $oauth = $this->authorization($owner, 'tumblr');
        $pending = $this->postJson('/api/integrations/social-connect/tumblr', $oauth, $owner)->assertOk()
            ->assertJsonPath('inBetweenSteps', true)->assertJsonCount(2, 'pages')->assertJsonPath('pages.0.primary', true)->json('id');
        $select = '/api/integrations/provider/'.$pending.'/connect';
        $this->postJson($select, ['id' => 'selected-blog'], $other)->assertUnprocessable();
        $this->postJson($select, ['id' => 'blog-not-offered'], $owner)->assertUnprocessable();
        $channel = $this->postJson($select, ['id' => 'selected-blog'], $owner)->assertOk()->json('id');
        $this->postJson($select, ['id' => 'selected-blog'], $owner)->assertUnprocessable();
        $payload = ['type' => 'now', 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => ['title' => 'Journal', 'tags' => 'test, journal', 'link' => 'www.example.com'],
            'value' => [['content' => '<p>New post</p>']],
        ]]];
        $url = $api.'blog/selected-blog/posts';
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseId', '11111');
        Http::assertSent(fn (Request $request) => $request->url() === $url && $request->isJson()
            && $request->hasHeader('Authorization', 'Bearer tumblr-token') && $request->hasHeader('User-Agent', 'Postiz Laravel')
            && $request['content'] === [
                ['type' => 'text', 'subtype' => 'heading1', 'text' => 'Journal'],
                ['type' => 'text', 'text' => 'New post'],
                ['type' => 'link', 'url' => 'https://www.example.com'],
            ] && $request['tags'] === 'test, journal');
        $payload['posts'][0]['value'][0]['image'] = [['id' => $this->upload($owner, 'tumblr.png'), 'alt' => 'A photo']];
        $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.releaseURL', 'https://www.tumblr.com/selected-blog/22222');
        Http::assertSent(function (Request $request) use ($url): bool {
            if ($request->url() !== $url || ! $request->hasFile('media-0') || ! $request->hasFile('json')) {
                return false;
            }
            $json = json_decode(collect($request->data())->firstWhere('name', 'json')['contents'], true);

            return $json['content'][3]['alt_text'] === 'A photo' && $json['content'][3]['media'][0]['identifier'] === 'media-0';
        });
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function authorization(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/'.$provider, $params['redirect_uri']);

        return ['state' => $params['state'], 'code' => 'oauth-code'];
    }

    private function upload(array $owner, string $name): string
    {
        return $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image($name)])
            ->assertCreated()->json('id');
    }
}
