<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class YoutubePublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const START = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status';

    public function test_scheduled_video_upload_refreshes_oauth_and_resumes_from_the_confirmed_offset(): void
    {
        $this->freezeSecond();
        $this->configureYoutube();
        $owner = $this->account('youtube-owner@example.test');
        $other = $this->account('youtube-other@example.test');
        $session = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=session_123';
        $bytes = pack('N', 24).'ftypmp42'.pack('N', 0).'mp42isom'.pack('N', 8).'mdat';
        $size = strlen($bytes);
        $requests = [];
        Http::fake($this->authorizationResponses() + [
            self::START => Http::response([], 200, ['Location' => $session]),
            $session => function (Request $request) use (&$requests): mixed {
                $requests[] = ['range' => $request->header('Content-Range')[0], 'body' => $request->body()];

                return match (count($requests)) {
                    1 => Http::response([], 503),
                    2 => Http::response([], 308, ['Range' => 'bytes=0-7']),
                    3 => Http::response([], 503),
                    4 => Http::response(['id' => 'aBcd_eF12-3'], 201),
                    default => throw new \LogicException('Unexpected YouTube upload request'),
                };
            },
        ]);
        $channel = $this->connect($owner);
        $fixture = UploadedFile::fake()->createWithContent('fixture.mp4', $bytes);
        $upload = new UploadedFile($fixture->getPathname(), 'fixture.mp4', 'video/mp4', null, true);
        $media = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => $upload])
            ->assertCreated()->json();
        $this->assertStringEndsWith('?filename=video.mp4', $media['path']);
        $this->get('/api/media/'.$media['id'].'/file', $owner + ['Range' => 'bytes=0-7'])
            ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')->assertHeader('Content-Range', 'bytes 0-7/'.$size);
        $this->getJson('/api/media/'.$media['id'].'/file', $other)->assertNotFound();

        $payload = ['type' => 'schedule', 'date' => now()->addHours(2)->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => [
                'title' => 'Scheduled video', 'type' => 'unlisted', 'tags' => [['label' => 'fixture video', 'value' => 'fixture video']],
                'selfDeclaredMadeForKids' => 'no', 'made_with_ai' => true,
            ],
            'value' => [['content' => '<p>Video description</p>']],
        ]]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable()->assertJsonPath('message', 'Attach one MP4 video to this YouTube post.');
        $cover = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('picture.png')])->assertCreated()->json('id');
        $payload['posts'][0]['value'][0]['image'] = [['id' => $cover]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        $payload['posts'][0]['value'][0]['image'] = [['id' => $media['id']]];
        $post = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');

        $this->travel(3)->hours();
        $scheduler = app(ScheduledPublishing::class);
        $this->assertSame('retry', $scheduler->run($post));
        $saved = Post::findOrFail($post);
        $this->assertSame($session, $saved->provider_upload_session['url']);
        $this->assertStringNotContainsString($session, $saved->getRawOriginal('provider_upload_session'));
        $this->travel(2)->minutes();
        $this->assertSame('retry', $scheduler->run($post));
        $this->travel(6)->minutes();
        $this->assertSame('published', $scheduler->run($post));
        $this->assertDatabaseHas('posts', [
            'id' => $post, 'release_id' => 'aBcd_eF12-3', 'release_url' => 'https://www.youtube.com/watch?v=aBcd_eF12-3', 'provider_upload_session' => null,
        ]);
        $this->assertSame('rotated-refresh', SocialConnection::findOrFail($channel)->refresh_token);
        $this->assertSame([
            ['range' => 'bytes 0-'.($size - 1).'/'.$size, 'body' => $bytes],
            ['range' => 'bytes */'.$size, 'body' => ''],
            ['range' => 'bytes 8-'.($size - 1).'/'.$size, 'body' => substr($bytes, 8)],
            ['range' => 'bytes */'.$size, 'body' => ''],
        ], $requests);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::START));
        Http::assertSent(fn (Request $request) => $request->url() === self::START
            && $request->hasHeader('Authorization', 'Bearer refreshed-access')
            && $request['snippet']['title'] === 'Scheduled video' && $request['snippet']['description'] === 'Video description'
            && $request['snippet']['tags'] === ['fixture video']
            && $request['status']['privacyStatus'] === 'unlisted' && $request['status']['containsSyntheticMedia'] === true);
    }

    public function test_existing_image_channels_reject_video_and_youtube_rejects_an_untrusted_session_url(): void
    {
        $this->configureYoutube();
        Http::fake($this->authorizationResponses() + [
            self::START => Http::response([], 200, ['Location' => 'https://not-google.example/upload/youtube/v3/videos?upload_id=abc']),
        ]);
        $owner = $this->account('youtube-url@example.test');
        $channel = $this->connect($owner);
        $fixture = UploadedFile::fake()->createWithContent('video.mp4', pack('N', 24).'ftypmp42'.pack('N', 0).'mp42isom');
        $video = $this->withHeaders($owner)->post('/api/media/upload-server', [
            'file' => new UploadedFile($fixture->getPathname(), 'video.mp4', 'video/mp4', null, true),
        ])->assertCreated()->json('id');
        $wrongFile = UploadedFile::fake()->createWithContent('wrong.mp4', '<?php echo 1;');
        $incorrect = new UploadedFile($wrongFile->getPathname(), 'wrong.mp4', 'video/mp4', null, true);
        $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => $incorrect])->assertUnprocessable();

        $imageChannel = SocialConnection::create([
            'organization_id' => SocialConnection::findOrFail($channel)->organization_id,
            'account_id' => 'image-account', 'provider' => 'bluesky', 'handle' => 'fixture.bsky.social', 'app_password' => 'fixture',
        ]);
        $payload = ['type' => 'now', 'posts' => [[
            'integration' => ['id' => $imageChannel->id], 'value' => [['image' => [['id' => $video]]]],
            'settings' => ['title' => 'A video post'],
        ]]];
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable()
            ->assertJsonPath('message', 'Choose JPEG or PNG images for this channel.');
        $payload['posts'][0]['integration']['id'] = $channel;
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'YouTube did not return a valid upload session.');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT');
    }

    private function configureYoutube(): void
    {
        config([
            'postiz.frontend_url' => 'https://dashboard.example.test',
            'postiz.youtube_client_id' => 'client-id', 'postiz.youtube_client_secret' => 'client-secret',
        ]);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    private function authorizationResponses(): array
    {
        return [
            'https://oauth2.googleapis.com/token' => Http::sequence()
                ->push(['access_token' => 'original-access', 'refresh_token' => 'original-refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'refreshed-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600]),
            'https://www.googleapis.com/youtube/v3/channels?*' => Http::response(['items' => [[
                'id' => 'UC'.str_repeat('a', 22), 'snippet' => ['title' => 'YouTube fixture'],
            ]]]),
        ];
    }

    private function connect(array $owner): string
    {
        $url = $this->getJson('/api/integrations/social/youtube', $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/youtube', $params['redirect_uri']);
        $this->assertSame('offline', $params['access_type']);

        return $this->postJson('/api/integrations/social-connect/youtube', ['state' => $params['state'], 'code' => 'oauth-code'], $owner)
            ->assertOk()->assertJsonPath('inBetweenSteps', false)->json('id');
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }
}
