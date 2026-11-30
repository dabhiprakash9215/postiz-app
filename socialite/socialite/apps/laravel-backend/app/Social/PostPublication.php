<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Orchestration\Workflows;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

class PostPublication
{
    private const FORCE_RENEWAL = 315360000;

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
            $receipt = $post->parent_post_id !== null ? $this->comment($post) : match ($post->connection->provider) {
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
            if ($exception->refresh) {
                return $this->renewAfterRefusal($post, $exception);
            }
            if ($exception->disconnect) {
                $this->disconnect($post->connection, $exception->getMessage());
            }

            return [
                'error' => $exception->getMessage(), 'retryable' => $exception->retryable && ! $exception->disconnect,
                'retryAfter' => $exception->retryAfter, 'pending' => $exception->pending,
            ];
        } catch (ConnectionException) {
            return ['error' => 'The provider could not be reached. Retry this saved post.', 'retryable' => true, 'retryAfter' => 0];
        }
    }

    /**
     * The provider refused the access token while nothing was published:
     * renew it and let the scheduler run the post again, or mark the channel
     * for a reconnect when it cannot be renewed (NestJS refreshTokenWithCause).
     */
    private function renewAfterRefusal(Post $post, PublishException $refusal): array
    {
        $adapter = $this->directChannels->find($post->connection->provider);
        try {
            // A window longer than any token lifetime forces the renewal.
            $renewed = $adapter?->refreshCredentials($post->connection->fresh(), self::FORCE_RENEWAL) ?? false;
        } catch (PublishException $exception) {
            if ($exception->retryable) {
                return ['error' => $exception->getMessage(), 'retryable' => true, 'retryAfter' => $exception->retryAfter, 'pending' => false];
            }
            $renewed = false;
        } catch (ConnectionException) {
            return ['error' => 'The provider could not be reached. Retry this saved post.', 'retryable' => true, 'retryAfter' => 0, 'pending' => false];
        }
        if (! $renewed) {
            $this->disconnect($post->connection, $refusal->getMessage());

            return ['error' => $refusal->getMessage(), 'retryable' => false, 'retryAfter' => 0, 'pending' => false];
        }

        return ['error' => 'The channel authorization was renewed. Publishing again.', 'retryable' => true, 'retryAfter' => 0, 'pending' => false];
    }

    public function published(array $receipt): array
    {
        $delivered = $receipt['inbox_delivered'] ?? false;

        return [
            'state' => $delivered ? Post::INBOX_DELIVERED : 'PUBLISHED', 'published_at' => $delivered ? null : now(), 'last_error' => null,
            'release_id' => $receipt['id'], 'release_url' => $receipt['url'], 'provider_upload_session' => null,
        ];
    }

    /** The adapter that publishes the comments of a provider, or null when only the first value is published. */
    public function comments(string $provider): ?Comments
    {
        $adapter = match ($provider) {
            'bluesky' => $this->bluesky,
            'mastodon' => $this->mastodon,
            default => $this->directChannels->find($provider),
        };

        return $adapter instanceof Comments ? $adapter : null;
    }

    /**
     * Marks the channel as needing a reconnect (NestJS refreshNeeded after a
     * Disconnect error) and records the event once, in one transaction.
     */
    public function disconnect(SocialConnection $channel, string $reason): void
    {
        DB::transaction(function () use ($channel, $reason): void {
            $marked = SocialConnection::query()->whereKey($channel->id)->where('refresh_needed', false)
                ->where('credential_version', $channel->credential_version)->update(['refresh_needed' => true]);
            if ($marked === 1) {
                Workflows::emit(Workflows::CHANNEL_DISCONNECTED, [
                    'social_connection_id' => $channel->id, 'organization_id' => $channel->organization_id, 'reason' => $reason,
                ]);
            }
        }, attempts: 3);
    }

    private function comment(Post $post): array
    {
        $adapter = $this->comments($post->connection->provider)
            ?? throw new PublishException('This channel publishes only the first value of a post.', retryable: false);
        // NestJS postComment(rootPostId, lastPostId): the first comment has no previous comment.
        $ancestors = $post->ancestors();
        $root = $ancestors->first();
        $previous = $ancestors->count() > 1 ? $ancestors->last() : null;
        if (! $root?->publicationComplete() || ! is_string($root->release_id) || ($previous && ! is_string($previous->release_id))) {
            throw new PublishException('The post this comment replies to was not published.', retryable: false);
        }

        return $adapter->comment($post, $root->release_id, $previous?->release_id);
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
