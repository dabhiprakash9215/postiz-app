<?php

namespace App\Services\Media;

use App\Orchestration\SafeUrl;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Moves media bytes between the outside world and the private local disk.
 * A URL from a provider's answer is only fetched over https from a public
 * address, pinned to the address that was checked, without redirects; what
 * arrives is checked for its real type and size before it is stored.
 */
class MediaFiles
{
    public function __construct(private SafeUrl $safeUrl) {}

    public function maxBytes(): int
    {
        return max(1, (int) config('postiz.media_max_bytes', 1073741824));
    }

    /** Downloads an untrusted URL to a temp file. */
    public function download(string $url, int $timeout = 240): string
    {
        $safe = $this->safeUrl->resolve($url, true);
        throw_unless($safe, RuntimeException::class, 'Unsafe URL');

        $target = tempnam(sys_get_temp_dir(), 'postiz-media-');
        try {
            $response = $this->safeUrl->client($safe)->connectTimeout(10)->timeout($timeout)->sink($target)
                ->withOptions(['curl' => $this->safeUrl->sizeLimit($this->maxBytes())])->get($safe['url']);
            throw_unless($response->successful(), RuntimeException::class, 'Failed to fetch URL ('.$response->status().')');
            throw_if((int) $response->header('Content-Length') > $this->maxBytes() || filesize($target) > $this->maxBytes(), RuntimeException::class, 'File is too large.');
        } catch (Throwable $exception) {
            @unlink($target);

            throw $exception;
        }

        return $target;
    }

    /**
     * Validates a downloaded file and moves it to the private disk. Returns the
     * detected mime type. The temp file is always removed.
     *
     * @param  list<string>  $types
     */
    public function store(string $temp, string $diskPath, array $types): string
    {
        try {
            $size = filesize($temp);
            throw_if(! $size || $size > $this->maxBytes(), RuntimeException::class, 'The file is empty or too large.');
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($temp) ?: '';
            throw_unless(in_array($mime, $types, true), RuntimeException::class, 'Unsupported file type.');
            $stream = fopen($temp, 'rb');
            try {
                throw_unless($stream && Storage::disk('local')->writeStream($diskPath, $stream), RuntimeException::class, 'Could not store the media file.');
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            return $mime;
        } finally {
            @unlink($temp);
        }
    }
}
