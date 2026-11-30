<?php

namespace App\Ai;

use App\Models\AiConnection;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A Gemini API failure, sorted into a category the dashboard can explain and
 * the caller can act on (retry, ask the user to fix the credential, ...).
 * Messages are sanitized: they never contain a key or a token.
 */
class GeminiError extends RuntimeException
{
    public const INVALID_CREDENTIALS = 'INVALID_CREDENTIALS';
    public const EXPIRED = 'EXPIRED';
    public const PERMISSION_REQUIRED = 'PERMISSION_REQUIRED';
    public const BILLING_REQUIRED = 'BILLING_REQUIRED';
    public const QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';
    public const RATE_LIMITED = 'RATE_LIMITED';
    public const MODEL_UNAVAILABLE = 'MODEL_UNAVAILABLE';
    public const BAD_REQUEST = 'BAD_REQUEST';
    public const BLOCKED = 'BLOCKED';
    public const PROVIDER_UNAVAILABLE = 'PROVIDER_UNAVAILABLE';
    public const NETWORK = 'NETWORK';
    public const TIMEOUT = 'TIMEOUT';
    public const NOT_CONNECTED = 'NOT_CONNECTED';

    private const USER_MESSAGES = [
        self::INVALID_CREDENTIALS => 'Google rejected the Gemini credential. Check the API key or reconnect your Google account.',
        self::EXPIRED => 'Your Google authorization expired or was revoked. Reconnect your Google account.',
        self::PERMISSION_REQUIRED => 'Your Google Cloud project is missing a permission: enable the Generative Language API and make sure your account may use the project.',
        self::BILLING_REQUIRED => 'Gemini needs billing to be set up (or credits added) on your Google Cloud project for this request.',
        self::QUOTA_EXCEEDED => 'Your Gemini API quota / limit is used up. Wait for it to reset or raise the limit in Google AI Studio.',
        self::RATE_LIMITED => 'Gemini is rate limiting your requests. Try again in a moment.',
        self::MODEL_UNAVAILABLE => 'The selected Gemini model is not available for your connection. Choose another model.',
        self::BAD_REQUEST => 'Gemini could not process this request.',
        self::BLOCKED => 'Gemini declined to answer this request (safety filters).',
        self::PROVIDER_UNAVAILABLE => 'Gemini is temporarily unavailable. Try again shortly.',
        self::NETWORK => 'Gemini could not be reached. Check the server internet connection.',
        self::TIMEOUT => 'Gemini did not answer in time. Try again.',
        self::NOT_CONNECTED => 'Connect your Google Gemini account or API key to start using the AI Agent.',
    ];

    public function __construct(
        public readonly string $category,
        string $message = '',
        public readonly bool $retryable = false,
        public readonly int $retryAfter = 0,
        public readonly ?string $providerDetail = null,
    ) {
        parent::__construct($message !== '' ? $message : self::USER_MESSAGES[$category] ?? 'Gemini request failed.');
    }

    public static function of(string $category, ?string $detail = null): self
    {
        return new self($category, '', in_array($category, [self::RATE_LIMITED, self::PROVIDER_UNAVAILABLE, self::NETWORK, self::TIMEOUT], true), 0, $detail);
    }

