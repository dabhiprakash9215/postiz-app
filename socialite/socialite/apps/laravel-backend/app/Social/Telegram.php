<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\Response;

class Telegram extends DirectChannel implements Comments
{
    private const TOKEN = '/\A[0-9]{5,20}:[A-Za-z0-9_-]{20,100}\z/';

    public function name(): string
    {
        return 'Telegram';
    }

    public function fields(): array
    {
        return [
            ['key' => 'chat', 'label' => 'Chat ID or @username', 'type' => 'text', 'validation' => '/^(?:-\\d+|@[A-Za-z][A-Za-z0-9_]+)$/', 'hint' => 'Add your bot as an administrator of the channel or group.'],
            ['key' => 'token', 'label' => 'Bot token', 'type' => 'password', 'validation' => '/^\\d+:[A-Za-z0-9_-]+$/'],
        ];
    }

    public function rules(): array
    {
        return [
            'chat' => ['required', 'string', 'regex:/\A(?:-[0-9]{1,16}|@[A-Za-z][A-Za-z0-9_]{4,31})\z/'],
            'token' => ['required', 'string', 'regex:'.self::TOKEN],
        ];
    }

    public function connect(array $credentials): array
    {
        $token = $credentials['token'];
        $chat = $this->result($this->client()->post($this->url($token, 'getChat'), ['chat_id' => $credentials['chat']]));
        $bot = $this->result($this->client()->post($this->url($token, 'getMe')));
        if (! in_array($chat['type'] ?? null, ['channel', 'group', 'supergroup'], true)
            || ! is_int($chat['id'] ?? null) || $chat['id'] >= 0 || ! is_int($bot['id'] ?? null)) {
            throw new PublishException('Telegram could not verify the bot and target chat.', retryable: false);
        }
        $member = $this->result($this->client()->post($this->url($token, 'getChatMember'), ['chat_id' => $chat['id'], 'user_id' => $bot['id']]));
        $canPost = ($member['status'] ?? '') === 'creator' || (($member['status'] ?? '') === 'administrator'
            && ($chat['type'] !== 'channel' || ($member['can_post_messages'] ?? false) === true));
        if (! $canPost) {
            throw new PublishException('Give the Telegram bot administrator and posting access to this chat.', retryable: false);
        }

        return ['account_id' => (string) $chat['id'], 'handle' => $chat['title'] ?? $credentials['chat'], 'access_token' => $token];
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS replies to the previous comment, or to the post for the first one.
        return $this->send($post, (int) ($previousId ?? $rootId));
    }

    public function commentAttachmentLimit(): int
    {
        return 4;
    }

    private function send(Post $post, ?int $replyTo): array
    {
        $client = $this->client();
        $body = ['chat_id' => $post->connection->account_id] + ($replyTo ? ['reply_to_message_id' => $replyTo] : []);
        $method = 'sendMessage';
        $count = $post->attachments->count();
        if ($count === 0) {
            $body['text'] = $post->content;
        } elseif ($count === 1) {
            $method = 'sendPhoto';
            $media = $post->attachments->first();
            $client->attach('photo', $this->image($media), basename($media->disk_path), ['Content-Type' => $media->mime_type]);
            $body['caption'] = $post->content;
        } else {
            $method = 'sendMediaGroup';
            $album = [];
            foreach ($post->attachments as $index => $media) {
                $part = 'image'.$index;
                $client->attach($part, $this->image($media), basename($media->disk_path), ['Content-Type' => $media->mime_type]);
                $album[] = ['type' => 'photo', 'media' => 'attach://'.$part] + ($index === 0 ? ['caption' => $post->content] : []);
            }
            $body['media'] = json_encode($album, JSON_THROW_ON_ERROR);
        }

        $url = $this->url($this->token($post), $method);
        $response = $this->write($post, fn () => $client->post($url, $body));
        $result = $this->result($response);
        $message = $count > 1 ? ($result[0] ?? []) : $result;
        $id = $message['message_id'] ?? null;
        if (! is_int($id) || $id <= 0) {
            throw new PublishException('Telegram did not return a usable message receipt.', retryable: false);
        }

        $username = $message['chat']['username'] ?? '';
        $chatId = $post->connection->account_id;
        $url = match (true) {
            is_string($username) && preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}\z/', $username) === 1 => 'https://t.me/'.$username.'/'.$id,
            str_starts_with($chatId, '-100') => 'https://t.me/c/'.substr($chatId, 4).'/'.$id,
            default => null,
        };

        return ['id' => (string) $id, 'url' => $url];
    }

    private function result(Response $response): array
    {
        $result = $response->json('result');
        if (! $response->successful() || $response->json('ok') !== true || ! is_array($result)) {
            throw new PublishException('Telegram rejected the request or returned an incomplete response.', retryable: false);
        }

        return $result;
    }

    private function url(string $token, string $method): string
    {
        if (! preg_match(self::TOKEN, $token)) {
            throw new PublishException('Reconnect the Telegram bot before publishing.', retryable: false);
        }

        return 'https://api.telegram.org/bot'.$token.'/'.$method;
    }
}
