<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;

class Pinterest extends OAuthChannel implements PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const API = 'https://api.pinterest.com/v5/';

    public function name(): string
    {
        return 'Pinterest';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.pinterest_client_id') && (bool) config('postiz.pinterest_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.pinterest.com/oauth/?'.http_build_query([
            'client_id' => config('postiz.pinterest_client_id'), 'redirect_uri' => $this->oauthCallback('pinterest'),
            'response_type' => 'code', 'state' => $state, 'scope' => 'boards:read,pins:write,user_accounts:read',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'],
            'redirect_uri' => $this->oauthCallback('pinterest'), 'continuous_refresh' => 'true',
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get(self::API.'user_account');
        $handle = $profile->json('username');
        if (! $profile->successful() || ! is_string($handle) || ! preg_match('/\A[a-z0-9_]{1,50}\z/i', $handle)) {
            throw new PublishException('Pinterest did not return the authorized account.', retryable: false);
        }

        $id = $profile->json('id');

        return ['account_id' => $this->validId($id) ? $id : $handle, 'handle' => $handle] + $session + ['refresh_token' => null];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.board' => ['nullable', 'string', 'regex:/\A[0-9]{1,30}\z/'],
            'settings.title' => ['nullable', 'string', 'max:100'],
            'settings.link' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.dominant_color' => ['nullable', 'string', 'regex:/\A#[a-f0-9]{6}\z/i'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return empty($settings['board']) ? 'Select a Pinterest board.' : null;
    }

    public function attachmentError(int $count): ?string
    {
        return $count === 0 ? 'Attach at least one image for Pinterest.' : null;
    }

    public function boards(SocialConnection $channel): array
    {
        $client = $this->client()->withToken($this->accountToken($channel));
        $boards = [];
        $query = ['page_size' => 250];
        for ($page = 0; $page < 5; $page++) {
            $response = $client->get(self::API.'boards', $query);
            $items = $response->json('items');
            if (! $response->successful() || ! is_array($items)) {
                throw new PublishException('Pinterest could not load boards. Check the account permissions.');
            }
            foreach ($items as $board) {
                if ($this->validId($board['id'] ?? null) && is_string($board['name'] ?? null)) {
                    $boards[$board['id']] = ['id' => $board['id'], 'name' => $board['name']];
                }
            }
            $bookmark = $response->json('bookmark');
            if (! is_string($bookmark) || $bookmark === '' || $bookmark === ($query['bookmark'] ?? null)) {
                break;
            }
            $query['bookmark'] = $bookmark;
        }

        return array_values($boards);
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings ?? [];
        $error = $this->publishSettingsError($settings) ?? $this->attachmentError($post->attachments->count());
        if ($error !== null) {
            throw new PublishException($error, retryable: false);
        }
        $token = $this->accountToken($post->connection);
        $items = $post->attachments->map(fn (Media $image) => [
            'content_type' => $image->mime_type, 'data' => base64_encode($this->image($image)),
        ])->all();
        $media = count($items) === 1
            ? ['source_type' => 'image_base64'] + $items[0]
            : ['source_type' => 'multiple_image_base64', 'items' => $items];
        $alt = mb_substr($post->attachments->first()->pivot->alt ?? $post->attachments->first()->alt ?? '', 0, 500);
        $payload = array_filter([
            'board_id' => $settings['board'], 'title' => $settings['title'] ?? null, 'description' => $post->content,
            'link' => $settings['link'] ?? null, 'dominant_color' => $settings['dominant_color'] ?? null,
            'alt_text' => $alt, 'media_source' => $media,
        ], static fn ($value) => $value !== null && $value !== '');
        $response = $this->write($post, fn () => $this->client()->withToken($token)->post(self::API.'pins', $payload));
        $id = $response->json('id');
        if (! $this->validId($id)) {
            throw new PublishException('Pinterest did not return a usable Pin receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://www.pinterest.com/pin/'.$id.'/'];
    }

    private function accountToken(SocialConnection $channel): string
    {
        return $this->refreshableConnectionToken($channel, $this->renew(...));
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->withBasicAuth(config('postiz.pinterest_client_id'), config('postiz.pinterest_client_secret'))
            ->asForm()->post(self::API.'oauth/token', $form);
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9]{1,30}\z/', $id) === 1;
    }
}
