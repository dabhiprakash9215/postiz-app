<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

abstract class InstagramChannel extends OAuthChannel implements Comments
{
    public function __construct(private InstagramMedia $media) {}

    abstract protected function graph(string $path): string;

    public function enabled(): bool
    {
        return $this->media->base() !== null && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function attachmentError(int $count): ?string
    {
        return $count === 0 ? 'Attach at least one image for Instagram.' : $this->mediaConfigurationError();
    }

    private function mediaConfigurationError(): ?string
    {
        if (! extension_loaded('gd')) {
            return 'Enable PHP GD on the server to publish Instagram images.';
        }

        return $this->media->base() === null
            ? 'Set INSTAGRAM_MEDIA_URL to the public HTTPS origin serving the Instagram media endpoint.'
            : null;
    }

    public function publish(Post $post): array
    {
        if ($error = $this->mediaConfigurationError()) {
            throw new PublishException($error, retryable: false);
        }
        if (! $this->enabled()) {
            throw new PublishException('Instagram publishing is unavailable in the server configuration.', retryable: false);
        }
        if ($post->provider_write_started_at !== null) {
            throw new PublishException('Check Instagram for this post before sending it again.', retryable: false);
        }
        if ($post->attachments->isEmpty() || $post->attachments->contains(fn (Media $media) => ! $this->media->compatible($media))) {
            throw new PublishException('Instagram requires images between 4:5 and 1.91:1 with up to 12 megapixels each.', retryable: false);
        }
        $client = $this->client()->withToken($this->token($post));
        $account = rawurlencode($post->connection->account_id);
        $key = 'postiz:instagram:'.$post->id.':'.$post->connection->credential_version;
        $carousel = $post->attachments->count() > 1;
        $children = $post->attachments->map(function (Media $image) use ($post, $client, $account, $carousel, $key): string {
            $cacheKey = $key.':'.$image->id;
            $container = Cache::remember($cacheKey, now()->addHours(6), fn () => $this->container($client, $account, array_filter([
                'image_url' => $this->media->url($post, $image), 'alt_text' => mb_substr($image->pivot->alt ?? $image->alt ?? '', 0, 1000),
                ...($carousel ? ['is_carousel_item' => 'true'] : ['caption' => $post->content]),
            ], static fn (string $value): bool => $value !== '')));
            $this->ready($client, $container, $cacheKey);

            return $container;
        })->all();
        $container = $children[0];
        if ($carousel) {
            $parentKey = $key.':carousel:'.hash('sha256', implode(',', $children));
            $container = Cache::remember($parentKey, now()->addHours(6), fn () => $this->container($client, $account, [
                'media_type' => 'CAROUSEL', 'children' => implode(',', $children), 'caption' => $post->content,
            ]));
            $this->ready($client, $container, $parentKey);
        }

        $result = $this->write($post, fn () => (clone $client)->asForm()->post($this->graph($account.'/media_publish'), ['creation_id' => $container]));
        $id = $this->id($result->json('id'));

        return ['id' => $id, 'url' => $this->permalink($client, $id)];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        if (! $this->enabled()) {
            throw new PublishException('Instagram publishing is unavailable in the server configuration.', retryable: false);
        }
        if ($post->attachments->isNotEmpty()) {
            throw new PublishException('Instagram comments support text only.', retryable: false);
        }
        // NestJS comments on the published post itself, never on the previous comment.
        $root = $this->id($rootId);
        $client = $this->client()->withToken($this->token($post));
        $result = $this->write($post, fn () => (clone $client)->asForm()->post($this->graph($root.'/comments'), ['message' => $post->content]));

        return ['id' => $this->id($result->json('id')), 'url' => $this->permalink($client, $root)];
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function permalink(PendingRequest $client, string $id): ?string
    {
        $link = null;
        try {
            $receipt = (clone $client)->timeout(5)->get($this->graph($id), ['fields' => 'permalink']);
            $link = $receipt->successful() ? $receipt->json('permalink') : null;
        } catch (ConnectionException) {
            // Publication is already confirmed by its ID.
        }

        return is_string($link) && strlen($link) <= 255 && preg_match('~\Ahttps://(?:www\.)?instagram\.com/~', $link) ? $link : null;
    }

    private function container(PendingRequest $client, string $account, array $parameters): string
    {
        $response = (clone $client)->asForm()->post($this->graph($account.'/media'), $parameters);
        $this->check($response);

        return $this->id($response->json('id'));
    }

    private function ready(PendingRequest $client, string $id, string $key): void
    {
        $response = (clone $client)->get($this->graph($id), ['fields' => 'status_code']);
        $this->check($response);
        match ($response->json('status_code')) {
            'FINISHED' => null,
            'IN_PROGRESS' => throw new PublishException('Instagram is still processing the image. Retry the saved post shortly.', pending: true),
            'EXPIRED' => $this->expired($key),
            default => throw new PublishException('Instagram could not process the image. Check the image or its configured URL.', retryable: false),
        };
    }

    private function expired(string $key): never
    {
        Cache::forget($key);

        throw new PublishException('The Instagram image expired. Retry the saved post.');
    }

    protected function id(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A[0-9]{1,30}\z/', $value)) {
            throw new PublishException('Instagram did not return a usable media ID.', retryable: false);
        }

        return $value;
    }

    private function check(Response $response): void
    {
        if (! $response->successful()) {
            throw new PublishException('Instagram rejected the image request.', retryable: $response->serverError() || $response->status() === 429);
        }
    }
}
