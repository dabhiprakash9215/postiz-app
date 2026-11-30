<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class LinkedIn extends OAuthChannel implements Comments
{
    protected const API = 'https://api.linkedin.com/';

    public function name(): string
    {
        return 'LinkedIn';
    }

    protected function identifier(): string
    {
        return 'linkedin';
    }

    protected function scopes(): array
    {
        return ['openid', 'profile', 'w_member_social'];
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.linkedin_client_id') && (bool) config('postiz.linkedin_client_secret')
            && (bool) config('postiz.frontend_url');
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.linkedin.com/oauth/v2/authorization?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('postiz.linkedin_client_id'),
            'redirect_uri' => $this->callback(), 'state' => $state, 'scope' => implode(' ', $this->scopes()),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->exchange(['grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->callback()]);
        $response = $this->client()->withToken($session['access_token'])->get(self::API.'v2/userinfo');
        $user = $response->json();
        if (! $response->successful() || ! is_string($user['sub'] ?? null) || ! preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $user['sub'])) {
            throw new PublishException('LinkedIn did not return the authorized profile.', retryable: false);
        }

        return ['account_id' => $user['sub'], 'handle' => $user['name'] ?? 'LinkedIn profile'] + $session;
    }

    public function publish(Post $post): array
    {
        if ($post->provider_write_started_at !== null) {
            throw new PublishException('Check LinkedIn for this post before sending it again.', retryable: false);
        }
        $token = $this->token($post);
        $author = $this->author($post->connection);
        $body = [
            'author' => $author, 'commentary' => addcslashes($post->content, '\\|{}@[]()<>#*_~'), 'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED', 'isReshareDisabledByAuthor' => false,
        ];
        $images = $post->attachments->map(function (Media $media) use ($post, $token, $author): array {
            $key = 'postiz:linkedin-image:'.$post->id.':'.$post->connection->credential_version.':'.$media->id;

            return Cache::remember($key, now()->addHours(12), fn () => $this->uploadImage($token, $author, $media));
        })->all();
        if ($this->identifier() === 'linkedin-page') {
            foreach ($images as $image) {
                $response = $this->rest($token)->get(self::API.'rest/images/'.rawurlencode($image['id']));
                $this->checkUpload($response);
                $status = $response->json('status');
                if ($status !== 'AVAILABLE') {
                    throw new PublishException('LinkedIn is processing the image or could not process it.', retryable: in_array($status, ['PROCESSING', 'WAITING_UPLOAD'], true));
                }
            }
        } elseif ($images !== []) {
            // Member publishing permissions do not permit versioned image reads.
            sleep(3);
        }
        if (count($images) === 1) {
            $body['content']['media'] = $images[0];
        } elseif ($images !== []) {
            $body['content']['multiImage'] = ['images' => $images];
        }
        $response = $this->write($post, fn () => $this->rest($token)->post(self::API.'rest/posts', $body));
        $id = $response->header('x-restli-id');
        if ($response->status() !== 201 || ! is_string($id) || ! preg_match('/\Aurn:li:(?:ugcPost|share):[0-9]{1,24}\z/', $id)) {
            throw new PublishException('LinkedIn did not return a usable post receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://www.linkedin.com/feed/update/'.$id.'/'];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        if ($post->attachments->isNotEmpty()) {
            throw new PublishException('LinkedIn comments support text only.', retryable: false);
        }
        // NestJS comments on the published post itself, never on the previous comment.
        if (! preg_match('/\Aurn:li:(?:ugcPost|share):[0-9]{1,24}\z/', $rootId)) {
            throw new PublishException('The LinkedIn post this comment replies to has no usable ID.', retryable: false);
        }
        $token = $this->token($post);
        $body = ['actor' => $this->author($post->connection), 'object' => $rootId, 'message' => ['text' => addcslashes($post->content, '\\|{}@[]()<>#*_~')]];
        $response = $this->write($post, fn () => $this->rest($token)->post(self::API.'rest/socialActions/'.rawurlencode($rootId).'/comments', $body));
        $id = $response->json('$URN') ?? rawurldecode($response->header('x-restli-id'));
        if ($response->status() !== 201 || ! is_string($id) || ! preg_match('/\Aurn:li:comment:\([^\s]{1,200}\)\z/', $id)) {
            throw new PublishException('LinkedIn did not return a usable comment receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://www.linkedin.com/feed/update/'.$rootId.'/'];
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    protected function author(SocialConnection $channel): string
    {
        return 'urn:li:person:'.$channel->account_id;
    }

    protected function rest(string $token): PendingRequest
    {
        return $this->client()->withToken($token)->withHeaders([
            'LinkedIn-Version' => (string) config('postiz.linkedin_api_version'), 'X-Restli-Protocol-Version' => '2.0.0',
        ]);
    }

    protected function token(Post $post): string
    {
        if (! $this->enabled()) {
            throw new PublishException($this->name().' is unavailable in the server configuration.', retryable: false);
        }
        $token = parent::token($post);
        $channel = $post->connection;
        if ($channel->access_expires_at?->gt(now()->addMinute())) {
            return $token;
        }

        $current = Cache::lock('postiz:linkedin-token:'.$channel->id, 30)->get(function () use ($channel): string {
            $latest = SocialConnection::query()->findOrFail($channel->id);
            $this->verifyVersion($latest, $channel);
            if ($latest->access_expires_at?->gt(now()->addMinute())) {
                return $latest->access_token;
            }
            if (! $latest->refresh_token) {
                throw new PublishException('LinkedIn authorization expired. Reconnect the channel.', retryable: false);
            }
            $session = $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $latest->refresh_token]);
            DB::transaction(function () use ($channel, $session): void {
                $latest = SocialConnection::query()->lockForUpdate()->findOrFail($channel->id);
                $this->verifyVersion($latest, $channel);
                $latest->update(array_filter($session, static fn ($value): bool => $value !== null));
            });

            return $session['access_token'];
        });
        if (! is_string($current)) {
            throw new PublishException('Another job is refreshing the LinkedIn authorization.');
        }

        return $current;
    }

    private function verifyVersion(SocialConnection $latest, SocialConnection $channel): void
    {
        if (! $latest->canPublish() || $latest->credential_version !== $channel->credential_version) {
            throw new PublishException('LinkedIn authorization changed. Retry with the current connection.', retryable: false);
        }
    }

    private function exchange(array $fields): array
    {
        $response = $this->client()->asForm()->post('https://www.linkedin.com/oauth/v2/accessToken', $fields + [
            'client_id' => config('postiz.linkedin_client_id'), 'client_secret' => config('postiz.linkedin_client_secret'),
        ]);
        $result = $response->json();
        $access = $result['access_token'] ?? null;
        $expires = $result['expires_in'] ?? 0;
        if (! $response->successful() || ! is_string($access) || trim($access) === '' || ! is_numeric($expires) || $expires <= 0) {
            throw new PublishException('LinkedIn did not issue an access token. Authorize the channel again.', retryable: $response->serverError() || $response->status() === 429);
        }
        $scope = $result['scope'] ?? null;
        if (is_string($scope) && array_diff($this->scopes(), preg_split('/[\s,]+/', $scope, -1, PREG_SPLIT_NO_EMPTY))) {
            throw new PublishException('LinkedIn did not grant the required permissions.', retryable: false);
        }

        return [
            'access_token' => $access, 'access_expires_at' => now()->addSeconds(min((int) $expires, 31536000)),
            'refresh_token' => is_string($result['refresh_token'] ?? null) ? $result['refresh_token'] : null,
        ];
    }

    private function uploadImage(string $token, string $author, Media $media): array
    {
        $response = $this->rest($token)->post(self::API.'rest/images?action=initializeUpload', ['initializeUploadRequest' => ['owner' => $author]]);
        $this->checkUpload($response);
        $id = $response->json('value.image');
        $url = $response->json('value.uploadUrl');
        if (! is_string($id) || ! preg_match('/\Aurn:li:image:[A-Za-z0-9_-]+\z/', $id) || ! is_string($url)
            || ! preg_match('~\Ahttps://(?:www|media)\.linkedin\.com/dms-uploads/[^\s]+\z~', $url)) {
            throw new PublishException('LinkedIn did not return a usable image upload destination.', retryable: false);
        }
        $uploaded = $this->rest($token)->withBody($this->image($media), $media->mime_type)->put($url);
        $this->checkUpload($uploaded);
        $alt = mb_substr($media->pivot->alt ?? $media->alt ?? '', 0, 300);

        return $alt === '' ? ['id' => $id] : ['id' => $id, 'altText' => $alt];
    }

    private function checkUpload(Response $response): void
    {
        if (! $response->successful()) {
            $delay = $response->header('Retry-After');
            throw new PublishException('LinkedIn could not upload the image.', retryable: $response->serverError() || $response->status() === 429,
                retryAfter: $response->status() === 429 ? (is_numeric($delay) ? min(86400, max(1, (int) $delay)) : 60) : 0);
        }
    }

    private function callback(): string
    {
        return $this->oauthCallback($this->identifier());
    }
}
