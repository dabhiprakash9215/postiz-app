<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;

class Reddit extends OAuthChannel implements Comments, MarkdownPublisher
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const OAUTH_API = 'https://oauth.reddit.com/';
    private const WEBSITE = 'https://www.reddit.com/';

    public function name(): string
    {
        return 'Reddit';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.reddit_client_id') && (bool) config('postiz.reddit_client_secret')
            && (bool) config('postiz.reddit_user_agent')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function authorizationUrl(string $state): string
    {
        return self::WEBSITE.'api/v1/authorize?'.http_build_query([
            'client_id' => config('postiz.reddit_client_id'), 'redirect_uri' => $this->oauthCallback('reddit'),
            'response_type' => 'code', 'state' => $state, 'duration' => 'permanent', 'scope' => 'identity submit',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function settings(array $settings): array
    {
        if (is_string($settings['subreddit'] ?? null)) {
            $settings['subreddit'] = preg_replace('~\A/?r/~i', '', trim($settings['subreddit']));
        }

        return Validator::make(['settings' => $settings], [
            'settings.title' => ['nullable', 'string', 'max:300'],
            'settings.subreddit' => ['nullable', 'string', 'regex:/\A[a-z0-9_]{2,21}\z/i'],
            'settings.flair_id' => ['nullable', 'uuid'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        if (trim($settings['title'] ?? '') === '') {
            return 'Add a Reddit post title.';
        }

        return empty($settings['subreddit']) ? 'Choose a subreddit.' : null;
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('reddit'),
        ]));
        $profile = $this->client()->withToken($session['access_token'])->get(self::OAUTH_API.'api/v1/me');
        $id = $profile->json('id');
        $handle = $profile->json('name');
        if (! $profile->successful() || ! $this->validId($id) || ! is_string($handle) || ! preg_match('/\A[a-z0-9_-]{1,30}\z/i', $handle)) {
            throw new PublishException('Reddit did not return the authorized profile.', retryable: false);
        }

        return ['account_id' => $id, 'handle' => $handle] + $session + ['refresh_token' => null];
    }

    public function publish(Post $post): array
    {
        $settings = $post->provider_settings ?? [];
        $error = $this->publishSettingsError($settings);
        if ($error !== null || $post->attachments->isNotEmpty()) {
            throw new PublishException($error ?? 'Reddit supports text posts in this channel.', retryable: false);
        }
        $token = $this->refreshableToken($post, $this->renew(...));
        $form = [
            'api_type' => 'json', 'kind' => 'self', 'sr' => $settings['subreddit'],
            'title' => $settings['title'], 'text' => $post->content,
        ];
        if (! empty($settings['flair_id'])) {
            $form['flair_id'] = $settings['flair_id'];
        }
        $response = $this->write($post, fn () => $this->client()->withToken($token)->asForm()->post(self::OAUTH_API.'api/submit', $form));
        $id = $response->json('json.data.id');
        $fullname = $response->json('json.data.name');
        if ($id === null && is_string($fullname) && str_starts_with($fullname, 't3_')) {
            $id = substr($fullname, 3);
        }
        $errors = $response->json('json.errors');
        if ($id === null && is_array($errors) && $errors !== []) {
            $this->writeClaim($post)->update(['provider_write_started_at' => null]);
            throw new PublishException('Reddit rejected the post. Check the subreddit rules, flair and account permissions.', retryable: false);
        }
        if (! $this->validId($id)) {
            throw new PublishException('Reddit did not return a usable post receipt.', retryable: false);
        }

        return ['id' => $id, 'url' => self::WEBSITE.'comments/'.$id.'/'];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS comments on the submission itself (thing_id t3_<root>), not on the previous comment.
        if (! $this->validId($rootId) || $post->attachments->isNotEmpty()) {
            throw new PublishException('Reddit comments are text only and need a published submission.', retryable: false);
        }
        $token = $this->refreshableToken($post, $this->renew(...));
        $response = $this->write($post, fn () => $this->client()->withToken($token)->asForm()->post(self::OAUTH_API.'api/comment', [
            'api_type' => 'json', 'thing_id' => 't3_'.$rootId, 'text' => $post->content,
        ]));
        $id = $response->json('json.data.things.0.data.id');
        $errors = $response->json('json.errors');
        if ($id === null && is_array($errors) && $errors !== []) {
            $this->writeClaim($post)->update(['provider_write_started_at' => null]);
            throw new PublishException('Reddit rejected the comment. Check the subreddit rules and account permissions.', retryable: false);
        }
        if (! $this->validId($id)) {
            throw new PublishException('Reddit did not return a usable comment receipt.', retryable: false);
        }
        $permalink = $response->json('json.data.things.0.data.permalink');

        return ['id' => $id, 'url' => is_string($permalink) && preg_match('~\A/r/[A-Za-z0-9_]{2,21}/comments/[A-Za-z0-9/_-]+\z~', $permalink) === 1
            ? rtrim(self::WEBSITE, '/').$permalink : self::WEBSITE.'comments/'.$rootId.'/_/'.$id.'/'];
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    protected function client(): PendingRequest
    {
        return parent::client()->withUserAgent(config('postiz.reddit_user_agent'));
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->withBasicAuth(config('postiz.reddit_client_id'), config('postiz.reddit_client_secret'))
            ->asForm()->post(self::WEBSITE.'api/v1/access_token', $form);
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-z0-9]{1,30}\z/i', $id) === 1;
    }
}
