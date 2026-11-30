<?php

namespace App\Services\Media;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * RunPod Serverless client for the media service (postiz-uploader schema/v1).
 * Every request is wrapped as { input } and every result as { id, status,
 * output }. The worker returns failures as a normal result with status
 * "failed" inside, so a RunPod-level FAILED is only an unhandled crash.
 * $endpoint is a config key: runpod_endpoint_id (normalization, slideshows),
 * runpod_ingest_endpoint_id or runpod_clipper_endpoint_id.
 */
class RunPod
{
    public function enabled(string $endpoint): bool
    {
        return filled(config('postiz.runpod_api_key')) && filled(config('postiz.'.$endpoint));
    }

    /** Submits a job and returns its id. A plain POST: there is no idempotency key. */
    public function submit(string $endpoint, array $job): string
    {
        $response = $this->client($endpoint)->post('/run', ['input' => $job]);
        throw_unless($response->successful(), RuntimeException::class, 'RunPod '.$response->status().': '.Str::limit($response->body(), 500));
        $id = $response->json('id');
        throw_unless(is_string($id) && $id !== '', RuntimeException::class, 'RunPod accepted the job without returning an id');

        return $id;
    }

    /** @return array{status: string, result?: mixed, error?: string} pending, completed with a result, or failed */
    public function status(string $endpoint, string $jobId): array
    {
        $response = $this->client($endpoint)->get('/status/'.rawurlencode($jobId));
        throw_unless($response->successful(), RuntimeException::class, 'RunPod '.$response->status().': '.Str::limit($response->body(), 500));
        $status = $response->json('status');

        return match ($status) {
            'COMPLETED' => ['status' => 'completed', 'result' => $response->json('output')],
            'FAILED', 'CANCELLED', 'TIMED_OUT' => ['status' => 'failed', 'error' => Str::limit((string) ($response->json('error') ?: $status), 1000)],
            default => ['status' => 'pending'],
        };
    }

    private function client(string $endpoint): PendingRequest
    {
        throw_unless($this->enabled($endpoint), RuntimeException::class, 'The media service is not configured.');

        return Http::baseUrl(rtrim(config('postiz.runpod_api_url') ?: 'https://api.runpod.ai/v2', '/').'/'.rawurlencode(config('postiz.'.$endpoint)))
            ->withToken(config('postiz.runpod_api_key'))->acceptJson()->asJson()
            ->connectTimeout(10)->timeout(30)->withoutRedirecting();
    }
}
