<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class SelfHostedPublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_wordpress_requires_a_configured_site_and_publishes_with_existing_media_and_taxonomies(): void
    {
        $owner = $this->account('wordpress@example.test');
        $this->getJson('/api/integrations/social/wordpress', $owner)->assertNotFound();
        $site = 'https://blog.example.test/wp';
        config(['postiz.wordpress_site_urls' => $site.'/']);
        Http::preventStrayRequests();
        Http::fake([
            $site.'/wp-json/wp/v2/users/me?*' => Http::response(['id' => 28, 'name' => 'Editor', 'capabilities' => ['publish_posts' => true]]),
            $site.'/wp-json/wp/v2/posts' => Http::response(['id' => 55, 'status' => 'publish', 'link' => $site.'/example'], 201),
        ]);
        $state = $this->getJson('/api/integrations/social/wordpress', $owner)->assertOk()->json('url');
        $credentials = ['state' => $state, 'username' => 'editor', 'password' => 'fixture application password'];
        $this->postJson('/api/integrations/social-connect/wordpress', $credentials + ['url' => 'https://other.example.test'], $owner)->assertUnprocessable();
        Http::assertNothingSent();
        $channel = $this->connect($owner, 'wordpress', $site);
        $this->postJson('/api/posts', $this->payload($channel, 'now', [
            'title' => 'WordPress example', 'categories' => '3, 7', 'tags' => [8], 'featured_media' => 99,
        ]), $owner)->assertOk()->assertJsonPath('0.releaseURL', $site.'/example');
        Http::assertSent(fn (Request $request) => $request->url() === $site.'/wp-json/wp/v2/posts'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('editor:fixture application password'))
            && $request['categories'] === [3, 7] && $request['tags'] === [8] && $request['featured_media'] === 99
            && str_contains($request['content'], '<strong>fixture</strong>'));
    }

    public function test_listmonk_recovers_an_acknowledgement_loss_without_recreating_or_restarting_the_campaign(): void
    {
        $this->freezeSecond();
        $site = 'https://newsletters.example.test';
        config(['postiz.listmonk_site_urls' => $site]);
        Http::preventStrayRequests();
        Http::fake([
            $site.'/api/lists?*' => Http::response(['data' => ['results' => [['id' => 4, 'name' => 'Subscribers']]]]),
            $site.'/api/campaigns' => Http::response(['data' => ['id' => 17, 'status' => 'draft']]),
            $site.'/api/campaigns/17/status' => Http::response([], 503),
            $site.'/api/campaigns/17' => Http::response(['data' => ['id' => 17, 'status' => 'running']]),
        ]);
        $owner = $this->account('listmonk@example.test');
        $channel = $this->connect($owner, 'listmonk', $site);
        $payload = $this->payload($channel, 'schedule', ['title' => 'Newsletter']) + ['date' => now()->addMinute()->toISOString()];
        $this->postJson('/api/posts/valid', $payload, $owner)->assertOk()->assertJsonPath('0.valid', false);
        $this->postJson('/api/posts', $payload, $owner)->assertUnprocessable();
        $payload['posts'][0]['settings'] += ['lists' => '4, 12', 'template' => 5];
        $id = $this->postJson('/api/posts', $payload, $owner)->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->travel(2)->minutes();
        $worker = app(ScheduledPublishing::class);
        $this->assertSame('retry', $worker->run($id));
        $this->assertSame('17', Post::findOrFail($id)->release_id);
        $this->travelTo(ScheduledPublishJob::findOrFail($id)->available_at);
        $this->assertSame('published', $worker->run($id));
        $this->assertDatabaseHas('posts', ['id' => $id, 'state' => 'PUBLISHED', 'release_url' => $site.'/api/campaigns/17/preview']);
        $creates = Http::recorded(fn (Request $request) => $request->url() === $site.'/api/campaigns' && $request->method() === 'POST');
        $starts = Http::recorded(fn (Request $request) => $request->url() === $site.'/api/campaigns/17/status' && $request->method() === 'PUT');
        $this->assertCount(1, $creates);
        $this->assertCount(1, $starts);
        [$request] = $creates->first();
        $this->assertSame([4, 12], $request['lists']);
        $this->assertSame(5, $request['template_id']);
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', ['email' => $email, 'company' => 'Hosted publishing', 'provider' => 'LOCAL', 'password' => 'Local sample password'])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function connect(array $owner, string $provider, string $site): string
    {
        $state = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->json('url');

        return $this->postJson('/api/integrations/social-connect/'.$provider, [
            'state' => $state, 'url' => $site, 'username' => 'editor', 'password' => 'fixture application password',
        ], $owner)->assertOk()->json('id');
    }

    private function payload(string $channel, string $type, array $settings): array
    {
        return ['type' => $type, 'posts' => [[
            'integration' => ['id' => $channel], 'settings' => $settings, 'value' => [['content' => '<p>A <strong>fixture</strong>.</p>']],
        ]]];
    }
}
