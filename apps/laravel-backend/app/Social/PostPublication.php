<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\ConnectionException;

class PostPublication
{
    public function __construct(private Bluesky $bluesky, private Mastodon $mastodon, private DirectChannels $directChannels) {}

    public function reserve(Post $post): bool
    {
        $retry = $post->record_key !== null;
        $post->update([
            'state' => 'PUBLISHING', 'record_key' => $post->record_key ?? $this->recordKey(),
            'publish_started_at' => now(), 'last_error' => null,
        ]);

        return $retry;
    }

    public function attempt(Post $post, bool $retry): array
    {
        try {
            $post->load('connection', 'attachments');
            $receipt = match ($post->connection->provider) {
                'bluesky' => $this->bluesky->publish($post, $retry),
                'mastodon' => $this->mastodon->publish($post),
                default => $this->directChannels->find($post->connection->provider)?->publish($post)
                    ?? throw new PublishException('The post uses an unsupported provider.', retryable: false),
            };

            return ['receipt' => $receipt];
        } catch (PublishException $exception) {
            if ($exception->retryAfter > 0) {
                $until = now()->addSeconds($exception->retryAfter);
                SocialConnection::query()->whereKey($post->social_connection_id)
                    ->where(function ($connection) use ($until): void {
                        $connection->whereNull('publish_blocked_until')->orWhere('publish_blocked_until', '<', $until);
                    })->update(['publish_blocked_until' => $until]);
            }

            return ['error' => $exception->getMessage(), 'retryable' => $exception->retryable, 'retryAfter' => $exception->retryAfter];
        } catch (ConnectionException) {
            return ['error' => 'The provider could not be reached. Retry this saved post.', 'retryable' => true, 'retryAfter' => 0];
        }
    }

    public function published(array $receipt): array
    {
        $delivered = $receipt['inbox_delivered'] ?? false;

        return [
            'state' => $delivered ? Post::INBOX_DELIVERED : 'PUBLISHED', 'published_at' => $delivered ? null : now(), 'last_error' => null,
            'release_id' => $receipt['id'], 'release_url' => $receipt['url'], 'provider_upload_session' => null,
        ];
    }

    private function recordKey(): string
    {
        // AT Protocol TID, using microseconds and a 10-bit clock identifier.
        $value = ((int) (microtime(true) * 1_000_000) << 10) | random_int(0, 1023);
        $alphabet = '234567abcdefghijklmnopqrstuvwxyz';
        $key = '';
        for ($digit = 0; $digit < 13; $digit++) {
            $key = $alphabet[$value & 31].$key;
            $value >>= 5;
        }

        return $key;
    }
}
