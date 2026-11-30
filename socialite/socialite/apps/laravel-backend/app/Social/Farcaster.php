<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Validator;

class Farcaster extends DirectChannel implements Comments, PublishSettings
{
    private const API = 'https://api.neynar.com/v2/farcaster/';
    private const SIGNER_PATTERN = '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/i';

    public function name(): string
    {
        return 'Farcaster';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.neynar_secret_key');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [[
            'key' => 'signerUuid', 'label' => 'Approved Neynar signer UUID', 'type' => 'password',
            'validation' => '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i',
            'hint' => 'Use a signer already approved for your Farcaster account and issued under this Neynar API key.',
        ]];
    }

    public function rules(): array
    {
        return ['signerUuid' => ['required', 'string', 'regex:'.self::SIGNER_PATTERN]];
    }

    public function connect(array $credentials): array
    {
        $signer = strtolower($credentials['signerUuid']);
        $client = $this->neynar();
        $lookup = $client->get(self::API.'signer/', ['signer_uuid' => $signer]);
        $fid = $lookup->json('fid');
        if (! $lookup->successful() || $lookup->json('status') !== 'approved' || $lookup->json('signer_uuid') !== $signer || ! is_int($fid) || $fid < 1) {
            throw new PublishException('Neynar could not verify an approved signer for this app.', retryable: false);
        }
        $profile = $client->get(self::API.'user/bulk/', ['fids' => $fid]);
        $handle = $profile->json('users.0.username');
        if (! $profile->successful() || $profile->json('users.0.fid') !== $fid || ! $this->validHandle($handle)) {
            throw new PublishException('Neynar did not confirm the signer’s Farcaster profile.', retryable: false);
        }

        return ['account_id' => (string) $fid, 'handle' => $handle, 'access_token' => $signer];
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.channel' => ['nullable', 'string', 'max:80', 'regex:/\A[a-zA-Z0-9][a-zA-Z0-9_-]*\z/'],
            'settings.embed1' => ['nullable', 'url:https', 'max:1024'],
            'settings.embed2' => ['nullable', 'url:https', 'max:1024'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        return null;
    }

    public function publish(Post $post): array
    {
        return $this->send($post, null);
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        // NestJS casts a reply to the previous comment, or to the root cast for the first one.
        $parent = $previousId ?? $rootId;
        if (! preg_match('/\A0x[a-fA-F0-9]{40}\z/', $parent) || $post->attachments->isNotEmpty()) {
            throw new PublishException('Farcaster replies are text only and need a published cast.', retryable: false);
        }

        return $this->send($post, $parent);
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function send(Post $post, ?string $parent): array
    {
        if (! $this->enabled()) {
            throw new PublishException('Farcaster is unavailable in the server configuration.', retryable: false);
        }
        $signer = $this->token($post);
        // Replies carry only text and their parent, like NestJS comment().
        $settings = $parent === null ? ($post->provider_settings ?? []) : [];
        $embeds = array_values(array_unique(array_filter([$settings['embed1'] ?? null, $settings['embed2'] ?? null])));
        $payload = [
            'signer_uuid' => $signer, 'text' => $post->content,
            'idem' => substr(hash('sha256', 'farcaster:'.$post->id), 0, 16),
            ...($parent !== null ? ['parent' => $parent] : []),
            ...(! empty($settings['channel']) ? ['channel_id' => $settings['channel']] : []),
            ...($embeds !== [] ? ['embeds' => array_map(static fn (string $url) => ['url' => $url], $embeds)] : []),
        ];
        $response = $this->write($post, fn () => $this->neynar()->post(self::API.'cast/', $payload));
        $hash = $response->json('cast.hash');
        $handle = $response->json('cast.author.username');
        if ($response->json('success') !== true || ! is_string($hash) || ! preg_match('/\A0x[a-fA-F0-9]{40}\z/', $hash)
            || (string) $response->json('cast.author.fid') !== $post->connection->account_id) {
            throw new PublishException('Neynar did not return a usable cast receipt for the connected account.', retryable: false);
        }
        $username = $this->validHandle($handle) ? $handle : $post->connection->handle;

        return ['id' => $hash, 'url' => 'https://farcaster.xyz/'.$username.'/'.$hash];
    }

    private function neynar(): PendingRequest
    {
        return $this->client()->withHeader('x-api-key', config('postiz.neynar_secret_key'));
    }

    private function validHandle(mixed $handle): bool
    {
        return is_string($handle) && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,127}\z/', $handle) === 1;
    }
}
