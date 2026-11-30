<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

abstract class DirectChannel
{
    abstract public function name(): string;

    abstract public function fields(): array;

    abstract public function rules(): array;

    abstract public function connect(array $credentials): array;

    abstract public function publish(Post $post): array;

    public function enabled(): bool
    {
        return true;
    }

    public function supportsAttachments(): bool
    {
        return true;
    }

    public function requiresVideo(): bool
    {
        return false;
    }

    public function attachmentError(int $count): ?string
    {
        return null;
    }

    /** Whether sessions die unless refreshCredentials() renews them before they expire. */
    public function needsProactiveRefresh(): bool
    {
        return false;
    }

    /** Renews the channel's session now. False when the provider has nothing to renew. */
    public function refreshCredentials(SocialConnection $channel, int $withinSeconds = 3600): bool
    {
        return false;
    }

    protected function client(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(20);
    }

    protected function token(Post $post): string
    {
        if (! $post->connection->canPublish()) {
            throw new PublishException('Reconnect the '.$this->name().' channel before publishing.', retryable: false);
        }

        return $post->connection->access_token;
    }

    protected function image(Media $media): string
    {
        $bytes = Storage::disk('local')->get($media->disk_path);
        if ($bytes === null) {
            throw new PublishException('An image is missing from local storage.', retryable: false);
        }

        return $bytes;
    }

    protected function write(Post $post, callable $send): Response
    {
        // A lost receipt cannot be reconciled through these APIs. A durable
        // marker prevents both a worker retry and a manual retry from reposting.
        $claim = $this->writeClaim($post);
        $started = $this->authorizedWriteClaim($post)->whereNull('provider_write_started_at')->update(['provider_write_started_at' => now()]);
        if ($started !== 1) {
            throw new PublishException('Check '.$this->name().' for this post before sending it again.', retryable: false);
        }

        try {
            $response = $send();
        } catch (ConnectionException) {
            throw new PublishException($this->name().' did not confirm the post. Check the channel before sending it again.', retryable: false);
        }

        if (in_array($response->status(), [400, 401, 403, 404, 422, 429], true)) {
            $claim->update(['provider_write_started_at' => null]);
        }
        if ($response->status() === 429) {
            $delay = $response->json('parameters.retry_after') ?? $response->json('retry_after') ?? $response->header('Retry-After');
            throw new PublishException($this->name().' is rate limiting this channel.', retryAfter: is_numeric($delay) ? max(1, min(86400, (int) ceil((float) $delay))) : 60);
        }
        if ($response->status() === 401) {
            // Nothing was published: renewing the token and trying again may succeed.
            throw new PublishException($this->name().' refused the channel authorization. Reconnect the channel.', retryable: false, refresh: true);
        }
        if ($response->clientError()) {
            throw new PublishException($this->name().' rejected the post. Check channel permissions and content.', retryable: false);
        }
        if (! $response->successful()) {
            throw new PublishException($this->name().' did not confirm the post. Check the channel before sending it again.', retryable: false);
        }

        return $response;
    }

    protected function writeClaim(Post $post): Builder
    {
        return Post::query()->whereKey($post->id)->where('state', 'PUBLISHING')
            ->where('publish_started_at', $post->getRawOriginal('publish_started_at'));
    }

    protected function authorizedWriteClaim(Post $post): Builder
    {
        return $this->writeClaim($post)->whereHas('connection', fn (Builder $connection) => $connection
            ->where('disabled', false)->whereNotNull('access_token')
            ->where('credential_version', $post->connection->credential_version));
    }
}
