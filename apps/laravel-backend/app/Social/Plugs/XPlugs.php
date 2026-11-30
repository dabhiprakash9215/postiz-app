<?php

namespace App\Social\Plugs;

use App\Models\SocialConnection;
use App\Social\PublishException;
use App\Social\X;
use Illuminate\Http\Client\ConnectionException;

/** NestJS XProvider @Plug autoRepostPost / autoPlugPost and @PostPlug repostPostUsers. */
class XPlugs extends X implements ChannelPlugs
{
    use PlugActions;

    private const API = 'https://api.x.com/2/';

    public function plugs(): array
    {
        if (config('plugs.disable_x_analytics')) {
            return [];
        }

        return [
            'autoRepostPost' => ['identifier' => 'x-autoRepostPost', 'every' => 21600, 'runs' => 3],
            'autoPlugPost' => ['identifier' => 'x-autoPlugPost', 'every' => 21600, 'runs' => 3],
        ];
    }

    public function internalPlugs(): array
    {
        return ['x-repost-post-users' => 'repostPostUsers'];
    }

    /** Reposts the post from the same account once it has the likes. */
    public function autoRepostPost(SocialConnection $channel, string $id, array $fields): bool
    {
        $token = $this->accessToken($channel);
        if ($this->likes($token, $id) < (int) ($fields['likesAmount'] ?? 0)) {
            return false;
        }
        $this->once($channel, __FUNCTION__, $id, fn () => $this->client()->withToken($token)
            ->post(self::API.'users/'.$channel->account_id.'/retweets', ['tweet_id' => $id]));

        return true;
    }

    /** Replies to the post with the plug text once it has the likes. */
    public function autoPlugPost(SocialConnection $channel, string $id, array $fields): bool
    {
        $token = $this->accessToken($channel);
        if ($this->likes($token, $id) < (int) ($fields['likesAmount'] ?? 0)) {
            return false;
        }
        $this->once($channel, __FUNCTION__, $id, fn () => $this->client()->withToken($token)->post(self::API.'tweets', [
            'text' => $this->plainText($fields['post'] ?? ''), 'reply' => ['in_reply_to_tweet_id' => $id],
        ]));

        return true;
    }

    /** Another X account of the organization reposts the post. Errors of the repost are ignored, like NestJS. */
    public function repostPostUsers(SocialConnection $channel, SocialConnection $original, string $id, array $information): void
    {
        $this->postId($id);
        $token = $this->accessToken($channel);
        try {
            $this->once($channel, __FUNCTION__, $id, fn () => $this->client()->withToken($token)
                ->post(self::API.'users/'.$channel->account_id.'/retweets', ['tweet_id' => $id]));
        } catch (PublishException) {
            // nothing, the post stays published without this repost
        }
    }

    private function likes(string $token, string $id): int
    {
        $this->postId($id);
        try {
            $response = $this->read($this->client()->withToken($token)->get(self::API.'tweets/'.$id.'/liking_users'));
        } catch (ConnectionException) {
            throw new PublishException('X could not load the post statistics.');
        }

        return (int) $response->json('meta.result_count', 0);
    }

    private function postId(string $id): void
    {
        if (! preg_match('/\A[0-9]{1,30}\z/', $id)) {
            throw new PublishException('The X post id is not usable.', retryable: false);
        }
    }

    private function accessToken(SocialConnection $channel): string
    {
        return $this->refreshableConnectionToken($channel, fn (string $refresh) => $this->renew($refresh));
    }
}
