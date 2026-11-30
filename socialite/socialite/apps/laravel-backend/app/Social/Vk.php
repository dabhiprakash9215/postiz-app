<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

class Vk extends OAuthChannel implements Comments
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const IDENTITY = 'https://id.vk.ru/';
    private const API = 'https://api.vk.ru/method/';
    private const API_VERSION = '5.251';

    public function name(): string
    {
        return 'VK';
    }

    public function enabled(): bool
    {
        return preg_match('/\A[1-9][0-9]{0,19}\z/', (string) config('postiz.vk_id')) === 1
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function rules(): array
    {
        return parent::rules() + ['device_id' => ['nullable', 'string', 'max:512']];
    }

    public function authorizationUrl(string $state): string
    {
        return self::IDENTITY.'authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('postiz.vk_id'), 'redirect_uri' => $this->oauthCallback('vk'),
            'state' => $state, 'scope' => 'vkid.personal_info wall photos',
            'code_challenge' => $this->pkceChallenge('vk', $state), 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        [$code, $callbackDevice] = array_pad(explode('&&&&', $credentials['code'], 2), 2, null);
        $device = $credentials['device_id'] ?? $callbackDevice;
        if ($code === '' || ! $this->validDevice($device) || ($callbackDevice !== null && $device !== $callbackDevice)) {
            throw new PublishException('VK did not provide a valid OAuth device identifier. Start the connection again.', retryable: false);
        }
        $state = $credentials['state'];
        $session = $this->exchange([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $this->oauthCallback('vk'),
            'code_verifier' => $this->pkceVerifier('vk', $state),
        ], $device, $state);
        if (! isset($session['refresh_token'])) {
            throw new PublishException('VK did not grant refresh access. Reconnect the account.', retryable: false);
        }
        $profile = $this->client()->asForm()->post(self::IDENTITY.'oauth2/user_info', [
            'client_id' => config('postiz.vk_id'), 'access_token' => $session['access_token'],
        ]);
        $id = $this->id($profile->json('user.user_id'));
        $firstName = $profile->json('user.first_name');
        $lastName = $profile->json('user.last_name');
        if (! $profile->successful() || $id === null || ! is_string($firstName) || ! is_string($lastName)) {
            throw new PublishException('VK did not confirm the authorized personal account.', retryable: false);
        }
        $name = trim($firstName.' '.$lastName);

        return ['account_id' => $id, 'handle' => $name === '' ? 'VK '.$id : $name] + $session;
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS comments on the root wall post (wall.createComment post_id), not on the previous comment.
        if ($this->id($rootId) === null) {
            throw new PublishException('VK did not keep a usable receipt for the wall post to comment on.', retryable: false);
        }

        return $this->send($post, $rootId);
    }

    public function commentAttachmentLimit(): int
    {
        return 2;
    }

    private function send(Post $post, ?string $wallPost): array
    {
        $token = $this->refreshableToken($post, $this->renew(...));
        $owner = $post->connection->account_id;
        $photos = $post->attachments->map(function (Media $photo) use ($owner, $token, $post): string {
            $key = 'postiz:vk:'.$post->id.':'.$post->connection->credential_version.':'.$photo->id;

            return Cache::remember($key, now()->addHours(6), fn () => $this->uploadPhoto($owner, $photo, $token));
        })->all();
        $response = $this->write($post, fn () => $this->method($wallPost === null ? 'wall.post' : 'wall.createComment', $token, [
            'owner_id' => $owner, ...($wallPost !== null ? ['post_id' => $wallPost] : []),
            ...($post->content !== '' ? ['message' => $post->content] : []),
            ...($photos !== [] ? ['attachments' => implode(',', $photos)] : []),
        ], 12));
        $error = $response->json('error.error_code');
        if (is_int($error)) {
            if (in_array($error, [5, 6, 7, 9, 15, 29, 100], true)) {
                $this->writeClaim($post)->update(['provider_write_started_at' => null]);
            }
            $this->checkResponse($response, $wallPost === null ? 'publish the wall post' : 'publish the comment');
        }
        $id = $this->id($response->json($wallPost === null ? 'response.post_id' : 'response.comment_id'));
        if ($id === null) {
            throw new PublishException('VK did not return a usable wall post receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://vk.com/wall'.$owner.'_'.($wallPost === null ? $id : $wallPost.'?reply='.$id)];
    }

    protected function renew(string $credential): array
    {
        $refresh = json_decode($credential, true);
        if (! $this->validDevice($refresh['device_id'] ?? null) || ! is_string($refresh['token'] ?? null) || $refresh['token'] === '') {
            throw new PublishException('VK authorization expired. Reconnect the account.', retryable: false);
        }

        return $this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh['token'], 'redirect_uri' => $this->oauthCallback('vk'),
        ], $refresh['device_id'], bin2hex(random_bytes(32)));
    }

    private function exchange(array $form, string $device, string $state): array
    {
        $response = $this->client()->timeout(12)->asForm()->post(self::IDENTITY.'oauth2/auth', $form + [
            'client_id' => config('postiz.vk_id'), 'device_id' => $device, 'state' => $state,
        ]);
        $session = $this->tokenSession($response);
        $returnedState = $response->json('state');
        if (! is_string($returnedState) || ! hash_equals($state, $returnedState)) {
            throw new PublishException('VK did not confirm the OAuth state. Reconnect the account.', retryable: false);
        }
        if (isset($session['refresh_token'])) {
            $session['refresh_token'] = json_encode(['token' => $session['refresh_token'], 'device_id' => $device], JSON_THROW_ON_ERROR);
        }

        return $session;
    }

    private function uploadPhoto(string $owner, Media $media, string $token): string
    {
        $server = $this->method('photos.getWallUploadServer', $token, [], 6);
        $this->checkResponse($server, 'open a photo upload');
        $url = $server->json('response.upload_url');
        if (! is_string($url) || ! preg_match('~\Ahttps://[a-z0-9.-]+\.(?:vk\.com|vk\.ru|vkuserphoto\.ru|userapi\.com)/[^\s#]*\z~i', $url)) {
            throw new PublishException('VK did not return a recognized HTTPS photo upload server.', retryable: false);
        }
        $upload = $this->client()->timeout(6)->attach('photo', $this->image($media), basename($media->disk_path), [
            'Content-Type' => $media->mime_type,
        ])->post($url);
        $this->checkResponse($upload, 'upload the photo');
        $photo = $upload->json('photo');
        $serverId = $upload->json('server');
        $hash = $upload->json('hash');
        if (! is_string($photo) || $photo === '' || ! is_string($hash) || $hash === '' || $this->id($serverId) === null) {
            throw new PublishException('VK did not receive the photo.', retryable: false);
        }
        $saved = $this->method('photos.saveWallPhoto', $token, ['photo' => $photo, 'server' => $serverId, 'hash' => $hash], 6);
        $this->checkResponse($saved, 'save the photo');
        $photoId = $this->id($saved->json('response.0.id'));
        if ($photoId === null || $this->id($saved->json('response.0.owner_id')) !== $owner) {
            throw new PublishException('VK did not confirm ownership of the uploaded photo.', retryable: false);
        }

        return 'photo'.$owner.'_'.$photoId;
    }

    private function method(string $name, string $token, array $form, int $timeout): Response
    {
        return $this->client()->timeout($timeout)->asForm()->post(self::API.$name, $form + [
            'v' => self::API_VERSION, 'access_token' => $token, 'client_id' => config('postiz.vk_id'),
        ]);
    }

    private function checkResponse(Response $response, string $action): void
    {
        $error = $response->json('error.error_code');
        if ($response->status() === 429 || in_array($error, [6, 9, 29], true)) {
            throw new PublishException('VK is rate limiting this channel.', retryAfter: 60);
        }
        if ($error === 5) {
            throw new PublishException('Reconnect VK to publish from this account.', retryable: false);
        }
        if (! $response->successful() || $response->json('error') !== null) {
            throw new PublishException('VK could not '.$action.'. Check app permissions and content.', retryable: $response->serverError());
        }
    }

    private function id(mixed $id): ?string
    {
        return (is_string($id) || is_int($id)) && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $id) ? (string) $id : null;
    }

    private function validDevice(mixed $device): bool
    {
        return is_string($device) && preg_match('~\A[A-Za-z0-9+/_=.:-]{1,512}\z~', $device) === 1;
    }
}
