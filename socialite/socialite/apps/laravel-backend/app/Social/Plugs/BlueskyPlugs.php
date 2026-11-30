<?php

namespace App\Social\Plugs;

use App\Models\SocialConnection;
use App\Social\Bluesky;
use App\Social\BlueskyException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;

/**
 * NestJS BlueskyProvider @Plug autoRepostPost / autoPlugPost. Like NestJS both
 * return true whether or not the likes were reached, so they run once.
 */
class BlueskyPlugs extends Bluesky implements ChannelPlugs
{
    use PlugActions;

    public function name(): string
    {
        return 'Bluesky';
    }

    public function plugs(): array
    {
        return [
            'autoRepostPost' => ['identifier' => 'bluesky-autoRepostPost', 'every' => 21600, 'runs' => 3],
            'autoPlugPost' => ['identifier' => 'bluesky-autoPlugPost', 'every' => 21600, 'runs' => 3],
        ];
    }

    public function internalPlugs(): array
    {
        return [];
    }

    public function autoRepostPost(SocialConnection $channel, string $id, array $fields): bool
    {
        [$client, $session, $post] = $this->thread($channel, $id);
        if (($post['likeCount'] ?? 0) >= (int) ($fields['likesAmount'] ?? 0)) {
            $this->once($channel, __FUNCTION__, $id, fn () => $client->post('com.atproto.repo.createRecord', [
                'repo' => $session['did'], 'collection' => 'app.bsky.feed.repost',
                'record' => ['$type' => 'app.bsky.feed.repost', 'subject' => ['uri' => $post['uri'], 'cid' => $post['cid']], 'createdAt' => now()->toISOString()],
            ]));
        }

        return true;
    }

    public function autoPlugPost(SocialConnection $channel, string $id, array $fields): bool
    {
        [$client, $session, $post] = $this->thread($channel, $id);
        if (($post['likeCount'] ?? 0) >= (int) ($fields['likesAmount'] ?? 0)) {
            $parent = ['uri' => $post['uri'], 'cid' => $post['cid']];
            $this->once($channel, __FUNCTION__, $id, fn () => $client->post('com.atproto.repo.createRecord', [
                'repo' => $session['did'], 'collection' => self::COLLECTION,
                'record' => [
                    '$type' => self::COLLECTION, 'text' => $this->plainText($fields['post'] ?? ''),
                    'createdAt' => now()->toISOString(), 'reply' => ['root' => $parent, 'parent' => $parent],
                ],
            ]));
        }

        return true;
    }

    /** @return array{0: PendingRequest, 1: array, 2: array} */
    private function thread(SocialConnection $channel, string $id): array
    {
        if (! preg_match('#\Aat://did:[a-z0-9]+:[a-zA-Z0-9._:%-]{1,110}/app\.bsky\.feed\.post/[a-zA-Z0-9._:~-]{1,512}\z#', $id)) {
            throw new BlueskyException('The Bluesky post id is not usable.', retryable: false);
        }
        $session = $this->session($channel);
        $client = $this->client($session['pds'])->withToken($session['accessJwt']);
        try {
            $post = $this->read($client->get('app.bsky.feed.getPostThread', ['uri' => $id, 'depth' => 0]))->json('thread.post');
        } catch (ConnectionException) {
            throw new BlueskyException('Bluesky could not load the post statistics.');
        }
        if (! is_array($post) || ! is_string($post['uri'] ?? null) || ! is_string($post['cid'] ?? null)) {
            throw new BlueskyException('Bluesky did not return the post.', retryable: false);
        }

        return [$client, $session, $post];
    }
}
