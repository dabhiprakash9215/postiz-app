<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class CommentsMetaLinkedInTest extends TestCase
{
    use DatabaseTransactions;

    public function test_facebook_comments_on_the_published_page_post(): void
    {
        config(['postiz.facebook_app_id' => 'app-fixture', 'postiz.facebook_app_secret' => 'app-secret',
            'postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.facebook_graph_version' => 'v26.0']);
        Http::preventStrayRequests();
        $base = 'https://graph.facebook.com/v26.0/';
        Http::fake([
            $base.'oauth/access_token?*' => Http::sequence()->push(['access_token' => 'short-user'])->push(['access_token' => 'long-user']),
            $base.'me/accounts?*' => Http::response(['data' => [['id' => '123', 'name' => 'Page', 'access_token' => 'page-token', 'tasks' => ['CREATE_CONTENT']]]]),
            $base.'123/feed?*' => Http::response(['id' => '123_789']),
            $base.'123_789/comments?*' => Http::response(['id' => '789_555', 'permalink_url' => 'https://www.facebook.com/123/posts/789?comment_id=555']),
        ]);
        $owner = $this->account('comments-facebook@example.test');
        $selection = $this->postJson('/api/integrations/social-connect/facebook', $this->oauth($owner, 'facebook'), $owner)->assertOk()->json('id');
        $channel = $this->postJson('/api/integrations/provider/'.$selection.'/connect', ['page' => '123'], $owner)->assertOk()->json('id');

        $child = $this->publishChain($owner, $channel);
        $this->assertSame(['789_555', 'https://www.facebook.com/123/posts/789?comment_id=555'], [$child->release_id, $child->release_url]);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), $base.'123_789/comments?')
            && $request->hasHeader('Authorization', 'Bearer page-token') && $request['message'] === 'Reply');
    }

    public function test_instagram_comments_on_the_published_media(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.instagram_media_url' => 'https://api.example.test',
            'postiz.instagram_app_id' => 'instagram-fixture', 'postiz.instagram_app_secret' => 'fixture-secret', 'postiz.instagram_graph_version' => 'v26.0']);
        Storage::fake('local');
        Http::preventStrayRequests();
        $base = 'https://graph.instagram.com/v26.0/';
        Http::fake([
            'https://api.instagram.com/oauth/access_token' => Http::response(['data' => [[
                'access_token' => 'short-instagram', 'permissions' => 'instagram_business_basic,instagram_business_content_publish',
            ]]]),
            'https://graph.instagram.com/access_token?*' => Http::response(['access_token' => 'long-instagram', 'expires_in' => 5184000]),
            $base.'me?*' => Http::response(['user_id' => '505', 'username' => 'comment_fixture']),
            $base.'505/media' => Http::response(['id' => '601']),
            $base.'601?*' => Http::response(['status_code' => 'FINISHED']),
            $base.'505/media_publish' => Http::response(['id' => '701']),
            $base.'701?*' => Http::response(['permalink' => 'https://www.instagram.com/p/single/']),
            $base.'701/comments' => Http::response(['id' => '801']),
        ]);
        $owner = $this->account('comments-instagram@example.test');
        $channel = $this->postJson('/api/integrations/social-connect/instagram-standalone', $this->oauth($owner, 'instagram-standalone'), $owner)->assertOk()->json('id');
        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('fixture.png', 30, 30)])->assertCreated()->json('id');

        $child = $this->publishChain($owner, $channel, [['id' => $image]]);
        $this->assertSame(['801', 'https://www.instagram.com/p/single/'], [$child->release_id, $child->release_url]);
        Http::assertSent(fn (Request $request) => $request->url() === $base.'701/comments'
            && $request->hasHeader('Authorization', 'Bearer long-instagram') && $request['message'] === 'Reply');
    }

    public function test_threads_replies_to_the_published_thread(): void
    {
        config(['postiz.threads_app_id' => 'threads-app', 'postiz.threads_app_secret' => 'threads-secret', 'postiz.frontend_url' => 'https://dashboard.example.test']);
        Http::preventStrayRequests();
        $base = 'https://graph.threads.net/';
        Http::fake([
            $base.'oauth/access_token' => Http::response(['access_token' => 'short-threads']),
            $base.'access_token?*' => Http::response(['access_token' => 'long-threads', 'expires_in' => 5184000]),
            $base.'v1.0/me?*' => Http::response(['id' => '444', 'username' => 'threads_fixture']),
            $base.'v1.0/me/threads' => Http::sequence()->push(['id' => '555'])->push(['id' => '556']),
            $base.'v1.0/555?*' => Http::response(['permalink' => 'https://www.threads.com/@threads_fixture/post/root']),
            $base.'v1.0/556?*' => Http::response(['permalink' => 'https://www.threads.com/@threads_fixture/post/reply']),
        ]);
        $owner = $this->account('comments-threads@example.test');
        $channel = $this->postJson('/api/integrations/social-connect/threads', $this->oauth($owner, 'threads'), $owner)->assertOk()->json('id');

        $child = $this->publishChain($owner, $channel);
        $this->assertSame(['556', 'https://www.threads.com/@threads_fixture/post/reply'], [$child->release_id, $child->release_url]);
        Http::assertSent(fn (Request $request) => $request->url() === $base.'v1.0/me/threads' && $request['text'] === 'Reply'
            && $request['reply_to_id'] === '555' && $request['media_type'] === 'TEXT' && $request['auto_publish_text'] === 'true');
        Http::assertSent(fn (Request $request) => $request->url() === $base.'v1.0/me/threads' && $request['text'] === 'Root' && ! isset($request['reply_to_id']));
    }

    public function test_linkedin_member_and_page_comment_on_the_published_post(): void
    {
        config(['postiz.linkedin_client_id' => 'fixture-app', 'postiz.linkedin_client_secret' => 'fixture-secret', 'postiz.linkedin_page_enabled' => true,
            'postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.linkedin_api_version' => '202611']);
        Http::preventStrayRequests();
        $member = 'https://api.linkedin.com/rest/socialActions/'.rawurlencode('urn:li:share:12345').'/comments';
        $page = 'https://api.linkedin.com/rest/socialActions/'.rawurlencode('urn:li:ugcPost:54321').'/comments';
        Http::fake([
            'https://www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'linkedin-access', 'expires_in' => 3600]),
            'https://api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'member_fixture', 'name' => 'Test User']),
            'https://api.linkedin.com/rest/organizationAcls?*' => Http::response(['elements' => [
                ['organization' => 'urn:li:organization:123', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
            ]]),
            'https://api.linkedin.com/rest/organizations/123' => Http::response(['localizedName' => 'Engineering Page']),
            'https://api.linkedin.com/rest/posts' => Http::sequence()
                ->push(null, 201, ['x-restli-id' => 'urn:li:share:12345'])->push(null, 201, ['x-restli-id' => 'urn:li:ugcPost:54321']),
            $member => Http::response(['$URN' => 'urn:li:comment:(urn:li:activity:1,11)', 'object' => 'urn:li:share:12345'], 201),
            $page => Http::response(['$URN' => 'urn:li:comment:(urn:li:activity:2,22)', 'object' => 'urn:li:ugcPost:54321'], 201),
        ]);
        $owner = $this->account('comments-linkedin@example.test');
        $personal = $this->postJson('/api/integrations/social-connect/linkedin', $this->oauth($owner, 'linkedin'), $owner)->assertOk()->json('id');
        $child = $this->publishChain($owner, $personal, [], 'Reply (one)');
        $this->assertSame(['urn:li:comment:(urn:li:activity:1,11)', 'https://www.linkedin.com/feed/update/urn:li:share:12345/'], [$child->release_id, $child->release_url]);
        Http::assertSent(fn (Request $request) => $request->url() === $member && $request->hasHeader('LinkedIn-Version', '202611')
            && $request['actor'] === 'urn:li:person:member_fixture' && $request['object'] === 'urn:li:share:12345' && $request['message'] === ['text' => 'Reply \\(one\\)']);

        $selection = $this->postJson('/api/integrations/social-connect/linkedin-page', $this->oauth($owner, 'linkedin-page'), $owner)->assertOk()->json('id');
        $organization = $this->postJson('/api/integrations/provider/'.$selection.'/connect', ['page' => '123'], $owner)->assertOk()->json('id');
        $this->publishChain($owner, $organization);
        Http::assertSent(fn (Request $request) => $request->url() === $page
            && $request['actor'] === 'urn:li:organization:123' && $request['object'] === 'urn:li:ugcPost:54321' && $request['message'] === ['text' => 'Reply']);
    }

    private function publishChain(array $owner, string $channel, array $images = [], string $reply = 'Reply'): Post
    {
        $root = $this->postJson('/api/posts', ['type' => 'schedule', 'date' => now()->addMinute()->toISOString(), 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => 'Root', 'image' => $images], ['content' => $reply, 'delay' => 5]],
        ]]], $owner)->assertOk()->json('0.id');
        $this->travel(2)->minutes();
        $publisher = app(ScheduledPublishing::class);
        $this->assertSame('published', $publisher->run($root));
        $child = Post::where('parent_post_id', $root)->firstOrFail();
        $job = DB::table('scheduled_publish_jobs')->where('post_id', $child->id)->first();
        $this->assertNotNull($job);
        $this->assertTrue(now()->addMinutes(4)->lt($job->available_at) && now()->addMinutes(6)->gt($job->available_at));
        $this->travel(6)->minutes();
        $this->assertSame('published', $publisher->run($child->id));

        return $child->refresh();
    }

    private function oauth(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/'.$provider, $params['redirect_uri']);

        return ['state' => $params['state'], 'code' => 'oauth-code'];
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', ['email' => $email, 'company' => 'Comment checks', 'provider' => 'LOCAL', 'password' => 'Local sample password'])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }
}
