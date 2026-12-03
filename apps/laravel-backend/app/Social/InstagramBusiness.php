<?php

namespace App\Social;

class InstagramBusiness extends InstagramChannel implements PageOAuth
{
    private const SCOPES = 'pages_show_list,pages_read_engagement,instagram_basic,instagram_content_publish';

    public function __construct(InstagramMedia $media, private FacebookPage $facebook)
    {
        parent::__construct($media);
    }

    public function name(): string
    {
        return 'Instagram (Facebook Business)';
    }

    public function enabled(): bool
    {
        $localFrontend = app()->environment('local')
            && preg_match('~\Ahttp://(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?/?\z~i', (string) config('postiz.frontend_url')) === 1;

        return (parent::enabled() || $localFrontend)
            && $this->facebook->enabled()
            && (bool) config('postiz.instagram_facebook_enabled');
    }

    public function authorizationUrl(string $state): string
    {
        return $this->facebook->authorizationFor($state, 'instagram', self::SCOPES);
    }

    public function connect(array $credentials): array
    {
        return ['access_token' => $this->facebook->exchangeMemberCode('instagram', $credentials['code'])];
    }

    public function pages(string $token): array
    {
        $accounts = [];
        foreach ($this->facebook->pageAccounts($token, ',instagram_business_account{id,username}') as $page) {
            $account = $page['instagram_business_account'] ?? [];
            $id = $account['id'] ?? null;
            if (! is_string($id) || ! preg_match('/\A[0-9]{1,30}\z/', $id)) {
                continue;
            }
            $name = $account['username'] ?? $page['name'];
            $accounts[$id] = [
                'id' => $id, 'pageId' => $page['id'], 'name' => $name, 'username' => $name,
                'picture' => ['data' => ['url' => '/no-picture.jpg']], 'access_token' => $page['access_token'],
            ];
        }

        if ($accounts === []) {
            throw new PublishException('No linked Instagram professional account was found. Link Instagram to your Facebook Page, then reconnect and grant access to that Page and Instagram account.', retryable: false);
        }

        return array_values($accounts);
    }

    public function pageCredentials(array $credentials, array $page): array
    {
        return ['account_id' => $page['id'], 'handle' => $page['name'], 'access_token' => $page['access_token']];
    }

    protected function graph(string $path): string
    {
        return $this->facebook->graph().$path;
    }
}
