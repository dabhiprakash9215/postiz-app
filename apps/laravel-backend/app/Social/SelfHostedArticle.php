<?php

namespace App\Social;

use Illuminate\Http\Client\PendingRequest;

abstract class SelfHostedArticle extends ArticleChannel
{
    abstract protected function siteConfiguration(): string;

    public function enabled(): bool
    {
        return $this->sites() !== [];
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Site URL', 'validation' => '/^https:\\/\\//', 'type' => 'text'],
            ['key' => 'username', 'label' => 'Username', 'validation' => '/^.+$/', 'type' => 'text'],
            ['key' => 'password', 'label' => 'Application password or API token', 'validation' => '/^.+$/', 'type' => 'password'],
        ];
    }

    public function rules(): array
    {
        return [
            'url' => ['required', 'url:https', 'max:255'],
            'username' => ['required', 'string', 'max:191', 'regex:/\A[^:\x00-\x1f\x7f]+\z/'],
            'password' => ['required', 'string', 'max:512', 'regex:/\A[^\x00-\x1f\x7f]+\z/'],
        ];
    }

    protected function origin(string $url): string
    {
        $origin = rtrim(trim($url), '/');
        if (! in_array($origin, $this->sites(), true)) {
            throw new PublishException('This '.$this->name().' site is unavailable in the server configuration.', retryable: false);
        }

        return $origin;
    }

    protected function basicToken(array $credentials): string
    {
        return base64_encode($credentials['username'].':'.$credentials['password']);
    }

    protected function siteClient(string $token): PendingRequest
    {
        return $this->client()->withToken($token, 'Basic');
    }

    private function sites(): array
    {
        $sites = explode(',', (string) config('postiz.'.$this->siteConfiguration()));

        return array_values(array_filter(array_map(static fn (string $site): string => rtrim(trim($site), '/'), $sites),
            static fn (string $site): bool => strlen($site) <= 255 && filter_var($site, FILTER_VALIDATE_URL) !== false
                && preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?(?:/[a-z0-9._/-]*)?\z~i', $site) === 1));
    }
}
