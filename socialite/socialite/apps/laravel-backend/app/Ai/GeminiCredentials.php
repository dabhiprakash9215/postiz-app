<?php

namespace App\Ai;

use App\Models\AiConnection;

/**
 * The decrypted credential of ONE request. Built per request and never kept
 * in a shared or static place, so concurrent requests of different users
 * cannot see each other's credentials.
 */
final class GeminiCredentials
{
    public function __construct(
        public readonly string $authType,
        #[\SensitiveParameter] private readonly string $secret,
        public readonly ?string $quotaProject = null,
        public readonly ?string $connectionId = null,
        public readonly ?string $userId = null,
    ) {}

    /** @return array<string, string> */
    public function headers(): array
    {
        if ($this->authType === AiConnection::API_KEY) {
            return ['x-goog-api-key' => $this->secret];
        }

        // OAuth: usage and billing go to the user's own Cloud project.
        return array_filter([
            'Authorization' => 'Bearer '.$this->secret,
            'x-goog-user-project' => $this->quotaProject,
        ]);
    }

    public function __debugInfo(): array
    {
        return ['authType' => $this->authType, 'secret' => '[redacted]', 'quotaProject' => $this->quotaProject, 'connectionId' => $this->connectionId];
    }
}
