<?php

namespace App\Social;

use Illuminate\Support\Facades\Validator;

abstract class ArticleChannel extends DirectChannel implements MarkdownPublisher
{
    protected function tagLimit(): int
    {
        return 15;
    }

    public function fields(): array
    {
        return [['key' => 'apiKey', 'label' => 'API key', 'type' => 'password', 'validation' => '/^\\S{8,}$/']];
    }

    public function rules(): array
    {
        return ['apiKey' => ['required', 'string', 'min:8', 'max:512', 'regex:/\A[!-~]+\z/']];
    }

    public function settings(array $settings): array
    {
        foreach ($this->listSettings() as $field) {
            if (is_string($settings[$field] ?? null)) {
                $settings[$field] = preg_split('/\s*,\s*/', trim($settings[$field]), -1, PREG_SPLIT_NO_EMPTY);
            }
        }

        return Validator::make(['settings' => $settings], $this->settingsRules())->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return ($settings['title'] ?? '') === '' ? 'Add an article title.' : null;
    }

    protected function listSettings(): array
    {
        return ['tags'];
    }

    protected function settingsRules(): array
    {
        return [
            'settings.title' => ['nullable', 'string', 'max:128'],
            'settings.canonical' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.cover' => ['nullable', 'url:https', 'max:2048'],
            'settings.tags' => ['nullable', 'array', 'list', 'max:'.$this->tagLimit()],
            'settings.tags.*' => ['required', 'string', 'distinct:ignore_case', 'regex:'.$this->tagPattern()],
        ];
    }

    protected function tagPattern(): string
    {
        return '/\A[a-z0-9][a-z0-9-]{0,39}\z/i';
    }

    protected function receipt(mixed $id, mixed $url): array
    {
        if ((! is_string($id) && ! is_int($id)) || trim((string) $id) === '' || strlen((string) $id) > 255) {
            throw new PublishException($this->name().' did not return a usable article receipt.', retryable: false);
        }

        $link = is_string($url) && strlen($url) <= 255 && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL);

        return ['id' => (string) $id, 'url' => $link ? $url : null];
    }
}
