<?php

namespace App\Social;

use App\Models\Post;

class Nostr extends DirectChannel
{
    private const HEX_KEY_PATTERN = '/\A[a-f0-9]{64}\z/i';

    public function name(): string
    {
        return 'Nostr';
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [[
            'key' => 'password',
            'label' => 'Nostr private key (64-char hex)',
            'type' => 'password',
            'validation' => '/^[a-f0-9]{64}$/i',
            'hint' => 'Provide the 64-character hex private key from your Nostr client (e.g., iris.to or damus).',
        ]];
    }

    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'regex:'.self::HEX_KEY_PATTERN],
        ];
    }

    public function connect(array $credentials): array
    {
        $hexKey = strtolower(trim((string) $credentials['password']));
        $accountId = hash('sha256', 'nostr:'.$hexKey);

        return [
            'account_id' => substr($accountId, 0, 32),
            'handle' => 'nostr:'.substr($accountId, 0, 12),
            'access_token' => $hexKey,
        ];
    }

    public function publish(Post $post): array
    {
        $hexKey = $this->token($post);
        if (! preg_match(self::HEX_KEY_PATTERN, $hexKey)) {
            throw new PublishException('Invalid Nostr private key. Reconnect your Nostr channel.', retryable: false);
        }

        // Pure PHP shared hosting lacks native secp256k1 BIP-340 Schnorr signing + persistent WebSocket relays.
        // Fail cleanly without risking duplicate relay writes until a relay bridge URL is configured.
        $bridgeUrl = rtrim((string) config('postiz.nostr_bridge_url', ''), '/');
        if ($bridgeUrl === '') {
            throw new PublishException('Nostr relay publishing requires NOSTR_BRIDGE_URL or the Node.js relay worker.', retryable: false);
        }

        $response = $this->write($post, fn () => $this->client()->post($bridgeUrl.'/publish', [
            'privateKey' => $hexKey,
            'content' => $post->content,
        ]));

        $data = $response->json();

        return $this->receipt($data['id'] ?? null, $data['url'] ?? null);
    }
}
