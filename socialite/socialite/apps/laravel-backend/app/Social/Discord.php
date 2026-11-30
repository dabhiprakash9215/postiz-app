<?php

namespace App\Social;

use App\Models\Post;

class Discord extends DirectChannel implements Comments
{
    private const WEBHOOK = '~\Ahttps://discord\.com/api/(?:v10/)?webhooks/([0-9]{17,20})/([A-Za-z0-9_-]{30,160})\z~';

    public function name(): string
    {
        return 'Discord';
    }

    public function fields(): array
    {
        return [['key' => 'webhook', 'label' => 'Incoming webhook URL', 'type' => 'password', 'validation' => '/^https:\/\/discord\.com\//',
            'hint' => 'Create an incoming webhook for the target Discord text channel.']];
    }

    public function rules(): array
    {
        return ['webhook' => ['required', 'string', 'regex:'.self::WEBHOOK]];
    }

    public function connect(array $credentials): array
    {
        preg_match(self::WEBHOOK, $credentials['webhook'], $parts);
        [, $id, $token] = $parts;
        $url = $this->url($id, $token);
        $response = $this->client()->get($url);
        $webhook = $response->json();
        if (! $response->successful() || ($webhook['id'] ?? null) !== $id || ($webhook['type'] ?? null) !== 1
            || ! $this->snowflake($webhook['guild_id'] ?? null) || ! $this->snowflake($webhook['channel_id'] ?? null)) {
            throw new PublishException('Discord could not verify the incoming webhook.', retryable: false);
        }

        return [
            'account_id' => $id, 'handle' => $webhook['name'] ?? 'Discord channel', 'access_token' => $token,
            'provider_data' => ['guild_id' => $webhook['guild_id']],
        ];
    }

    public function publish(Post $post): array
    {
        return $this->send($post);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS opens a thread on the root message with a bot token. An incoming
        // webhook cannot create threads, so comments follow in the same channel.
        return $this->send($post);
    }

    public function commentAttachmentLimit(): int
    {
        return 4;
    }

    private function send(Post $post): array
    {
        $client = $this->client();
        $body = ['content' => $post->content, 'allowed_mentions' => ['parse' => []]];
        if ($post->attachments->isNotEmpty()) {
            $body['attachments'] = [];
            foreach ($post->attachments as $index => $media) {
                $name = basename($media->disk_path);
                $client->attach('files['.$index.']', $this->image($media), $name, ['Content-Type' => $media->mime_type]);
                $body['attachments'][] = ['id' => $index, 'filename' => $name, 'description' => $media->pivot->alt ?? $media->alt ?? ''];
            }
            $body = ['payload_json' => json_encode($body, JSON_THROW_ON_ERROR)];
        }

        $url = $this->url($post->connection->account_id, $this->token($post));
        $response = $this->write($post, fn () => $client->post($url.'?wait=true', $body));
        $message = $response->json();
        $guildId = $message['guild_id'] ?? $post->connection->provider_data['guild_id'] ?? null;
        if (! $this->snowflake($message['id'] ?? null) || ! $this->snowflake($message['channel_id'] ?? null) || ! $this->snowflake($guildId)) {
            throw new PublishException('Discord did not return a usable message receipt.', retryable: false);
        }

        return ['id' => $message['id'], 'url' => 'https://discord.com/channels/'.$guildId.'/'.$message['channel_id'].'/'.$message['id']];
    }

    private function url(string $id, string $token): string
    {
        return 'https://discord.com/api/v10/webhooks/'.rawurlencode($id).'/'.rawurlencode($token);
    }

    private function snowflake(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{17,20}\z/', $value) === 1;
    }
}