    public static function fromResponse(Response $response, string $authType): self
    {
        $status = $response->status();
        $error = (array) ($response->json('error') ?? []);
        $googleStatus = (string) ($error['status'] ?? '');
        $detail = self::sanitize((string) ($error['message'] ?? $response->reason()));
        $reasons = [];
        $retryAfter = 0;
        foreach ((array) ($error['details'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (isset($item['reason'])) {
                $reasons[] = (string) $item['reason'];
            }
            if (isset($item['retryDelay']) && preg_match('/\A(\d+)(?:\.\d+)?s\z/', (string) $item['retryDelay'], $match)) {
                $retryAfter = (int) $match[1];
            }
            foreach ((array) ($item['violations'] ?? []) as $violation) {
                if (is_array($violation) && isset($violation['quotaId'])) {
                    $reasons[] = 'QUOTA:'.$violation['quotaId'];
                }
            }
        }
        $has = fn (string ...$names) => array_intersect($names, $reasons) !== [];
        $mentions = fn (string $pattern) => preg_match($pattern, $detail) === 1;

        $category = match (true) {
            $has('API_KEY_INVALID', 'API_KEY_EXPIRED', 'API_KEY_SERVICE_BLOCKED') || $mentions('/api key (?:not valid|expired|invalid)/i') => self::INVALID_CREDENTIALS,
            $status === 401 => $authType === AiConnection::OAUTH ? self::EXPIRED : self::INVALID_CREDENTIALS,
            $status === 402 || $has('BILLING_DISABLED') || $mentions('/billing|prepay|credits? (?:depleted|exhausted)|free tier/i') && in_array($status, [400, 403], true) => self::BILLING_REQUIRED,
            $status === 403 || $googleStatus === 'FAILED_PRECONDITION' => self::PERMISSION_REQUIRED,
            $status === 404 => self::MODEL_UNAVAILABLE,
            $status === 429 => self::isDailyQuota($reasons, $detail, $retryAfter) ? self::QUOTA_EXCEEDED : self::RATE_LIMITED,
            $status === 408 || $status === 504 => self::TIMEOUT,
            $status >= 500 => self::PROVIDER_UNAVAILABLE,
            default => self::BAD_REQUEST,
        };
        $retryable = in_array($category, [self::RATE_LIMITED, self::PROVIDER_UNAVAILABLE, self::TIMEOUT], true);
        $message = self::USER_MESSAGES[$category];
        if ($category === self::PERMISSION_REQUIRED && $has('SERVICE_DISABLED')) {
            $message = 'The Generative Language API is not enabled on your Google Cloud project. Enable it in the Cloud Console and try again.';
        }
        if ($category === self::BAD_REQUEST && $detail !== '') {
            $message .= ' '.$detail;
        }

        return new self($category, $message, $retryable, min($retryAfter, 120), $detail);
    }

    /** The connection status this failure puts the connection in, or null when it says nothing about the connection. */
    public function connectionStatus(): ?string
    {
        return match ($this->category) {
            self::INVALID_CREDENTIALS => AiConnection::INVALID_CREDENTIALS,
            self::EXPIRED => AiConnection::EXPIRED,
            self::PERMISSION_REQUIRED => AiConnection::PERMISSION_REQUIRED,
            self::BILLING_REQUIRED => AiConnection::BILLING_REQUIRED,
            self::QUOTA_EXCEEDED => AiConnection::QUOTA_EXCEEDED,
            default => null,
        };
    }

    /** HTTP status for the dashboard. Never 401: that would sign the user out of the website. */
    public function httpStatus(): int
    {
        return match ($this->category) {
            self::QUOTA_EXCEEDED, self::RATE_LIMITED => 429,
            self::MODEL_UNAVAILABLE => 404,
            self::BAD_REQUEST, self::BLOCKED => 400,
            self::PROVIDER_UNAVAILABLE, self::NETWORK, self::TIMEOUT => 503,
            default => 422,
        };
    }

    public function toArray(): array
    {
        return ['message' => $this->getMessage(), 'category' => $this->category, 'retryable' => $this->retryable];
    }

    public static function sanitize(string $text): string
    {
        $text = preg_replace(['/AIza[0-9A-Za-z_\-]{20,}/', '/ya29\.[0-9A-Za-z_\-.]+/', '/1\/\/[0-9A-Za-z_\-]{20,}/', '/(key=)[^&\s]+/i'], ['[redacted]', '[redacted]', '[redacted]', '$1[redacted]'], $text) ?? '';

        return mb_substr(trim($text), 0, 300);
    }

    private static function isDailyQuota(array $reasons, string $detail, int $retryAfter): bool
    {
        foreach ($reasons as $reason) {
            if (preg_match('/PerDay|per_day|FreeTier/i', $reason)) {
                return true;
            }
        }

        return preg_match('/exceeded your current quota|quota exceeded|resource has been exhausted/i', $detail) === 1 && $retryAfter === 0
            || preg_match('/per day|daily/i', $detail) === 1;
    }
}
