<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;

class Listmonk extends SelfHostedArticle
{
    public function name(): string
    {
        return 'Listmonk';
    }

    protected function siteConfiguration(): string
    {
        return 'listmonk_site_urls';
    }

    protected function listSettings(): array
    {
        return ['lists'];
    }

    protected function settingsRules(): array
    {
        return [
            'settings.title' => ['nullable', 'string', 'max:128'],
            'settings.lists' => ['nullable', 'array', 'list', 'max:20'],
            'settings.lists.*' => ['integer', 'min:1', 'max:2147483647', 'distinct'],
            'settings.template' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    public function publishSettingsError(array $settings): ?string
    {
        if (($settings['title'] ?? '') === '') {
            return 'Add a campaign subject.';
        }

        return empty($settings['lists']) ? 'Add at least one Listmonk mailing list ID.' : null;
    }

    public function connect(array $credentials): array
    {
        $origin = $this->origin($credentials['url']);
        $token = $this->basicToken($credentials);
        $response = $this->siteClient($token)->get($origin.'/api/lists', ['per_page' => 1]);
        if (! $response->successful() || ! is_array($response->json('data.results'))) {
            throw new PublishException('Listmonk could not verify the API credentials and list access.', retryable: false);
        }

        return ['account_id' => hash('sha256', $origin), 'handle' => parse_url($origin, PHP_URL_HOST), 'access_token' => $token, 'service_origin' => $origin];
    }

    public function publish(Post $post): array
    {
        $token = $this->token($post);
        $origin = $this->origin((string) $post->connection->service_origin);
        $api = $origin.'/api/campaigns';
        $client = $this->siteClient($token);
        $id = $post->release_id;
        if ($id === null) {
            $id = $this->createCampaign($post, $client, $api);
        } else {
            $remote = $client->get($api.'/'.$id);
            if (! $remote->successful()) {
                throw new PublishException('Listmonk could not verify the saved campaign.', retryable: $remote->serverError() || $remote->status() === 429);
            }
            $status = $remote->json('data.status');
            if ($this->accepted($status)) {
                return $this->receipt($id, $api.'/'.$id.'/preview');
            }
            if ($status !== 'draft' || $post->provider_write_started_at !== null) {
                throw new PublishException('Check the saved campaign in Listmonk before attempting another send.', retryable: false);
            }
        }

        try {
            $started = $this->write($post, fn () => $client->put($api.'/'.$id.'/status', ['status' => 'running']));
        } catch (PublishException $exception) {
            if (! $exception->retryable && $this->writeClaim($post)->whereNotNull('provider_write_started_at')->exists()) {
                // With the campaign ID saved, the worker can read its status after an uncertain send.
                throw new PublishException('Listmonk did not confirm the send. Check the saved campaign.');
            }
            throw $exception;
        }
        if (! $this->accepted($started->json('data.status'))) {
            throw new PublishException('Listmonk did not confirm the send. Check the saved campaign.');
        }

        return $this->receipt($id, $api.'/'.$id.'/preview');
    }

    private function createCampaign(Post $post, PendingRequest $client, string $api): int
    {
        $settings = $post->provider_settings;
        $body = [
            'name' => $settings['title'], 'subject' => $settings['title'],
            'lists' => array_map('intval', $settings['lists']), 'type' => 'regular',
            'content_type' => 'html', 'body' => str_replace('{{', '&#123;&#123;', MarkdownContent::toHtml($post->content)), 'messenger' => 'email',
        ];
        if (isset($settings['template'])) {
            $body['template_id'] = (int) $settings['template'];
        }
        $created = $this->write($post, fn () => $client->post($api, $body));
        $id = $created->json('data.id');
        if (! is_int($id) || $id <= 0 || $created->json('data.status') !== 'draft') {
            throw new PublishException('Listmonk did not confirm a draft campaign. Check the campaign list.', retryable: false);
        }
        $saved = $this->writeClaim($post)->whereNull('release_id')->update(['release_id' => (string) $id, 'provider_write_started_at' => null]);
        if ($saved !== 1) {
            throw new PublishException('The Listmonk campaign could not be saved. Check the campaign list.', retryable: false);
        }

        return $id;
    }

    private function accepted(mixed $status): bool
    {
        return in_array($status, ['running', 'finished'], true);
    }
}
