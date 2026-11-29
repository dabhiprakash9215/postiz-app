<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Social\ScheduledPublishing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class ArticlePublishingTest extends TestCase
{
    use DatabaseTransactions;

    public function test_devto_keeps_article_settings_and_markdown_through_draft_and_publish(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://dev.to/api/users/me' => Http::response(['id' => 123, 'username' => 'article-test']),
            'https://dev.to/api/articles' => Http::response(['id' => 432, 'url' => 'https://dev.to/article-test/example'], 201),
        ]);
        $owner = $this->account('devto@example.test');
        $channel = $this->connect($owner, 'devto', ['apiKey' => 'devto-fixture-key']);
        $draft = $this->payload($channel, 'draft', '<h2>Draft heading</h2><p><strong>Example</strong> with a <a href="https://example.test/link">link</a>.</p>');
        $id = $this->postJson('/api/posts', $draft, $owner)->assertOk()->json('0.id');
        $this->putJson('/api/posts/'.$id.'/date', ['date' => now()->addHour()->toISOString(), 'action' => 'schedule'], $owner)->assertUnprocessable();
        $draft['posts'][0]['settings'] = ['title' => 'Article title', 'tags' => 'PHP, Laravel', 'canonical' => 'https://example.test/article', 'cover' => 'https://example.test/image.png'];
        $this->postJson('/api/posts', $draft, $owner)->assertOk()->assertJsonPath('0.id', $id);
        $article = $this->getJson('/api/posts/'.$id, $owner)->assertOk()->assertJsonPath('settings.tags', 'PHP, Laravel');
        $this->assertStringContainsString('<strong>Example</strong>', $article->json('posts.0.content'));
        $draft['type'] = 'now';
        $this->postJson('/api/posts', $draft, $owner)->assertOk()->assertJsonPath('0.releaseId', '432');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://dev.to/api/articles'
            && $request->hasHeader('api-key', 'devto-fixture-key')
            && $request['article']['tags'] === 'php,laravel'
            && $request['article']['canonical_url'] === 'https://example.test/article'
            && str_contains($request['article']['body_markdown'], '**Example** with a [link](https://example.test/link)'));
    }

    public function test_hashnode_verifies_publication_membership_and_schedules_the_public_api_article(): void
    {
        $this->freezeSecond();
        $publication = '60fa3cfe1fa0123456789abc';
        Http::preventStrayRequests();
        Http::fake(['https://gql-beta.hashnode.com/' => function (Request $request) use ($publication) {
            if (str_starts_with($request['query'], 'mutation')) {
                return Http::response(['data' => ['publishPost' => ['post' => ['id' => 'hashnode-post-123', 'url' => 'https://example.hashnode.dev/example']]]]);
            }

            return Http::response(['data' => ['me' => ['publications' => $request['variables']['after'] === 'next'
                ? ['edges' => [['node' => ['id' => $publication, 'title' => 'Test publication']]], 'pageInfo' => ['hasNextPage' => false]]
                : ['edges' => [], 'pageInfo' => ['hasNextPage' => true, 'endCursor' => 'next']]]]]);
        }]);
        $owner = $this->account('hashnode@example.test');
        $state = $this->getJson('/api/integrations/social/hashnode', $owner)->assertOk()->json('url');
        $this->postJson('/api/integrations/social-connect/hashnode', ['state' => $state, 'publication' => str_repeat('a', 24), 'apiKey' => 'hashnode-fixture-key'], $owner)->assertUnprocessable();
        $channel = $this->connect($owner, 'hashnode', ['apiKey' => 'hashnode-fixture-key', 'publication' => $publication]);
        $key = $this->getJson('/api/user/self', $owner)->assertOk()->json('publicApi');
        $markdown = "## Example\n\n`<div>` stays as Markdown.";
        $payload = $this->payload($channel, 'schedule', $markdown) + ['date' => now()->addMinute()->toISOString()];
        $payload['posts'][0]['settings'] = ['title' => 'Hashnode article', 'subtitle' => 'Subtitle', 'tags' => ['php', 'open-source']];
        $post = $this->postJson('/api/public/v1/posts', $payload, ['Authorization' => $key])->assertOk()->assertJsonPath('0.state', 'QUEUE')->json('0.id');
        $this->assertSame($markdown, Post::findOrFail($post)->content);
        $this->travel(2)->minutes();
        $this->assertSame('published', app(ScheduledPublishing::class)->run($post));
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer hashnode-fixture-key')
            && str_starts_with($request['query'], 'mutation') && $request['variables']['input']['publicationId'] === $publication
            && $request['variables']['input']['tags'] === [['slug' => 'php'], ['slug' => 'open-source']]
            && $request['variables']['input']['contentMarkdown'] === $markdown);
    }

    private function account(string $email): array
    {
        $response = $this->postJson('/api/auth/register', ['email' => $email, 'company' => 'Article tests', 'provider' => 'LOCAL', 'password' => 'Local sample password'])->assertOk();

        return ['auth' => $response->getCookie('auth', false)->getValue()];
    }

    private function connect(array $owner, string $provider, array $credentials): string
    {
        $state = $this->getJson('/api/integrations/social/'.$provider, $owner)->assertOk()->json('url');

        return $this->postJson('/api/integrations/social-connect/'.$provider, ['state' => $state] + $credentials, $owner)->assertOk()->json('id');
    }

    private function payload(string $channel, string $type, string $body): array
    {
        return ['type' => $type, 'posts' => [[
            'group' => 'ArticleFixture', 'integration' => ['id' => $channel], 'value' => [['content' => $body]],
        ]]];
    }
}
