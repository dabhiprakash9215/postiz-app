<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\Response;
use Normalizer;

class X extends OAuthChannel implements Comments
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const API = 'https://api.x.com/2/';

    public function name(): string
    {
        return 'X (Twitter)';
    }

    public static function exceedsStandardPostLimit(string $text): bool
    {
        $text = Normalizer::normalize($text) ?: $text;
        $text = preg_replace('~https?://[^\s<>]+~iu', str_repeat('x', 23), $text) ?? $text;
        $emoji = '\p{Extended_Pictographic}\x{FE0F}?\p{Emoji_Modifier}?';
        $text = preg_replace('/(?:'.$emoji.'(?:\x{200D}'.$emoji.')*|\p{Regional_Indicator}{2}|[#*0-9]\x{FE0F}?\x{20E3})/u', 'xx', $text) ?? $text;
        $singleWeight = preg_match_all('/[\x{0000}-\x{10FF}\x{2000}-\x{200D}\x{2010}-\x{201F}\x{2032}-\x{2037}]/u', $text);

        return 2 * mb_strlen($text, 'UTF-8') - $singleWeight > 280;
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.x_oauth_client_id') && (bool) config('postiz.x_oauth_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://x.com/i/oauth2/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => config('postiz.x_oauth_client_id'),
            'redirect_uri' => $this->oauthCallback('x'), 'state' => $state,
            'scope' => 'tweet.read tweet.write users.read media.write offline.access',
            'code_challenge' => $this->pkceChallenge('x', $state),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'],
            'redirect_uri' => $this->oauthCallback('x'), 'code_verifier' => $this->pkceVerifier('x', $credentials['state']),
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get(self::API.'users/me');
        $id = $profile->json('data.id');
        $handle = $profile->json('data.username');
        if (! $profile->successful() || ! $this->validId($id) || ! is_string($handle) || ! preg_match('/\A[a-z0-9_]{1,15}\z/i', $handle)) {
            throw new PublishException('X did not return the authorized profile.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => $handle] + $session + ['refresh_token' => null];
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS replies to the previous comment, or to the post for the first one.
        $replyTo = $previousId ?? $rootId;
        if (! $this->validId($replyTo)) {
            throw new PublishException('X did not keep a usable receipt for the post to reply to.', retryable: false);
        }

        return $this->send($post, $replyTo);
    }

    public function commentAttachmentLimit(): int
    {
        return 4;
    }

    private function send(Post $post, ?string $replyTo): array
    {
        $token = $this->refreshableToken($post, $this->renew(...));
        $payload = ($post->content === '' ? [] : ['text' => $post->content])
            + ($replyTo !== null ? ['reply' => ['in_reply_to_tweet_id' => $replyTo]] : []);
        $ids = [];
        foreach ($post->attachments as $image) {
            $bytes = $this->image($image);
            if (strlen($bytes) > 5 * 1024 * 1024) {
                throw new PublishException('X images must be 5 MB or smaller.', retryable: false);
            }
            $upload = $this->client()->withToken($token)->post(self::API.'media/upload', [
                'media' => base64_encode($bytes), 'media_category' => 'tweet_image',
            ]);
            $id = $upload->json('data.id');
            if (! $upload->successful() || ! $this->validId($id)) {
                throw new PublishException('X could not upload the image.', retryable: $upload->serverError() || $upload->status() === 429);
            }
            $ids[] = $id;
        }
        if ($ids !== []) {
            $payload['media'] = ['media_ids' => $ids];
        }
        $response = $this->write($post, fn () => $this->client()->withToken($token)->post(self::API.'tweets', $payload));
        $id = $response->json('data.id');
        if (! $this->validId($id)) {
            throw new PublishException('X did not return a usable post receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => 'https://x.com/i/web/status/'.$id];
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->withBasicAuth(config('postiz.x_oauth_client_id'), config('postiz.x_oauth_client_secret'))
            ->asForm()->post(self::API.'oauth2/token', $form);
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9]{1,30}\z/', $id) === 1;
    }
}
