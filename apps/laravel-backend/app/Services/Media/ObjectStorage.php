<?php

namespace App\Services\Media;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The S3-compatible bucket (Cloudflare R2) the media service reads from and
 * writes to. Media stays on the private local disk; a job stages its input
 * here and the result is copied back. Every request is made with a presigned
 * URL (SigV4 query auth), so no SDK is needed and the credentials never leave
 * this class. Keys are always built by the caller from ids, never from input.
 */
class ObjectStorage
{
    public const EXPIRES = 3 * 3600;

    public function enabled(): bool
    {
        return filled(config('postiz.cloudflare_access_key')) && filled(config('postiz.cloudflare_secret_access_key'))
            && filled(config('postiz.cloudflare_bucketname'))
            && (filled(config('postiz.cloudflare_endpoint')) || filled(config('postiz.cloudflare_account_id')));
    }

    public function presign(string $method, string $key, int $expires = self::EXPIRES): string
    {
        throw_unless($this->enabled(), RuntimeException::class, 'Object storage is not configured.');
        $endpoint = rtrim(config('postiz.cloudflare_endpoint') ?: 'https://'.config('postiz.cloudflare_account_id').'.r2.cloudflarestorage.com', '/');
        $host = parse_url($endpoint, PHP_URL_HOST).(($port = parse_url($endpoint, PHP_URL_PORT)) ? ':'.$port : '');
        $path = '/'.rawurlencode(config('postiz.cloudflare_bucketname')).'/'.implode('/', array_map('rawurlencode', explode('/', $key)));
        $time = now()->utc();
        $scope = $time->format('Ymd').'/'.(config('postiz.cloudflare_region') ?: 'auto').'/s3/aws4_request';
        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => config('postiz.cloudflare_access_key').'/'.$scope,
            'X-Amz-Date' => $time->format('Ymd\THis\Z'),
            'X-Amz-Expires' => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($query);
        $canonicalQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $canonical = implode("\n", [$method, $path, $canonicalQuery, 'host:'.$host, '', 'host', 'UNSIGNED-PAYLOAD']);
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $query['X-Amz-Date'], $scope, hash('sha256', $canonical)]);
        $signingKey = 'AWS4'.config('postiz.cloudflare_secret_access_key');
        foreach (explode('/', $scope) as $part) {
            $signingKey = hash_hmac('sha256', $part, $signingKey, true);
        }

        return $endpoint.$path.'?'.$canonicalQuery.'&X-Amz-Signature='.hash_hmac('sha256', $toSign, $signingKey);
    }

    public function putFile(string $key, string $localPath, string $contentType): void
    {
        $stream = fopen($localPath, 'rb');
        throw_unless($stream, RuntimeException::class, 'The media file could not be read.');
        try {
            $this->client(240)->withBody(Utils::streamFor($stream), $contentType)->put($this->presign('PUT', $key))->throw();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function putContents(string $key, string $body, string $contentType): void
    {
        $this->client(120)->withBody($body, $contentType)->put($this->presign('PUT', $key))->throw();
    }

    public function putJson(string $key, mixed $value): void
    {
        $this->putContents($key, json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'application/json');
    }

    public function getJson(string $key): mixed
    {
        return $this->client(60)->get($this->presign('GET', $key))->throw()->json();
    }

    /** Streams an object to a local temp file; the caller validates and moves it. */
    public function download(string $key, int $maxBytes): string
    {
        $target = tempnam(sys_get_temp_dir(), 'postiz-media-');
        try {
            $response = $this->client(240)->sink($target)->get($this->presign('GET', $key))->throw();
            throw_if((int) $response->header('Content-Length') > $maxBytes || filesize($target) > $maxBytes, RuntimeException::class, 'The processed file is too large.');
        } catch (Throwable $exception) {
            @unlink($target);

            throw $exception;
        }

        return $target;
    }

    /** Best effort: a stray object only costs storage, so a failed delete never fails the work. */
    public function delete(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->client(30)->delete($this->presign('DELETE', $key));
            } catch (Throwable $exception) {
                // a transport error quotes the presigned URL, so only its class is logged
                Log::warning('Could not remove a staged media object', ['key' => $key, 'error' => $exception::class]);
            }
        }
    }

    private function client(int $timeout): PendingRequest
    {
        return Http::connectTimeout(10)->timeout($timeout)->withoutRedirecting();
    }
}
