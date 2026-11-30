<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Mastodon implements Comments
{
    private const SCOPES = 'read:accounts write:statuses write:media';

    public function origin(): ?string
    {
        $origin = rtrim((string) config('postiz.mastodon_origin'), '/');
        $enabled = config('postiz.mastodon_client_id') && config('postiz.mastodon_client_secret') && config('postiz.frontend_url');

        return $enabled && preg_match('/\Ahttps:\/\/(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}\z/', $origin) ? $origin : null;
    }

    public function authorizationUrl(string $origin, string $state, string $verifier): string
    {
        return $origin.'/oauth/authorize?'.http_build_query([
            'client_id' => config('postiz.mastodon_client_id'), 'response_type' => 'code',
            'redirect_uri' => $this->callback(), 'scope' => self::SCOPES, 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(string $origin, string $code, string $verifier): array
    {
        $response = $this->client($origin)->asForm()->post('/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => config('postiz.mastodon_client_id'),
            'client_secret' => config('postiz.mastodon_client_secret'), 'redirect_uri' => $this->callback(),
            'scope' => self::SCOPES, 'code_verifier' => $verifier, 'code' => $code,
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new PublishException('Mastodon could not authorize the account. Start the connection again.');
        }
        $scope = $response->json('scope');
        if (! is_string($scope) || array_diff(explode(' ', self::SCOPES), preg_split('/\s+/', trim($scope)))) {
            throw new PublishException('Mastodon did not grant the required permissions.');
        }

        $profile = $this->client($origin)->withToken($token)->get('/api/v1/accounts/verify_credentials');
        $id = $profile->json('id');
        $handle = $profile->json('acct');
        if (! $profile->successful() || ! is_string($id) || ! preg_match('/\A[0-9]{1,32}\z/', $id)
            || ! is_string($handle) || $handle === '' || mb_strlen($handle) > 255) {
            throw new PublishException('Mastodon did not return a usable account profile.');
        }

        return ['account_id' => $this->accountId($origin, $id), 'handle' => $handle, 'access_token' => $token];
    }

    public function accountId(string $origin, string $id): string
    {
        return hash('sha256', $origin).':'.$id;
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS replies to the previous comment, or to the post for the first one.
        return $this->send($post, $previousId ?? $rootId);
    }

    public function commentAttachmentLimit(): int
    {
        return 4;
    }

    private function send(Post $post, ?string $replyTo): array
    {
        $origin = $this->origin();
        $connection = $post->connection;
        if (! $origin || ! $connection->canPublish() || $connection->service_origin !== $origin) {
            throw new PublishException('Reconnect the Mastodon account before publishing.', retryable: false);
        }
        if ($connection->publish_blocked_until?->isFuture()) {
            throw new PublishException('Mastodon is rate limiting this connection.', retryAfter: max(1, $connection->publish_blocked_until->timestamp - now()->timestamp));
        }

        // Mastodon only retains idempotency keys for an hour. Keep a margin for a slow outbound request.
        if ($post->provider_write_started_at?->lte(now()->subMinutes(55))) {
            throw new PublishException('Check Mastodon for this post before trying to publish it again. Its original request can no longer be safely retried.', retryable: false);
        }

        $client = $this->client($origin)->withToken($connection->access_token);
        $mediaIds = $post->attachments->map(function ($media) use ($client): string {
            $file = Storage::disk('local')->get($media->disk_path);
            if ($file === null) {
                throw new PublishException('An attached image is missing.', retryable: false);
            }

            $upload = (clone $client)->attach('file', $file, basename($media->disk_path), ['Content-Type' => $media->mime_type])
                ->post('/api/v2/media', ['description' => $media->pivot->alt ?? $media->alt ?? '']);
            $this->ensureSuccess($upload, 'Mastodon could not upload an image.');
            $id = $upload->json('id');
            if (! $id || ! is_string($id)) {
                throw new PublishException('Mastodon did not return an image receipt.');
            }
            if ($upload->status() === 202) {
                $processed = $client->get('/api/v1/media/'.rawurlencode($id));
                $this->ensureSuccess($processed, 'Mastodon could not process an image.');
                if (! $processed->json('url')) {
                    throw new PublishException('Mastodon is still processing an image.');
                }
            }

            return $id;
        })->all();

        DB::transaction(function () use ($post): void {
            $current = $post->newQuery()->lockForUpdate()->findOrFail($post->id);
            if ($current->state !== 'PUBLISHING' || $current->getRawOriginal('publish_started_at') !== $post->getRawOriginal('publish_started_at')) {
                throw new PublishException('Another request is reconciling this publication.');
            }
            if ($current->provider_write_started_at?->lte(now()->subMinutes(55))) {
                throw new PublishException('Check Mastodon for this post before retrying it.', retryable: false);
            }
            if ($current->provider_write_started_at === null) {
                $current->update(['provider_write_started_at' => now()]);
            }
        });
        $response = $client->withHeader('Idempotency-Key', $post->id)->post('/api/v1/statuses', [
            'status' => $post->content, 'media_ids' => $mediaIds, 'visibility' => 'public',
            ...($replyTo !== null ? ['in_reply_to_id' => $replyTo] : []),
        ]);
        $this->ensureSuccess($response, 'Mastodon could not confirm the post.');
        $id = $response->json('id');
        $url = $response->json('url');
        if (! is_string($id) || ! preg_match('/\A[0-9]{1,32}\z/', $id) || ! is_string($url) || ! str_starts_with($url, $origin.'/')) {
            throw new PublishException('Mastodon did not return a usable publication receipt.');
        }

        return ['id' => $id, 'url' => $url];
    }

    private function ensureSuccess(Response $response, string $message): void
    {
        if ($response->status() === 429) {
            $header = $response->header('Retry-After');
            $delay = ctype_digit($header) ? (int) $header : ((strtotime($header) ?: 0) - now()->timestamp);
            $delay = max($delay, (strtotime($response->header('X-RateLimit-Reset')) ?: 0) - now()->timestamp);
            throw new PublishException('Mastodon is rate limiting this connection.', retryAfter: max(60, min($delay, 604800)));
        }
        if ($response->status() === 401) {
            throw new PublishException('Reconnect the Mastodon account before publishing.', retryable: false);
        }
        if (! $response->successful()) {
            throw new PublishException($message, retryable: $response->serverError());
        }
    }

    private function callback(): string
    {
        return rtrim((string) config('postiz.frontend_url'), '/').'/integrations/social/mastodon';
    }

    private function client(string $origin): PendingRequest
    {
        return Http::baseUrl($origin)->acceptJson()->connectTimeout(4)->timeout(10)->withoutRedirecting();
    }
}
