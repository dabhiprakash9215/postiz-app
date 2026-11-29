<?php

namespace App\Social;

use App\Models\Post;

class Hashnode extends ArticleChannel
{
    private const API = 'https://gql-beta.hashnode.com/';

    public function name(): string
    {
        return 'Hashnode';
    }

    protected function settingsRules(): array
    {
        return parent::settingsRules() + ['settings.subtitle' => ['nullable', 'string', 'max:200']];
    }

    public function fields(): array
    {
        return [...parent::fields(), [
            'key' => 'publication', 'label' => 'Publication ID', 'type' => 'text', 'validation' => '/^[a-fA-F0-9]{24}$/',
            'hint' => 'Use the publication ID from your Hashnode dashboard.',
        ]];
    }

    public function rules(): array
    {
        return parent::rules() + ['publication' => ['required', 'regex:/\A[a-fA-F0-9]{24}\z/']];
    }

    public function connect(array $credentials): array
    {
        $key = $credentials['apiKey'];
        $id = strtolower($credentials['publication']);
        $after = null;
        $seen = [];
        do {
            $response = $this->client()->withToken($key)->post(self::API, [
                'query' => 'query PostizPublications($after: String) { me { publications(first: 20, after: $after) { edges { node { id title } } pageInfo { hasNextPage endCursor } } } }',
                'variables' => ['after' => $after],
            ]);
            $list = $response->json('data.me.publications');
            if (! $response->successful() || $response->json('errors') || ! is_array($list['edges'] ?? null)) {
                throw new PublishException('Hashnode could not verify this token and publication.', retryable: false);
            }
            foreach ($list['edges'] as $edge) {
                $publication = $edge['node'] ?? [];
                if (($publication['id'] ?? null) === $id && is_string($publication['title'] ?? null)) {
                    return ['account_id' => $id, 'handle' => $publication['title'], 'access_token' => $key];
                }
            }
            $after = ($list['pageInfo']['hasNextPage'] ?? false) ? ($list['pageInfo']['endCursor'] ?? null) : null;
            if (! is_string($after) || $after === '' || isset($seen[$after])) {
                break;
            }
            $seen[$after] = true;
        } while (true);

        throw new PublishException('The selected publication is unavailable to this Hashnode account.', retryable: false);
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings;
        $input = array_filter([
            'publicationId' => $post->connection->account_id, 'title' => $settings['title'], 'contentMarkdown' => $post->content,
            'subtitle' => $settings['subtitle'] ?? null, 'coverImage' => $settings['cover'] ?? null,
            'originalArticleURL' => $settings['canonical'] ?? null,
            'tags' => array_map(static fn (string $slug): array => ['slug' => strtolower($slug)], $settings['tags'] ?? []),
        ], static fn ($value): bool => $value !== null && $value !== '' && $value !== []);
        $client = $this->client()->withToken($this->token($post));
        $response = $this->write($post, fn () => $client->post(self::API, [
            'query' => 'mutation PostizPublishArticle($input: PublishPostInput!) { publishPost(input: $input) { post { id url } } }',
            'variables' => ['input' => $input],
        ]));
        $published = $response->json('data.publishPost.post');
        if (! is_array($published)) {
            throw new PublishException('Hashnode did not confirm publication. Check the publication plan and publishing rights.', retryable: false);
        }

        return $this->receipt($published['id'] ?? null, $published['url'] ?? null);
    }
}
