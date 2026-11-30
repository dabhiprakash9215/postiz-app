<?php

namespace App\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * The official Gemini REST API (generativelanguage.googleapis.com). REST is
 * used instead of an SDK because there is no official PHP SDK and the
 * per-user OAuth flow needs the x-goog-user-project header on each call.
 *
 * Stateless: every call receives the credentials it runs with.
 */
class GeminiClient
{
    private const MAX_MODEL_PAGES = 5;

    /**
     * Models of this credential that can generate text, newest first.
     *
     * @return list<array{id: string, name: string, description: string, input_token_limit: int, output_token_limit: int, thinking: bool}>
     */
    public function listModels(GeminiCredentials $credentials): array
    {
        $models = [];
        $pageToken = null;
        for ($page = 0; $page < self::MAX_MODEL_PAGES; $page++) {
            $response = $this->send(fn () => $this->request($credentials)->get($this->url('models'), array_filter([
                'pageSize' => 1000, 'pageToken' => $pageToken,
            ])), $credentials);
            foreach ((array) $response->json('models', []) as $model) {
                if (! is_array($model) || ! in_array('generateContent', (array) ($model['supportedGenerationMethods'] ?? []), true)) {
                    continue;
                }
                $id = preg_replace('/\Amodels\//', '', (string) ($model['name'] ?? ''));
                // Text chat models only: embedding, image-only, audio-only and TTS models cannot hold a conversation.
                if ($id === '' || preg_match('/embedding|imagen|veo|tts|native-audio|aqa|-image(?:-|$)|robotics/i', $id)) {
                    continue;
                }
                $models[] = [
                    'id' => $id,
                    'name' => (string) ($model['displayName'] ?? $id),
                    'description' => (string) ($model['description'] ?? ''),
                    'input_token_limit' => (int) ($model['inputTokenLimit'] ?? 0),
                    'output_token_limit' => (int) ($model['outputTokenLimit'] ?? 0),
                    'thinking' => (bool) ($model['thinking'] ?? false),
                ];
            }
            $pageToken = $response->json('nextPageToken');
            if (! $pageToken) {
                break;
            }
        }
        usort($models, fn (array $a, array $b) => strcmp($b['id'], $a['id']));

        return $models;
    }

    /**
     * One non-streaming generation. Transient failures (rate limit, outage,
     * network) are retried with bounded exponential backoff and jitter.
     *
     * @return array{parts: list<array>, text: string, usage: array{input: int, output: int, total: int}, finish_reason: ?string}
     */
    public function generate(GeminiCredentials $credentials, string $model, array $body): array
    {
        $response = $this->send(fn () => $this->request($credentials)->post($this->url('models/'.$this->modelPath($model).':generateContent'), $body), $credentials);

        return $this->result((array) $response->json(), true);
    }

