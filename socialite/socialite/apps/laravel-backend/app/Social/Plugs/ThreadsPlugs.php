<?php

namespace App\Social\Plugs;

use App\Models\SocialConnection;
use App\Social\PublishException;
use App\Social\Threads;
use Illuminate\Http\Client\ConnectionException;

/** NestJS ThreadsProvider @Plug autoPlugPost. */
class ThreadsPlugs extends Threads implements ChannelPlugs
{
    use PlugActions;

    private const GRAPH = 'https://graph.threads.net/v1.0/';

    public function plugs(): array
    {
        return ['autoPlugPost' => ['identifier' => 'threads-autoPlugPost', 'every' => 21600, 'runs' => 3]];
    }

    public function internalPlugs(): array
    {
        return [];
    }

    /** Replies to the post with the plug text once it has the likes. */
    public function autoPlugPost(SocialConnection $channel, string $id, array $fields): bool
    {
        if (! preg_match('/\A[0-9]{1,30}\z/', $id)) {
            throw new PublishException('The Threads post id is not usable.', retryable: false);
        }
        $token = $this->token($this->carrier($channel));
        try {
            $insights = $this->read($this->client()->withToken($token)->get(self::GRAPH.$id.'/insights', ['metric' => 'likes']));
        } catch (ConnectionException) {
            throw new PublishException('Threads could not load the post statistics.');
        }
        $likes = collect($insights->json('data', []))->firstWhere('name', 'likes')['values'][0]['value'] ?? 0;
        if ((int) $likes < (int) ($fields['likesAmount'] ?? 0)) {
            return false;
        }

        $this->once($channel, __FUNCTION__, $id, function () use ($token, $id, $channel, $fields) {
            $container = $this->client()->withToken($token)->asForm()->post(self::GRAPH.'me/threads', [
                'media_type' => 'TEXT', 'text' => $this->plainText($fields['post'] ?? ''), 'reply_to_id' => $id,
            ]);
            $creation = $container->json('id');
            if (! $container->successful()) {
                return $container;
            }
            if (! is_string($creation) || ! preg_match('/\A[0-9]{1,30}\z/', $creation)) {
                throw new PublishException('Threads did not return a usable reply container.', retryable: false);
            }

            return $this->client()->withToken($token)->post(self::GRAPH.$channel->account_id.'/threads_publish?'.http_build_query(['creation_id' => $creation]));
        });

        return true;
    }
}
