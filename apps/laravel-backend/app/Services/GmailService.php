<?php

namespace App\Services;

use App\Models\GmailAccount;
use App\Models\GmailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GmailService
{
    public function isConfigured(): bool
    {
        return (bool) (config('postiz.google_client_id') && config('postiz.google_client_secret'));
    }

    public function redirectUri(): string
    {
        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');

        return $frontend.'/integrations/gmail/callback';
    }

    public function authUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET must be configured.');
        }

        $query = http_build_query([
            'client_id' => config('postiz.google_client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => implode(' ', [
                'https://www.googleapis.com/auth/userinfo.email',
                'https://www.googleapis.com/auth/userinfo.profile',
                'https://www.googleapis.com/auth/gmail.readonly',
                'https://www.googleapis.com/auth/gmail.send',
            ]),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.$query;
    }

    public function exchangeCode(string $code): array
    {
        $tokenResponse = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => config('postiz.google_client_id'),
            'client_secret' => config('postiz.google_client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);

        if (! $tokenResponse->successful()) {
            throw new RuntimeException('Google OAuth token exchange failed: '.$tokenResponse->body());
        }

        $tokens = $tokenResponse->json();
        $accessToken = $tokens['access_token'] ?? null;
        if (! $accessToken) {
            throw new RuntimeException('Google OAuth response did not contain an access token.');
        }

        $profileResponse = Http::withToken($accessToken)->timeout(15)->get('https://www.googleapis.com/oauth2/v2/userinfo');
        if (! $profileResponse->successful()) {
            throw new RuntimeException('Failed to fetch Google user profile: '.$profileResponse->body());
        }

        $profile = $profileResponse->json();

        return [
            'access_token' => $accessToken,
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'expires_in' => (int) ($tokens['expires_in'] ?? 3600),
            'email' => $profile['email'] ?? '',
            'name' => $profile['name'] ?? ($profile['email'] ?? ''),
            'picture' => $profile['picture'] ?? null,
        ];
    }

    public function validAccessToken(GmailAccount $account): string
    {
        $accessToken = $account->getDecryptedAccessToken();
        if ($account->token_expires_at && $account->token_expires_at->gt(now()->addSeconds(60))) {
            return $accessToken;
        }

        $refreshToken = $account->getDecryptedRefreshToken();
        if (! $refreshToken) {
            return $accessToken;
        }

        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('postiz.google_client_id'),
            'client_secret' => config('postiz.google_client_secret'),
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Failed to refresh Google token: '.$response->body());
        }

        $data = $response->json();
        $newAccessToken = $data['access_token'] ?? null;
        if (! $newAccessToken) {
            throw new RuntimeException('Google refresh response missing access_token.');
        }

        $account->setRawTokens($newAccessToken, $data['refresh_token'] ?? null);
        $account->token_expires_at = now()->addSeconds((int) ($data['expires_in'] ?? 3600));
        $account->save();

        return $newAccessToken;
    }

    public function syncMessages(GmailAccount $account, int $maxResults = 30): int
    {
        $token = $this->validAccessToken($account);

        $listResponse = Http::withToken($token)->timeout(20)->get('https://gmail.googleapis.com/gmail/v1/users/me/messages', [
            'maxResults' => min(max($maxResults, 1), 100),
        ]);

        if (! $listResponse->successful()) {
            throw new RuntimeException('Failed to fetch Gmail messages list: '.$listResponse->body());
        }

        $items = $listResponse->json('messages', []);
        $synced = 0;

        foreach ($items as $item) {
            $messageId = $item['id'] ?? null;
            if (! $messageId) {
                continue;
            }

            $msgResponse = Http::withToken($token)->timeout(20)->get("https://gmail.googleapis.com/gmail/v1/users/me/messages/{$messageId}", [
                'format' => 'full',
            ]);

            if (! $msgResponse->successful()) {
                continue;
            }

            $msg = $msgResponse->json();
            $payload = $msg['payload'] ?? [];
            $headers = $this->parseHeaders($payload['headers'] ?? []);
            $from = $this->parseFromHeader($headers['from'] ?? '');
            $bodies = $this->extractBodies($payload);
            $labels = $msg['labelIds'] ?? [];

            $receivedAt = isset($msg['internalDate'])
                ? Carbon::createFromTimestampMs((int) $msg['internalDate'])
                : now();

            GmailMessage::query()->updateOrCreate(
                [
                    'gmail_account_id' => $account->id,
                    'gmail_message_id' => $messageId,
                ],
                [
                    'organization_id' => $account->organization_id,
                    'thread_id' => $msg['threadId'] ?? null,
                    'from_email' => $from['email'],
                    'from_name' => $from['name'],
                    'to_email' => $this->truncate($headers['to'] ?? null, 250),
                    'subject' => $this->truncate($headers['subject'] ?? '(No Subject)', 500),
                    'snippet' => $msg['snippet'] ?? null,
                    'body_html' => $bodies['html'],
                    'body_text' => $bodies['text'],
                    'labels' => $labels,
                    'is_read' => ! in_array('UNREAD', $labels, true),
                    'has_attachments' => $this->hasAttachments($payload),
                    'received_at' => $receivedAt,
                ]
            );

            $synced++;
        }

        $account->last_synced_at = now();
        $account->save();

        return $synced;
    }

    public function sendMessage(GmailAccount $account, string $to, string $subject, string $bodyText, ?string $threadId = null): array
    {
        $token = $this->validAccessToken($account);

        $rawLines = [
            "From: {$account->email}",
            "To: {$to}",
            "Subject: {$subject}",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            $bodyText,
        ];

        $raw = rtrim(strtr(base64_encode(implode("\r\n", $rawLines)), '+/', '-_'), '=');
        $payload = ['raw' => $raw];
        if ($threadId) {
            $payload['threadId'] = $threadId;
        }

        $response = Http::withToken($token)->timeout(20)->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', $payload);
        if (! $response->successful()) {
            throw new RuntimeException('Failed to send Gmail message: '.$response->body());
        }

        return $response->json();
    }

    private function parseHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $header) {
            $name = strtolower((string) ($header['name'] ?? ''));
            if ($name !== '') {
                $map[$name] = (string) ($header['value'] ?? '');
            }
        }

        return $map;
    }

    private function parseFromHeader(string $raw): array
    {
        if (preg_match('/^(.*)<([^>]+)>$/', trim($raw), $matches)) {
            return [
                'name' => trim($matches[1], " \t\n\r\0\x0B\"'"),
                'email' => trim($matches[2]),
            ];
        }

        return [
            'name' => null,
            'email' => trim($raw) ?: null,
        ];
    }

    private function extractBodies(array $payload): array
    {
        $html = null;
        $text = null;

        $walk = function (array $part) use (&$walk, &$html, &$text): void {
            $mime = strtolower((string) ($part['mimeType'] ?? ''));
            $data = $part['body']['data'] ?? null;

            if ($data && $mime === 'text/html' && $html === null) {
                $html = $this->decodeBase64Url($data);
            } elseif ($data && $mime === 'text/plain' && $text === null) {
                $text = $this->decodeBase64Url($data);
            }

            foreach ($part['parts'] ?? [] as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };

        $walk($payload);

        return ['html' => $html, 'text' => $text];
    }

    private function hasAttachments(array $payload): bool
    {
        foreach ($payload['parts'] ?? [] as $part) {
            if (! empty($part['filename'])) {
                return true;
            }
            if (! empty($part['parts']) && $this->hasAttachments($part)) {
                return true;
            }
        }

        return false;
    }

    private function decodeBase64Url(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private function truncate(?string $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }
}
