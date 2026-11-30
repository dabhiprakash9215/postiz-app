<?php

namespace App\Ai;

use RuntimeException;

/**
 * AES-256-GCM encryption of stored AI credentials, with versioned keys so
 * the key can be rotated. The ciphertext is bound (as associated data) to
 * the row and column it belongs to, so a value copied into another user's
 * row or another column does not decrypt.
 *
 * Stored format: "v<version>:" . base64(iv[12] . tag[16] . ciphertext)
 */
class CredentialCipher
{
    private const CIPHER = 'aes-256-gcm';

    public function isConfigured(): bool
    {
        return $this->currentKey(false) !== null;
    }

    public function currentVersion(): int
    {
        return max(1, (int) config('ai.encryption_key_version', 1));
    }

    public function encrypt(string $plaintext, string $context): string
    {
        $key = $this->currentKey(true);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $context, 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Credential encryption failed.');
        }

        return 'v'.$this->currentVersion().':'.base64_encode($iv.$tag.$ciphertext);
    }

    public function decrypt(string $stored, string $context): string
    {
        if (! preg_match('/\Av(\d{1,5}):([A-Za-z0-9+\/=]+)\z/', $stored, $match)) {
            throw new RuntimeException('Stored credential has an unknown format.');
        }
        $key = $this->key((int) $match[1]);
        $raw = base64_decode($match[2], true);
        if ($key === null || $raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Stored credential cannot be decrypted with the configured keys.');
        }
        $plaintext = openssl_decrypt(substr($raw, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context);
        if ($plaintext === false) {
            throw new RuntimeException('Stored credential failed integrity verification.');
        }

        return $plaintext;
    }

    /** True when the value was written with an older key and should be re-encrypted. */
    public function needsRotation(string $stored): bool
    {
        return ! str_starts_with($stored, 'v'.$this->currentVersion().':');
    }

    private function currentKey(bool $required): ?string
    {
        $key = self::decodeKey((string) config('ai.encryption_key'));
        if ($key === null && $required) {
            throw new RuntimeException('AI_CREDENTIAL_ENCRYPTION_KEY must be set to base64 of 32 random bytes.');
        }

        return $key;
    }

    private function key(int $version): ?string
    {
        if ($version === $this->currentVersion()) {
            return $this->currentKey(false);
        }
        foreach (array_filter(array_map('trim', explode(',', (string) config('ai.previous_keys')))) as $entry) {
            [$entryVersion, $encoded] = array_pad(explode(':', $entry, 2), 2, '');
            if ((int) $entryVersion === $version) {
                return self::decodeKey($encoded);
            }
        }

        return null;
    }

    private static function decodeKey(string $encoded): ?string
    {
        $key = base64_decode(trim($encoded), true);

        return $key !== false && strlen($key) === 32 ? $key : null;
    }
}
