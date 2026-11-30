<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Social\Bluesky;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class BlueskyPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const DID = 'did:plc:postiztestexample';

    private const PDS = 'https://pilot.us-east.host.bsky.network/xrpc/';

    public function test_connect_upload_edit_and_publish_once(): void
    {
        $this->fakeBluesky();
        Storage::fake('local');
        $owner = $this->signUp('pilot@example.test');
        $channel = $this->connect($owner);
        $listing = $this->getJson('/api/integrations/list', $owner)->assertOk();
        $listing->assertJsonPath('integrations.0.id', $channel)->assertJsonMissingPath('integrations.0.app_password');
        $this->assertNotSame('test-abcd-efgh-ijkl', DB::table('social_connections')->where('id', $channel)->value('app_password'));

        $upload = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('pilot.png')]);
        $image = $upload->assertCreated()->json('id');
        $this->get('/api/media/'.$image.'/file')->assertOk()->assertHeader('Content-Type', 'image/png');
        $draft = $this->postJson('/api/posts', $this->payload($channel, $image, 'draft'), $owner)->assertOk();
        $draft->assertJsonPath('0.state', 'DRAFT');

        $edited = $this->payload($channel, $image, 'draft');
        $edited['posts'][0]['value'][0]['content'] = '<p>Revised &amp; ready</p>';
        $this->postJson('/api/posts', $edited, $owner)->assertJsonPath('0.id', $draft->json('0.id'));
        $this->getJson('/api/posts/group/BskyPilot123', $owner)->assertOk()
            ->assertJsonPath('posts.0.content', 'Revised &amp; ready')->assertJsonPath('posts.0.image.0.id', $image);
        $this->deleteJson('/api/media/'.$image, [], $owner)->assertConflict();

        $edited['type'] = 'now';
        $published = $this->postJson('/api/posts', $edited, $owner)->assertOk()->assertJsonPath('0.state', 'PUBLISHED');
        $id = $published->json('0.releaseId');
        $this->assertMatchesRegularExpression('~^at://'.self::DID.'/app\.bsky\.feed\.post/[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$~', $id);
        $this->postJson('/api/posts', $edited, $owner)->assertOk()->assertJsonPath('0.releaseId', $id);
        $this->assertSame(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), 'com.atproto.repo.createRecord'))->count());
        Http::assertSent(fn (Request $request) => $request->url() === self::PDS.'com.atproto.repo.createRecord'
            && $request['record']['text'] === 'Revised & ready'
            && $request['record']['embed']['images'][0]['alt'] === 'A preview image');
        $this->getJson('/api/posts/list?state=published', $owner)->assertOk()->assertJsonPath('posts.0.releaseId', $id);
        $this->deleteJson('/api/integrations', ['id' => $channel], $owner)->assertOk();
        $this->getJson('/api/integrations/list', $owner)->assertOk()->assertExactJson(['integrations' => []]);
        $this->assertDatabaseHas('social_connections', ['id' => $channel, 'app_password' => null]);
    }

    public function test_an_ambiguous_provider_response_is_reconciled_without_a_duplicate_write(): void
    {
        $this->fakeBluesky(ambiguous: true);
        $owner = $this->signUp('retry@example.test');
        $channel = $this->connect($owner);
        $payload = $this->payload($channel, null, 'now');

        $this->freezeSecond();

        // A retryable publish-now failure goes to the scheduler, like the NestJS workflow retry.
        $id = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->assertDatabaseHas('scheduled_publish_jobs', ['post_id' => $id, 'status' => 'queued', 'attempts' => 1]);
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(409);

        $this->travel(1)->minutes();
        $this->assertSame(0, Artisan::call('postiz:publish-due'));
        $saved = Post::findOrFail($id);
        $this->assertSame('PUBLISHED', $saved->state);
        $this->assertSame('at://'.self::DID.'/app.bsky.feed.post/'.$saved->record_key, $saved->release_id);
        $this->assertSame(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), 'com.atproto.repo.createRecord'))->count());
    }

    public function test_connection_state_and_media_are_scoped_to_the_organization(): void
    {
        $this->fakeBluesky();
        Storage::fake('local');
        $owner = $this->signUp('first@example.test');
        $other = $this->signUp('second@example.test');
        $state = $this->getJson('/api/integrations/social/bluesky', $owner)->assertOk()->json('url');
        $credentials = ['state' => $state, 'identifier' => '@pilot.bsky.social', 'password' => 'test-abcd-efgh-ijkl'];
        $this->postJson('/api/integrations/social-connect/bluesky', $credentials, $other)->assertBadRequest();
        $channel = $this->postJson('/api/integrations/social-connect/bluesky', $credentials, $owner)->assertOk()->json('id');
        $this->postJson('/api/integrations/social-connect/bluesky', $credentials, $owner)->assertBadRequest();
        $image = $this->withHeaders($other)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('second.jpg')])->assertCreated()->json('id');

        $this->getJson('/api/media/'.$image.'/file', $owner)->assertNotFound();
        $this->postJson('/api/posts', $this->payload($channel, $image, 'draft'), $owner)->assertUnprocessable();
        $this->postJson('/api/posts', $this->payload($channel, null, 'now'), $other)->assertNotFound();
        $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->create('wrong.txt', 1)])->assertUnprocessable();
    }

    private function fakeBluesky(bool $ambiguous = false): void
    {
        $record = [];
        $reads = 0;
        Http::preventStrayRequests();
        Http::fake([
            Bluesky::SERVICE.'/xrpc/com.atproto.server.createSession' => Http::response([
                'did' => self::DID, 'handle' => 'pilot.bsky.social', 'accessJwt' => 'fake-access-token',
                'didDoc' => ['service' => [[
                    'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://pilot.us-east.host.bsky.network',
                ]]],
            ]),
            self::PDS.'com.atproto.repo.uploadBlob' => Http::response(['blob' => ['$type' => 'blob', 'mimeType' => 'image/png']]),
            self::PDS.'com.atproto.repo.createRecord' => function (Request $request) use ($ambiguous, &$record) {
                $uri = 'at://'.self::DID.'/app.bsky.feed.post/'.$request['rkey'];
                $record = ['uri' => $uri, 'value' => $request['record']];

                return $ambiguous ? Http::response([], 500) : Http::response(['uri' => $uri]);
            },
            self::PDS.'com.atproto.repo.getRecord*' => function () use (&$reads, &$record) {
                return ++$reads === 1 ? Http::response([], 503) : Http::response($record);
            },
        ]);
    }

    private function signUp(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'provider' => 'LOCAL', 'company' => 'Pilot Workspace', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function connect(array $headers): string
    {
        $state = $this->getJson('/api/integrations/social/bluesky', $headers)->assertOk()->assertJsonPath('directConnect', true)->json('url');

        return $this->postJson('/api/integrations/social-connect/bluesky', [
            'state' => $state, 'identifier' => '@pilot.bsky.social', 'password' => 'test-abcd-efgh-ijkl',
        ], $headers)->assertOk()->json('id');
    }

    private function payload(string $channel, ?string $image, string $type): array
    {
        return ['type' => $type, 'posts' => [[
            'group' => 'BskyPilot123', 'integration' => ['id' => $channel],
            'value' => [[
                'content' => '<p>Initial draft</p>', 'image' => $image ? [['id' => $image, 'alt' => 'A preview image']] : [],
            ]],
        ]]];
    }
}
