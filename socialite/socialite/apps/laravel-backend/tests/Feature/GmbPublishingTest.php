<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class GmbPublishingTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const ACCOUNTS = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts';
    private const LOCATIONS = 'https://mybusinessbusinessinformation.googleapis.com/v1/';
    private const PARENT = 'accounts/101/locations/202/localPosts';
    private const POSTS = 'https://mybusiness.googleapis.com/v4/'.self::PARENT;

    public function test_gmb_selects_an_authorized_location_and_rechecks_a_processing_scheduled_offer(): void
    {
        $this->freezeSecond();
        $this->configure();
        Http::fake($this->connectFixtures() + [
            self::POSTS => Http::response(['name' => self::PARENT.'/303', 'state' => 'PROCESSING']),
            self::POSTS.'/303' => Http::response(['name' => self::PARENT.'/303', 'state' => 'LIVE', 'searchUrl' => 'https://posts.gle/sample']),
        ]);
        $owner = $this->account('business@example.test');
        $other = $this->account('business-other@example.test');
        $selection = $this->selectLocation($owner);
        $endpoint = '/api/integrations/provider/'.$selection.'/connect';
        $this->postJson($endpoint, ['id' => '101-202'], $other)->assertUnprocessable();
        $this->postJson($endpoint, ['id' => '101-900'], $owner)->assertUnprocessable();
        $channel = $this->postJson($endpoint, ['id' => '101-202', 'accountName' => 'accounts/900'], $owner)->assertOk()->json('id');
        $this->postJson($endpoint, ['id' => '101-202'], $owner)->assertUnprocessable();
        $this->getJson('/api/integrations/'.$channel, $owner)->assertOk()->assertJsonPath('allowsAttachments', false);

        $date = now()->addHours(2)->toISOString();
        $settings = ['topicType' => 'OFFER', 'offerCouponCode' => 'SAVE', 'photoUrl' => 'https://assets.example.test/offer.jpg'];
        $this->postJson('/api/posts', $this->payload($channel, 'schedule', $settings) + ['date' => $date], $owner)->assertUnprocessable();
        $settings += [
            'eventTitle' => 'Holiday offer', 'eventStartDate' => '2027-01-01', 'eventEndDate' => '2027-01-02',
        ];
        $post = $this->postJson('/api/posts', $this->payload($channel, 'schedule', $settings) + ['date' => $date], $owner)
            ->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(3)->hours();
        $scheduler = app(ScheduledPublishing::class);
        $this->assertSame('retry', $scheduler->run($post));
        $this->assertSame('303', Post::findOrFail($post)->release_id);
        $this->assertNull(Post::findOrFail($post)->published_at);
        $this->travel(2)->minutes();
        $this->assertSame('published', $scheduler->run($post));
        $this->assertDatabaseHas('posts', ['id' => $post, 'release_id' => '303', 'release_url' => 'https://posts.gle/sample']);
        $this->assertSame('rotated-refresh', SocialConnection::findOrFail($channel)->refresh_token);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::POSTS));
        Http::assertSent(fn (Request $request) => $request->url() === self::POSTS && $request->hasHeader('Authorization', 'Bearer renewed-access')
            && $request['topicType'] === 'OFFER' && $request['languageCode'] === 'fr' && $request['summary'] === 'Business update'
            && $request['event']['schedule']['startDate'] === ['year' => 2027, 'month' => 1, 'day' => 1]
            && $request['event']['schedule']['endTime'] === ['hours' => 23, 'minutes' => 59]
            && data_get($request['offer'], 'couponCode') === 'SAVE' && $request['media'][0]['sourceUrl'] === 'https://assets.example.test/offer.jpg');
    }

    public function test_rejected_standard_post_is_never_marked_live_or_created_twice(): void
    {
        $this->configure();
        Http::fake($this->connectFixtures() + [
            self::POSTS => Http::response(['name' => self::PARENT.'/404', 'state' => 'REJECTED']),
            self::POSTS.'/404' => Http::response(['name' => self::PARENT.'/404', 'state' => 'REJECTED']),
        ]);
        $owner = $this->account('business-rejected@example.test');
        $selection = $this->selectLocation($owner);
        $channel = $this->postJson('/api/integrations/provider/'.$selection.'/connect', ['id' => '101-202'], $owner)->assertOk()->json('id');
        $payload = $this->payload($channel, 'now', ['callToActionType' => 'CALL']);
        $payload['posts'][0]['group'] = 'google-rejected';
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502)
            ->assertJsonPath('message', 'Google rejected this Business Profile post. Check the content in Google.');
        $this->postJson('/api/posts', $payload, $owner)->assertStatus(502);
        $this->assertCount(1, Http::recorded(fn (Request $request) => $request->url() === self::POSTS));
        Http::assertSent(fn (Request $request) => $request->url() === self::POSTS
            && $request['topicType'] === 'STANDARD' && $request['callToAction'] === ['actionType' => 'CALL']);
    }

    private function configure(): void
    {
        config(['postiz.frontend_url' => 'https://dashboard.example.test', 'postiz.google_gmb_client_id' => 'app-id',
            'postiz.google_gmb_client_secret' => 'secret']);
        Http::preventStrayRequests();
    }

    private function connectFixtures(): array
    {
        return [
            self::TOKEN => Http::sequence()->push(['access_token' => 'original-access', 'refresh_token' => 'original-refresh', 'expires_in' => 3600])
                ->push(['access_token' => 'renewed-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 3600]),
            self::ACCOUNTS.'?pageSize=20&pageToken=next' => Http::response(['accounts' => [['name' => 'accounts/909']]]),
            self::ACCOUNTS.'?pageSize=20' => Http::response(['accounts' => [['name' => 'accounts/101']], 'nextPageToken' => 'next']),
            self::LOCATIONS.'accounts/909/locations?*' => Http::response(['locations' => []]),
            self::LOCATIONS.'accounts/101/locations?*' => Http::response(['locations' => [[
                'name' => 'locations/202', 'title' => 'Branch', 'languageCode' => 'fr',
                'storefrontAddress' => ['addressLines' => ['123 Main'], 'locality' => 'Paris', 'regionCode' => 'FR'],
            ]]]),
        ];
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', [
            'email' => $email, 'company' => 'Provider checks', 'provider' => 'LOCAL', 'password' => 'Local sample password',
        ])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function selectLocation(array $owner): string
    {
        $url = $this->getJson('/api/integrations/social/gmb', $owner)
            ->assertOk()->assertJsonPath('directConnect', false)->json('url');
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('https://dashboard.example.test/integrations/social/gmb', $params['redirect_uri']);
        $this->assertSame('https://www.googleapis.com/auth/business.manage', $params['scope']);

        return $this->postJson('/api/integrations/social-connect/gmb', ['state' => $params['state'], 'code' => 'oauth-code'], $owner)
            ->assertOk()->assertJsonPath('inBetweenSteps', true)->assertJsonPath('pages.0.id', '101-202')
            ->assertJsonPath('pages.0.address', '123 Main, Paris, FR')->json('id');
    }

    private function payload(string $channel, string $type, array $settings): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => $settings, 'value' => [['content' => '<p>Business update</p>']],
        ]]];
    }
}
