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

class LinkedInPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_personal_oauth_is_bound_to_the_workspace_and_publishes_an_image(): void
    {
        $this->configureLinkedIn();
        Storage::fake('local');
        Http::preventStrayRequests();
        $upload = 'https://www.linkedin.com/dms-uploads/example/uploaded-image/0';
        Http::fake([
            'https://www.linkedin.com/oauth/v2/accessToken' => Http::response(['access_token' => 'member-access-fixture', 'expires_in' => 3600]),
            'https://api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'member_fixture', 'name' => 'Test User']),
            'https://api.linkedin.com/rest/images?action=initializeUpload' => Http::response(['value' => ['image' => 'urn:li:image:fixture', 'uploadUrl' => $upload]]),
            $upload => Http::response(null, 201),
            'https://api.linkedin.com/rest/posts' => Http::response(null, 201, ['x-restli-id' => 'urn:li:share:12345']),
        ]);
        $owner = $this->account('member-linkedin@example.test');
        $other = $this->account('outsider-linkedin@example.test');
        $params = $this->oauth($owner, 'linkedin');
        $this->assertSame('https://dashboard.example.test/integrations/social/linkedin', $params['redirect_uri']);
        $this->assertSame('openid profile w_member_social', $params['scope']);
        $payload = ['state' => $params['state'], 'code' => 'oauth-fixture'];
        $this->postJson('/api/integrations/social-connect/linkedin', $payload, $other)->assertBadRequest();
        Http::assertNothingSent();
        $id = $this->postJson('/api/integrations/social-connect/linkedin', $payload, $owner)->assertOk()->assertJsonPath('dashboardOnly', true)->json('id');
        $this->postJson('/api/integrations/social-connect/linkedin', $payload, $owner)->assertBadRequest();
        $channel = SocialConnection::findOrFail($id);
        $this->assertNotSame($channel->access_token, $channel->getRawOriginal('access_token'));
        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('linkedin.png')])->assertCreated()->json('id');
        $this->postJson('/api/posts', $this->postPayload($id, 'now', [['id' => $image, 'alt' => 'Test image']]), $owner)->assertOk()
            ->assertJsonPath('0.releaseURL', 'https://www.linkedin.com/feed/update/urn:li:share:12345/');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/posts'
            && $request->hasHeader('LinkedIn-Version', '202611') && $request['author'] === 'urn:li:person:member_fixture'
            && $request['commentary'] === 'Hello \\(LinkedIn\\)' && $request['content']['media'] === ['id' => 'urn:li:image:fixture', 'altText' => 'Test image']);
    }

    public function test_page_selection_requires_an_approved_role_and_the_schedule_refreshes_an_expired_token(): void
    {
        $this->freezeSecond();
        $this->configureLinkedIn();
        config(['postiz.linkedin_page_enabled' => true]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $upload = 'https://www.linkedin.com/dms-uploads/example/page-image/0';
        $initial = 'https://api.linkedin.com/rest/images?action=initializeUpload';
        Http::fake([
            'https://www.linkedin.com/oauth/v2/accessToken' => Http::sequence()
                ->push(['access_token' => 'page-expiring', 'expires_in' => 120, 'refresh_token' => 'page-refresh'])
                ->push(['access_token' => 'page-refreshed', 'expires_in' => 3600]),
            'https://api.linkedin.com/v2/userinfo' => Http::response(['sub' => 'owner_fixture', 'name' => 'Page owner']),
            'https://api.linkedin.com/rest/organizationAcls?*' => Http::response(['elements' => [
                ['organization' => 'urn:li:organization:123', 'role' => 'ADMINISTRATOR', 'state' => 'APPROVED'],
                ['organizationTarget' => 'urn:li:organization:987', 'role' => 'ANALYST', 'state' => 'APPROVED'],
            ]]),
            'https://api.linkedin.com/rest/organizations/123' => Http::response(['localizedName' => 'Engineering Page']),
            $initial => Http::response(['value' => ['image' => 'urn:li:image:page_fixture', 'uploadUrl' => $upload]]),
            $upload => Http::response(null, 201),
            'https://api.linkedin.com/rest/images/'.rawurlencode('urn:li:image:page_fixture') => Http::sequence()
                ->push(['status' => 'PROCESSING'])->push(['status' => 'AVAILABLE']),
            'https://api.linkedin.com/rest/posts' => Http::response(null, 201, ['x-restli-id' => 'urn:li:ugcPost:54321']),
        ]);
        $owner = $this->account('page-linkedin@example.test');
        $other = $this->account('page-outsider@example.test');
        $params = $this->oauth($owner, 'linkedin-page');
        $selection = $this->postJson('/api/integrations/social-connect/linkedin-page', ['state' => $params['state'], 'code' => 'fixture'], $owner)->assertOk()
            ->assertJsonPath('inBetweenSteps', true)->assertJsonCount(1, 'pages')->assertJsonPath('pages.0.name', 'Engineering Page')->json('id');
        $select = '/api/integrations/provider/'.$selection.'/connect';
        $this->postJson($select, ['page' => '123'], $other)->assertUnprocessable();
        $this->postJson($select, ['page' => '987'], $owner)->assertUnprocessable();
        $id = $this->postJson($select, ['page' => '123'], $owner)->assertOk()->json('id');
        $this->postJson($select, ['page' => '123'], $owner)->assertUnprocessable();
        $image = $this->withHeaders($owner)->post('/api/media/upload-server', ['file' => UploadedFile::fake()->image('page.png')])->assertCreated()->json('id');
        $queued = $this->postJson('/api/posts', $this->postPayload($id, 'schedule', [['id' => $image]]) + ['date' => now()->addMinutes(5)->toISOString()], $owner)
            ->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(6)->minutes();
        $this->assertSame('retry', app(ScheduledPublishing::class)->run($queued));
        $this->travel(2)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($queued));
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === $initial));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://www.linkedin.com/oauth/v2/accessToken'
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'page-refresh');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.linkedin.com/rest/posts'
            && $request->hasHeader('Authorization', 'Bearer page-refreshed') && $request['author'] === 'urn:li:organization:123');
    }

    private function configureLinkedIn(): void
    {
        config(['postiz.linkedin_client_id' => 'fixture-app', 'postiz.linkedin_client_secret' => 'fixture-secret',
            'postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.linkedin_api_version' => '202611']);
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', ['email' => $email, 'company' => 'LinkedIn checks', 'provider' => 'LOCAL', 'password' => 'Local sample password'])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function oauth(array $owner, string $provider): array
    {
        $url = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        return $params;
    }

    private function postPayload(string $channel, string $type, array $images = []): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'value' => [['content' => 'Hello (LinkedIn)', 'image' => $images]],
        ]]];
    }
}
