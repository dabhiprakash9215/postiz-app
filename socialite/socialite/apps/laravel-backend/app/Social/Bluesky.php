<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class Bluesky implements Comments
{
    public const COLLECTION = 'app.bsky.feed.post';

    public const SERVICE = 'https://bsky.social';

    public function signIn(string $identifier, string $password): array
    {
        $response = $this->client()->post('com.atproto.server.createSession', [
            'identifier' => ltrim(trim($identifier), '@'),
            'password' => $password,
        ]);
        $this->checkRateLimit($response);
        if ($response->clientError()) {
            throw new BlueskyException('Check your Bluesky handle and app password.', retryable: false);
        }
        return $this->parseSession($response);
    }

    public function sessionAttributes(array $session): array
    {
        $claims = explode('.', $session['accessJwt']);
        $encoded = strtr($claims[1] ?? '', '-_', '+/');
        $decoded = base64_decode($encoded, true);
        $expiry = $decoded === false ? null : (json_decode($decoded, true)['exp'] ?? null);
        $validExpiry = is_int($expiry) && $expiry > now()->timestamp && $expiry <= now()->addDay()->timestamp;

        return [
            'pds_endpoint' => $session['pds'],
            'access_token' => $validExpiry ? $session['accessJwt'] : null,
            'access_expires_at' => $validExpiry ? Carbon::createFromTimestampUTC($expiry) : null,
            'refresh_token' => is_string($session['refreshJwt'] ?? null) ? $session['refreshJwt'] : null,
        ];
    }

    private function parseSession(Response $response, ?string $previousPds = null): array
    {
        $session = $response->json();
        if (! $response->successful() || ! is_array($session) || ! is_string($session['accessJwt'] ?? null)
            || ! is_string($session['did'] ?? null) || ! is_string($session['handle'] ?? null)
            || ! preg_match('/\Adid:[a-z0-9]+:[a-zA-Z0-9._:%-]{1,110}\z/', $session['did'])
            || ! preg_match('/\A[a-zA-Z0-9.-]{1,253}\z/', $session['handle'])) {
            throw new BlueskyException('Bluesky did not return a usable account session.');
        }
        if (($session['active'] ?? true) === false) {
            throw new BlueskyException('This Bluesky account is unavailable.', retryable: false);
        }

        foreach (($session['didDoc']['service'] ?? []) as $service) {
            $endpoint = $service['serviceEndpoint'] ?? null;
            if (($service['type'] ?? null) === 'AtprotoPersonalDataServer' && $this->isHostedPds($endpoint)) {
                $session['pds'] = rtrim($endpoint, '/');

                return $session;
            }
        }
        if (! isset($session['didDoc']) && $this->isHostedPds($previousPds)) {
            $session['pds'] = $previousPds;

            return $session;
        }

        throw new BlueskyException('This account needs a Bluesky-hosted personal data server.', retryable: false);
    }

    protected function session(SocialConnection $connection): array
    {
        try {
            return Cache::lock('postiz-bluesky-session:'.$connection->id, 60)->block(5, function () use ($connection): array {
                $channel = $connection->fresh();
                if (! $channel || $channel->disabled || $channel->app_password === null) {
                    throw new BlueskyException('Reconnect the Bluesky account before publishing.', retryable: false);
                }
                $now = now();
                if ($channel->publish_blocked_until?->gt($now)) {
                    throw new BlueskyException('Bluesky is rate limiting this connection.', retryAfter: max(1, $channel->publish_blocked_until->timestamp - $now->timestamp));
                }
                if ($channel->access_token && $channel->access_expires_at?->gt(now()->addMinutes(2)) && $this->isHostedPds($channel->pds_endpoint)) {
                    return [
                        'did' => $channel->account_id, 'pds' => $channel->pds_endpoint,
                        'accessJwt' => $channel->access_token, 'version' => $channel->credential_version,
                    ];
                }

                $session = $this->refresh($channel) ?? $this->signIn($channel->handle, $channel->app_password);
                if ($session['did'] !== $channel->account_id) {
                    throw new BlueskyException('The Bluesky account changed. Reconnect the channel before publishing.', retryable: false);
                }
                $attributes = $channel->fill($this->sessionAttributes($session) + ['handle' => $session['handle']])->getDirty();
                if ($attributes !== [] && ! SocialConnection::query()->whereKey($channel->id)
                    ->where('credential_version', $channel->credential_version)->where('disabled', false)->update($attributes)) {
                    throw new BlueskyException('The account connection changed during publishing.');
                }

                $session['version'] = $channel->credential_version;

                return $session;
            });
        } catch (LockTimeoutException) {
            throw new BlueskyException('Another publish is refreshing this Bluesky connection.');
        }
    }

    private function refresh(SocialConnection $channel): ?array
    {
        if (! $channel->refresh_token || ! $this->isHostedPds($channel->pds_endpoint)) {
            return null;
        }

        $response = $this->client($channel->pds_endpoint)->withToken($channel->refresh_token)->send('POST', 'com.atproto.server.refreshSession');
        $this->checkRateLimit($response);
        if (in_array($response->json('error'), ['ExpiredToken', 'InvalidToken', 'AuthenticationRequired'], true) || $response->status() === 401) {
            return null;
        }
        if ($response->clientError()) {
            throw new BlueskyException('Bluesky rejected the session refresh. Reconnect the channel.', retryable: false);
        }

        return $this->parseSession($response, $channel->pds_endpoint);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // A reply's record key is fixed by its own row, so checking for an
        // existing record first makes a repeated attempt idempotent.
        return $this->publish($post, true, ['root' => $rootId, 'parent' => $previousId ?? $rootId]);
    }

    public function commentAttachmentLimit(): int
    {
        return 4;
    }

    public function publish(Post $post, bool $retry, ?array $reply = null): array
    {
        $integration = $post->connection;
        $session = $this->session($integration);

        $repo = ['repo' => $session['did'], 'collection' => self::COLLECTION, 'rkey' => $post->record_key];
        $client = $this->client($session['pds'])->withToken($session['accessJwt'])->afterResponse(function (Response $response) use ($integration, $session): void {
            $this->checkRateLimit($response);
            if ($response->status() === 401 || in_array($response->json('error'), ['ExpiredToken', 'InvalidToken', 'AuthenticationRequired'], true)) {
                $current = $integration->fresh();
                if ($current && $current->access_token === $session['accessJwt'] && $current->credential_version === $session['version']) {
                    SocialConnection::query()->whereKey($current->id)->where('credential_version', $current->credential_version)
                        ->where('access_token', $current->getRawOriginal('access_token'))->update(['access_expires_at' => null]);
                }
                throw new BlueskyException('The Bluesky access token expired. A retry can refresh the session.');
            }
        });
        $uri = 'at://'.$session['did'].'/'.self::COLLECTION.'/'.$post->record_key;
        $receipt = ['id' => $uri, 'url' => 'https://bsky.app/profile/'.$session['did'].'/post/'.$post->record_key];

        if ($retry && $this->existingRecord($client, $repo, $uri, $post)) {
            return $receipt;
        }

        $record = [
            '$type' => self::COLLECTION,
            'text' => $post->content,
            'createdAt' => $post->publish_date->toISOString(),
        ];
        if ($reply !== null) {
            // NestJS reply refs: the thread root and the post replied to, each with its CID.
            $record['reply'] = ['root' => $this->strongRef($client, $reply['root'], $session['did']), 'parent' => $this->strongRef($client, $reply['parent'], $session['did'])];
        }
        if ($post->attachments->isNotEmpty()) {
            $record['embed'] = ['$type' => 'app.bsky.embed.images', 'images' => $this->uploadImages($client, $post)];
        }

        $response = null;
        try {
            $response = $client->post('com.atproto.repo.createRecord', $repo + ['record' => $record]);
            if ($response->successful() && $response->json('uri') === $uri) {
                return $receipt;
            }
        } catch (ConnectionException) {
            // The repository may have created the record before the connection was lost.
        }

        if ($this->existingRecord($client, $repo, $uri, $post)) {
            return $receipt;
        }
        if ($response?->clientError()) {
            throw new BlueskyException('Bluesky rejected the post. Review the account and post before retrying.', retryable: false);
        }

        throw new BlueskyException('Bluesky did not confirm publication. Retry this saved post to check or publish it again.');
    }

    private function strongRef(PendingRequest $client, string $uri, string $did): array
    {
        $prefix = 'at://'.$did.'/'.self::COLLECTION.'/';
        $rkey = substr($uri, strlen($prefix));
        if (! str_starts_with($uri, $prefix) || ! preg_match('/\A[a-z2-7]{13}\z/', $rkey)) {
            throw new BlueskyException('The Bluesky post this comment replies to is not usable.', retryable: false);
        }
        $response = $client->get('com.atproto.repo.getRecord', ['repo' => $did, 'collection' => self::COLLECTION, 'rkey' => $rkey]);
        $cid = $response->json('cid');
        if (! $response->successful() || $response->json('uri') !== $uri || ! is_string($cid) || $cid === '') {
            throw new BlueskyException('Bluesky could not find the post this comment replies to.', retryable: $response->serverError());
        }

        return ['uri' => $uri, 'cid' => $cid];
    }

    private function uploadImages(PendingRequest $client, Post $post): array
    {
        return $post->attachments->map(function ($media) use ($client): array {
            $file = Storage::disk('local')->get($media->disk_path);
            if ($file === null) {
                throw new BlueskyException('An image is missing from local storage.', retryable: false);
            }

            $upload = (clone $client)->withBody($file, $media->mime_type)->post('com.atproto.repo.uploadBlob');
            $blob = $upload->json('blob');
            if (! $upload->successful() || ! is_array($blob)) {
                throw new BlueskyException('Bluesky did not accept an image.', retryable: ! $upload->clientError());
            }

            return [
                'image' => $blob,
                'alt' => $media->pivot->alt ?? $media->alt ?? '',
                'aspectRatio' => ['width' => $media->width, 'height' => $media->height],
            ];
        })->all();
    }

    private function existingRecord(PendingRequest $client, array $repo, string $uri, Post $post): bool
    {
        $response = $client->get('com.atproto.repo.getRecord', $repo);
        if ($response->status() === 404 || ($response->clientError() && $response->json('error') === 'RecordNotFound')) {
            return false;
        }
        if ($response->successful() && $response->json('uri') === $uri
            && $response->json('value.text') === $post->content
            && $response->json('value.createdAt') === $post->publish_date->toISOString()) {
            return true;
        }

        throw new BlueskyException('Bluesky could not verify the existing publication. Review the saved post.', retryable: $response->serverError());
    }

    protected function checkRateLimit(Response $response): void
    {
        if ($response->status() !== 429) {
            return;
        }

        $header = $response->header('Retry-After');
        $reset = $response->header('RateLimit-Reset');
        $now = now()->timestamp;
        $when = ctype_digit($header) ? $now + min((int) $header, 604800) : strtotime($header);
        $until = max($when ?: 0, ctype_digit($reset) ? (int) $reset : 0);
        $delay = $until > $now ? min($until - $now, 604800) : 60;

        throw new BlueskyException('Bluesky is rate limiting this connection.', retryAfter: $delay);
    }

    private function isHostedPds(mixed $endpoint): bool
    {
        return is_string($endpoint) && preg_match('/\Ahttps:\/\/(?:bsky\.social|(?:[a-z0-9-]+\.)+host\.bsky\.network)\/?\z/', $endpoint) === 1;
    }

    protected function client(string $service = self::SERVICE): PendingRequest
    {
        return Http::baseUrl($service.'/xrpc/')->acceptJson()->connectTimeout(4)->timeout(10)->withoutRedirecting();
    }
}