    /**
     * Streams a generation (server-sent events). $onText receives each text
     * delta. Returns early, with what arrived so far, when $shouldStop says
     * so. A transient failure is retried only before the first chunk, so a
     * partial answer is never duplicated.
     *
     * @param  callable(string): void  $onText
     * @param  callable(): bool  $shouldStop
     * @return array{parts: list<array>, text: string, usage: array{input: int, output: int, total: int}, finish_reason: ?string, stopped: bool}
     */
    public function stream(GeminiCredentials $credentials, string $model, array $body, callable $onText, callable $shouldStop): array
    {
        $timeout = max(10, (int) ceil(config('ai.request_timeout_ms', 60000) / 1000));
        $response = $this->send(fn () => $this->request($credentials)
            ->withOptions(['stream' => true, 'read_timeout' => $timeout])->timeout($timeout * 5)
            ->post($this->url('models/'.$this->modelPath($model).':streamGenerateContent').'?alt=sse', $body), $credentials);

        $stream = $response->toPsrResponse()->getBody();
        $buffer = '';
        $parts = [];
        $text = '';
        $usage = ['input' => 0, 'output' => 0, 'total' => 0];
        $finish = null;
        $stopped = false;
        try {
            while (! $stream->eof()) {
                if ($shouldStop()) {
                    $stopped = true;
                    break;
                }
                $buffer .= $stream->read(8192);
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $end), "\r");
                    $buffer = substr($buffer, $end + 1);
                    if (! str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $chunk = json_decode(trim(substr($line, 5)), true);
                    if (! is_array($chunk)) {
                        continue;
                    }
                    if (isset($chunk['error'])) {
                        throw new GeminiError(GeminiError::PROVIDER_UNAVAILABLE, 'Gemini stopped the answer: '.GeminiError::sanitize((string) ($chunk['error']['message'] ?? 'unknown error')));
                    }
                    $piece = $this->result($chunk, false);
                    foreach ($piece['parts'] as $part) {
                        $parts = $this->appendPart($parts, $part);
                        if (isset($part['text']) && ! ($part['thought'] ?? false)) {
                            $text .= $part['text'];
                            $onText($part['text']);
                        }
                    }
                    if ($piece['usage']['total'] > 0) {
                        $usage = $piece['usage'];
                    }
                    $finish = $piece['finish_reason'] ?? $finish;
                }
            }
        } catch (\RuntimeException $exception) {
            if ($exception instanceof GeminiError) {
                throw $exception;
            }
            // A dropped connection or read timeout in the middle of an answer.
            throw new GeminiError(GeminiError::NETWORK, 'The connection to Gemini was interrupted. The partial answer was kept.', false, 0, GeminiError::sanitize($exception->getMessage()));
        } finally {
            $stream->close();
        }
        if ($finish !== null && in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION'], true) && $text === '' && ! $this->hasCalls($parts)) {
            throw GeminiError::of(GeminiError::BLOCKED);
        }

        return ['parts' => $parts, 'text' => $text, 'usage' => $usage, 'finish_reason' => $finish, 'stopped' => $stopped];
    }

    private function request(GeminiCredentials $credentials): PendingRequest
    {
        return Http::withHeaders($credentials->headers())->acceptJson()->asJson()
            ->connectTimeout(10)->timeout(max(5, (int) ceil(config('ai.request_timeout_ms', 60000) / 1000)));
    }

    /** Sends with bounded retries of transient failures; throws GeminiError otherwise. */
    private function send(callable $call, GeminiCredentials $credentials): Response
    {
        $retries = max(0, min(5, (int) config('ai.max_retries', 3)));
        for ($attempt = 0; ; $attempt++) {
            try {
                $response = $call();
                if ($response->successful()) {
                    return $response;
                }
                $error = GeminiError::fromResponse($response, $credentials->authType);
            } catch (ConnectionException $exception) {
                $error = new GeminiError(
                    str_contains(strtolower($exception->getMessage()), 'timed out') ? GeminiError::TIMEOUT : GeminiError::NETWORK,
                    '', true, 0, GeminiError::sanitize($exception->getMessage()),
                );
            }
            // Credential, permission, billing and quota errors are never retried.
            if (! $error->retryable || $attempt >= $retries || $error->retryAfter > 10) {
                throw $error;
            }
            $backoff = min(8000, (2 ** $attempt) * 500) + random_int(0, 250);
            Sleep::for(max($backoff, $error->retryAfter * 1000))->milliseconds();
        }
    }

    private function result(array $json, bool $checkBlocked): array
    {
        $candidate = (array) ($json['candidates'][0] ?? []);
        $parts = array_values(array_filter((array) ($candidate['content']['parts'] ?? []), 'is_array'));
        $usage = (array) ($json['usageMetadata'] ?? []);
        $finish = $candidate['finishReason'] ?? null;
        if ($checkBlocked && ($json['promptFeedback']['blockReason'] ?? null) !== null) {
            throw GeminiError::of(GeminiError::BLOCKED);
        }
        $text = implode('', array_map(fn (array $part) => ($part['thought'] ?? false) ? '' : (string) ($part['text'] ?? ''), $parts));
        if ($checkBlocked && $text === '' && ! $this->hasCalls($parts) && in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION'], true)) {
            throw GeminiError::of(GeminiError::BLOCKED);
        }

        return [
            'parts' => $parts,
            'text' => $text,
            'usage' => [
                'input' => (int) ($usage['promptTokenCount'] ?? 0),
                'output' => (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
                'total' => (int) ($usage['totalTokenCount'] ?? 0),
            ],
            'finish_reason' => $finish,
        ];
    }

    /** Merges consecutive streamed text parts; keeps function calls and thought signatures as sent. */
    private function appendPart(array $parts, array $part): array
    {
        $last = array_key_last($parts);
        $plainText = fn (array $p) => array_keys($p) === ['text'];
        if ($last !== null && $plainText($part) && $plainText($parts[$last])) {
            $parts[$last]['text'] .= $part['text'];

            return $parts;
        }
        $parts[] = $part;

        return $parts;
    }

    private function hasCalls(array $parts): bool
    {
        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                return true;
            }
        }

        return false;
    }

    private function modelPath(string $model): string
    {
        if (! preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._\-]{0,127}\z/', $model)) {
            throw GeminiError::of(GeminiError::MODEL_UNAVAILABLE);
        }

        return $model;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('ai.api_base'), '/').'/'.$path;
    }
}
