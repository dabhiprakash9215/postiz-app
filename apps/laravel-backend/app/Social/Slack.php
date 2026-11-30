<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

class Slack extends DirectChannel implements Comments
{
    private const API = 'https://slack.com/api/';
    private const TS = '/\A[0-9]+\.[0-9]+\z/';

    public function name(): string
    {
        return 'Slack';
    }

    public function fields(): array
    {
        return [
            ['key' => 'channel', 'label' => 'Slack channel ID', 'type' => 'text', 'validation' => '/^[CG][A-Z0-9]+$/', 'hint' => 'Invite your Slack bot to this channel first.'],
            ['key' => 'token', 'label' => 'Bot token', 'type' => 'password', 'validation' => '/^xoxb-[A-Za-z0-9-]+$/'],
        ];
    }

    public function rules(): array
    {
        return [
            'channel' => ['required', 'string', 'regex:/\A[CG][A-Z0-9]{2,31}\z/'],
            'token' => ['required', 'string', 'regex:/\Axoxb-[A-Za-z0-9-]{12,250}\z/'],
        ];
    }

    public function connect(array $credentials): array
    {
        $channel = $this->result($this->api($credentials['token'])->get(self::API.'conversations.info', ['channel' => $credentials['channel']]))['channel'] ?? [];
        if (($channel['id'] ?? null) !== $credentials['channel'] || ($channel['is_member'] ?? false) !== true
            || ($channel['is_archived'] ?? false) || ($channel['is_im'] ?? false) || ($channel['is_mpim'] ?? false)) {
            throw new PublishException('Invite the Slack bot to an active Slack channel before connecting.', retryable: false);
        }

        return ['account_id' => $channel['id'], 'handle' => '#'.($channel['name'] ?? $channel['id']), 'access_token' => $credentials['token']];
    }

    public function publish(Post $post): array
    {
        $channel = $post->connection->account_id;
        $token = $this->token($post);
        if ($post->attachments->isEmpty()) {
            return $this->message($post, $token, null);
        }

        if ($post->provider_write_started_at !== null) {
            throw new PublishException('Check Slack for this post before sending it again.', retryable: false);
        }
        $files = $post->attachments->map(fn (Media $media) => $this->stage($token, $media))->all();
        $response = $this->write($post, fn () => $this->api($token)->asForm()->post(self::API.'files.completeUploadExternal', [
            'files' => json_encode($files, JSON_THROW_ON_ERROR), 'channel_id' => $channel,
            'initial_comment' => strtr($post->content, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']),
        ]));
        $file = $this->result($response)['files'][0] ?? [];
        if (($file['id'] ?? null) !== $files[0]['id']) {
            throw new PublishException('Slack did not return a usable file receipt.', retryable: false);
        }
        $link = $file['permalink'] ?? '';

        return ['id' => $file['id'], 'url' => is_string($link) && preg_match('~\Ahttps://(?:[a-z0-9-]+\.)?slack\.com/~', $link) ? $link : null];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS threads under the previous comment, or the post for the first one.
        // An image post's receipt is a file id, which Slack cannot thread under.
        $thread = $previousId ?? $rootId;
        if (! preg_match(self::TS, $thread)) {
            throw new PublishException('Slack can only thread comments under a text message.', retryable: false);
        }

        return $this->message($post, $this->token($post), $thread);
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function message(Post $post, string $token, ?string $thread): array
    {
        $channel = $post->connection->account_id;
        $response = $this->write($post, fn () => $this->api($token)->post(self::API.'chat.postMessage', [
            'channel' => $channel, 'text' => $post->content, 'mrkdwn' => false, 'unfurl_links' => false, 'unfurl_media' => false,
        ] + ($thread ? ['thread_ts' => $thread] : [])));
        $ts = $this->result($response)['ts'] ?? null;
        if (! is_string($ts) || ! preg_match(self::TS, $ts)) {
            throw new PublishException('Slack did not return a usable message receipt.', retryable: false);
        }

        return ['id' => $ts, 'url' => 'https://app.slack.com/archives/'.$channel.'/p'.str_replace('.', '', $ts)];
    }

    private function stage(string $token, Media $media): array
    {
        $bytes = $this->image($media);
        $name = basename($media->disk_path);
        $response = $this->api($token)->asForm()->post(self::API.'files.getUploadURLExternal', [
            'filename' => $name, 'length' => strlen($bytes), 'alt_txt' => $media->pivot->alt ?? $media->alt ?? '',
        ]);
        $data = $this->result($response);
        if (! is_string($data['file_id'] ?? null) || ! preg_match('/\AF[A-Z0-9]{2,31}\z/', $data['file_id'])
            || ! is_string($data['upload_url'] ?? null) || ! preg_match('~\Ahttps://files\.slack\.com/upload/v1/[A-Za-z0-9_./%+?&=\-]+\z~', $data['upload_url'])) {
            throw new PublishException('Slack did not return a usable upload destination.', retryable: false);
        }
        $upload = $this->client()->withBody($bytes, 'application/octet-stream')->post($data['upload_url']);
        if (! $upload->successful()) {
            throw new PublishException('Slack could not stage the image.', retryable: $upload->serverError());
        }

        return ['id' => $data['file_id'], 'title' => $media->original_name];
    }

    private function result(Response $response): array
    {
        if ($response->status() === 429) {
            $delay = $response->header('Retry-After');
            throw new PublishException('Slack is rate limiting this channel.', retryAfter: is_numeric($delay) ? max(1, min(86400, (int) $delay)) : 60);
        }
        if (! $response->successful() || $response->json('ok') !== true) {
            throw new PublishException('Slack rejected the request. Check the bot scopes and channel membership.', retryable: $response->serverError());
        }

        return $response->json();
    }

    private function api(string $token): PendingRequest
    {
        return $this->client()->withToken($token);
    }
}
