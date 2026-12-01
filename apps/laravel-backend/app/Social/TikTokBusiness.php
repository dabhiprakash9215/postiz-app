<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;

class TikTokBusiness extends OAuthChannel implements PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const BASE_URL = 'https://business-api.tiktok.com/open_api/v1.3';

    private const SCOPES = [
        'user.info.basic',
        'user.info.username',
        'user.info.stats',
        'video.list',
        'video.upload',
        'video.publish',
    ];

    public function name(): string
    {
        return 'TikTok (Business)';
    }

    public function enabled(): bool
    {
        return filled(config('postiz.tiktok_business_client_id'))
            && filled(config('postiz.tiktok_business_client_secret'));
    }

    public function attachmentError(int $count): ?string
    {
        return ($count >= 1 && $count <= 35)
            ? null
            : 'Attach one video or 1 to 35 images for TikTok Business.';
    }

    protected function oauthCallback(string $provider): string
    {
        $base = rtrim((string) config('postiz.frontend_url'), '/');

        return $base.'/integrations/social/'.$provider.'/';
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://www.tiktok.com/v2/auth/authorize/?'.http_build_query([
            'client_key' => config('postiz.tiktok_business_client_id'),
            'redirect_uri' => $this->oauthCallback('tiktok-business'),
            'state' => $state,
            'response_type' => 'code',
            'disable_auto_auth' => 1,
            'scope' => implode(',', self::SCOPES),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $code = $credentials['code'] ?? '';
        if (! is_string($code) || $code === '') {
            throw new PublishException('TikTok did not return an authorization code.', retryable: false);
        }

        $tokenResponse = $this->client()->post(self::BASE_URL.'/tt_user/oauth2/token/', [
            'client_id' => config('postiz.tiktok_business_client_id'),
            'client_secret' => config('postiz.tiktok_business_client_secret'),
            'grant_type' => 'authorization_code',
            'auth_code' => $code,
            'redirect_uri' => $this->oauthCallback('tiktok-business'),
        ]);
        $data = $this->unwrap($tokenResponse, 'Could not authenticate the TikTok business account.');
        $openId = (string) ($data['open_id'] ?? '');
        $accessToken = (string) ($data['access_token'] ?? '');
        $profile = $this->fetchProfile($accessToken, $openId);

        return [
            'account_id' => $openId,
            'handle' => mb_substr($profile['username'] ?: ($profile['display_name'] ?: $openId), 0, 255),
            'access_token' => $accessToken,
            'refresh_token' => $data['refresh_token'] ?? null,
            'token_expires_at' => now()->addHours(23),
            'provider_data' => [
                'display_name' => $profile['display_name'],
                'profile_image' => $profile['profile_image'],
                'username' => $profile['username'],
            ],
        ];
    }

    protected function renew(string $credential): array
    {
        $response = $this->client()->post(self::BASE_URL.'/tt_user/oauth2/refresh_token/', [
            'client_id' => config('postiz.tiktok_business_client_id'),
            'client_secret' => config('postiz.tiktok_business_client_secret'),
            'grant_type' => 'refresh_token',
            'refresh_token' => $credential,
        ]);
        $data = $this->unwrap($response, 'Could not refresh the TikTok access token.');

        return [
            'access_token' => $data['access_token'],
            'refresh_token' => $data['refresh_token'] ?? $credential,
            'token_expires_at' => now()->addHours(23),
        ];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.content_posting_method' => ['nullable', 'in:DIRECT_POST,UPLOAD'],
            'settings.privacy_level' => ['nullable', 'in:PUBLIC_TO_EVERYONE,MUTUAL_FOLLOW_FRIENDS,SELF_ONLY'],
            'settings.comment' => ['nullable', 'boolean'],
            'settings.duet' => ['nullable', 'boolean'],
            'settings.stitch' => ['nullable', 'boolean'],
            'settings.video_made_with_ai' => ['nullable', 'boolean'],
            'settings.brand_organic_toggle' => ['nullable', 'boolean'],
            'settings.brand_content_toggle' => ['nullable', 'boolean'],
            'settings.autoAddMusic' => ['nullable', 'in:yes,no'],
            'settings.title' => ['nullable', 'string', 'max:90'],
            'settings.music' => ['nullable', 'array'],
            'settings.location' => ['nullable', 'array'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return null;
    }

    public function publish(Post $post): array
    {
        $attachments = $post->attachments;
        $error = $this->attachmentError($attachments->count());
        if ($error !== null) {
            throw new PublishException($error, retryable: false);
        }

        $isPhoto = ! $attachments->first()->isVideo();
        if (! $isPhoto && $attachments->count() > 1) {
            throw new PublishException('Only pictures are supported when selecting multiple items.', retryable: false);
        }
        if (! $isPhoto && $attachments->count() !== 1) {
            throw new PublishException('Attach exactly one video for TikTok video publishing.', retryable: false);
        }

        $token = $this->refreshableToken($post, $this->renew(...));
        $businessId = $post->connection->account_id;
        $settings = $post->provider_settings ?? [];
        $isDraft = ($settings['content_posting_method'] ?? 'DIRECT_POST') === 'UPLOAD';

        $body = $isPhoto
            ? $this->photoBody($post, $businessId, $attachments->all(), $settings, $isDraft)
            : $this->videoBody($post, $businessId, $attachments->first(), $settings, $isDraft);

        $endpoint = $isPhoto ? '/business/photo/publish/' : '/business/video/publish/';
        $publish = $this->write($post, fn () => $this->api($token)->post(self::BASE_URL.$endpoint, $body));
        $data = $this->unwrap($publish, 'TikTok refused the post.');
        $shareId = (string) ($data['share_id'] ?? '');
        if ($shareId === '') {
            throw new PublishException('TikTok did not return a publish share id.', retryable: false);
        }

        return $this->awaitStatus($token, $post->connection, $shareId);
    }

    /** @return list<array<string, mixed>> */
    public function musicSearch(SocialConnection $channel, ?string $genre = null): array
    {
        $token = $this->channelToken($channel);
        $url = self::BASE_URL.'/discovery/cml/trending_list/?business_id='.rawurlencode($channel->account_id);
        if (filled($genre)) {
            $url .= '&genre='.rawurlencode($genre);
        }
        $data = $this->unwrap($this->api($token)->get($url), 'Could not load TikTok music library.');

        return collect($data['list'] ?? [])->map(static function (array $track): ?array {
            $id = $track['full_duration_song_clip']['song_clip_id']
                ?? $track['trending_song_clip']['song_clip_id']
                ?? null;
            if (! $id) {
                return null;
            }

            return [
                'id' => $id,
                'title' => $track['commercial_music_name'] ?? '',
                'artist' => $track['artist'] ?? '',
                'image' => $track['thumbnail_url'] ?? '',
                'duration' => (int) ($track['duration'] ?? $track['trending_song_clip']['duration'] ?? 0) * 1000,
                'previewUrl' => $track['preview_url'] ?? $track['trending_song_clip']['preview_url'] ?? '',
            ];
        })->filter()->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function locationSearch(SocialConnection $channel, string $query): array
    {
        if (trim($query) === '') {
            return [];
        }
        $token = $this->channelToken($channel);
        $url = self::BASE_URL.'/business/publish/location/?business_id='.rawurlencode($channel->account_id)
            .'&search_query='.rawurlencode(mb_substr($query, 0, 100));
        $data = $this->unwrap($this->api($token)->get($url), 'Could not search TikTok locations.');

        return array_map(static fn (array $loc) => [
            'id' => $loc['location_id'] ?? '',
            'name' => $loc['location_name'] ?? '',
            'address' => $loc['location_address'] ?? '',
        ], $data['locations'] ?? []);
    }

    private function awaitStatus(string $token, SocialConnection $connection, string $shareId): array
    {
        $url = self::BASE_URL.'/business/publish/status/?business_id='.rawurlencode($connection->account_id)
            .'&publish_id='.rawurlencode($shareId);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $status = $this->unwrap($this->api($token)->get($url), 'TikTok publish status check failed.');
            $state = $status['status'] ?? '';
            if ($state === 'SEND_TO_USER_INBOX') {
                return [
                    'id' => 'missing',
                    'url' => 'https://www.tiktok.com/messages?lang=en#'.$shareId,
                    'inbox_delivered' => true,
                ];
            }
            if ($state === 'PUBLISH_COMPLETE') {
                $postId = (string) (($status['post_ids'][0] ?? null) ?: $shareId);
                $handle = $connection->provider_data['username'] ?? $connection->handle;

                return [
                    'id' => $postId,
                    'url' => isset($status['post_ids'][0])
                        ? 'https://www.tiktok.com/@'.$handle.'/video/'.$postId
                        : 'https://www.tiktok.com/@'.$handle,
                ];
            }
            if ($state === 'FAILED') {
                throw new PublishException('TikTok failed to publish the post: '.($status['reason'] ?? 'unknown reason'), retryable: false);
            }
            usleep(250_000);
        }

        return ['id' => $shareId, 'url' => null];
    }

    /** @return array{display_name: string, profile_image: string, username: string} */
    private function fetchProfile(string $token, string $businessId): array
    {
        $url = self::BASE_URL.'/business/get/?business_id='.rawurlencode($businessId)
            .'&fields='.rawurlencode(json_encode(['username', 'display_name', 'profile_image']));
        $data = $this->unwrap($this->api($token)->get($url), 'Could not load the TikTok business account.');

        return [
            'display_name' => (string) ($data['display_name'] ?? ''),
            'profile_image' => (string) ($data['profile_image'] ?? ''),
            'username' => (string) ($data['username'] ?? ''),
        ];
    }

    private function channelToken(SocialConnection $channel): string
    {
        $token = $channel->access_token;
        if ($channel->token_expires_at && $channel->token_expires_at->lte(now()->addMinutes(5)) && $channel->refresh_token) {
            $refreshed = $this->renew($channel->refresh_token);
            $channel->forceFill([
                'access_token' => $refreshed['access_token'],
                'refresh_token' => $refreshed['refresh_token'],
                'token_expires_at' => $refreshed['token_expires_at'],
            ])->save();

            return $refreshed['access_token'];
        }

        return (string) $token;
    }

    private function api(string $token): PendingRequest
    {
        return $this->client()->withHeaders(['Access-Token' => $token]);
    }

    private function unwrap(Response $response, string $fallback): array
    {
        $json = $response->json() ?? [];
        if (! $response->successful() || ($json['code'] ?? -1) !== 0) {
            $message = (string) ($json['message'] ?? $fallback);
            $retryable = in_array($response->status(), [429, 500, 502, 503, 504], true);
            throw new PublishException($message, retryable: $retryable);
        }

        return (array) ($json['data'] ?? []);
    }

    private function videoBody(Post $post, string $businessId, Media $video, array $settings, bool $isDraft): array
    {
        $info = array_filter([
            'caption' => $post->content ?: null,
            'is_brand_organic' => (bool) ($settings['brand_organic_toggle'] ?? false),
            'is_branded_content' => (bool) ($settings['brand_content_toggle'] ?? false),
        ], static fn ($value) => $value !== null);

        if ($isDraft) {
            $info['upload_to_draft'] = true;
        } else {
            $info += [
                'disable_comment' => ! ($settings['comment'] ?? true),
                'disable_duet' => ! ($settings['duet'] ?? false),
                'disable_stitch' => ! ($settings['stitch'] ?? false),
                'is_ai_generated' => (bool) ($settings['video_made_with_ai'] ?? false),
            ];
            if (! empty($settings['location']['id'])) {
                $info['location_id'] = $settings['location']['id'];
                $info['location_name'] = $settings['location']['name'] ?? '';
            }
            if (! empty($settings['music']['id'])) {
                $info['music_sound_info'] = ['music_sound_id' => $settings['music']['id']];
            }
        }

        return [
            'business_id' => $businessId,
            'video_url' => $this->mediaPullUrl($post, $video),
            'post_info' => $info,
        ];
    }

    /** @param list<Media> $photos */
    private function photoBody(Post $post, string $businessId, array $photos, array $settings, bool $isDraft): array
    {
        $info = array_filter([
            'title' => ! empty($settings['title']) ? mb_substr((string) $settings['title'], 0, 90) : null,
            'caption' => $post->content ?: null,
            'is_brand_organic' => (bool) ($settings['brand_organic_toggle'] ?? false),
            'is_branded_content' => (bool) ($settings['brand_content_toggle'] ?? false),
        ], static fn ($value) => $value !== null);

        if ($isDraft) {
            $info['is_draft'] = true;
        } else {
            $info += [
                'privacy_level' => $settings['privacy_level'] ?? 'PUBLIC_TO_EVERYONE',
                'disable_comment' => ! ($settings['comment'] ?? true),
                'auto_add_music' => empty($settings['music']['id']) && (($settings['autoAddMusic'] ?? 'no') === 'yes'),
            ];
            if (! empty($settings['music']['id'])) {
                $info['music_sound_info'] = ['music_sound_id' => $settings['music']['id']];
            }
        }

        return [
            'business_id' => $businessId,
            'photo_images' => array_map(fn (Media $media) => $this->mediaPullUrl($post, $media), $photos),
            'photo_cover_index' => 0,
            'post_info' => $info,
        ];
    }

    private function mediaPullUrl(Post $post, Media $media): string
    {
        if (str_starts_with($media->disk_path, 'r2/') && filled(config('postiz.cloudflare_bucket_url'))) {
            return rtrim((string) config('postiz.cloudflare_bucket_url'), '/').'/'.basename($media->disk_path);
        }

        $base = rtrim((string) config('postiz.frontend_url'), '/');

        return $base.URL::temporarySignedRoute('signed.media', now()->addHour(), [
            'post' => $post->id,
            'media' => $media->id,
        ], absolute: false);
    }
}
