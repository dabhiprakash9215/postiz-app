<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Social\PublishException;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\HttpFoundation\Response;

class MediaContent
{
    public function __construct(private GoogleDriveMedia $drive) {}

    public function bytes(Media $media): ?string
    {
        if (! $media->drive_file_id) {
            return Storage::disk('local')->get($media->disk_path);
        }
        $stream = $this->stream($media);
        try {
            return $stream->getContents();
        } finally {
            $stream->close();
        }
    }

    public function size(Media $media): int
    {
        if ($media->drive_file_id) {
            return (int) $media->file_size;
        }
        $disk = Storage::disk('local');

        return $disk->exists($media->disk_path) ? $disk->size($media->disk_path) : 0;
    }

    public function stream(Media $media, int $offset = 0): StreamInterface
    {
        if ($media->drive_file_id) {
            try {
                $response = $this->drive->download($media, $offset > 0 ? 'bytes='.$offset.'-' : null);
            } catch (ConnectionException) {
                throw new PublishException('Google Drive is unavailable. Try again shortly.');
            }
            if ($response->status() !== ($offset > 0 ? 206 : 200)) {
                throw new PublishException('Could not start reading the Drive file at the requested position.');
            }

            return $response->toPsrResponse()->getBody();
        }

        $resource = Storage::disk('local')->readStream($media->disk_path);
        if (! is_resource($resource)) {
            throw new PublishException('The file is missing from local storage.', retryable: false);
        }
        return new LimitStream(Utils::streamFor($resource), -1, $offset);
    }

    public function response(Media $media, ?string $range): Response
    {
        abort_if($range !== null && ! preg_match('/\Abytes=(?:[0-9]{1,12}-[0-9]{0,12}|-[0-9]{1,12})\z/', $range), 416);

        try {
            $upstream = $this->drive->download($media, $range);
        } catch (PublishException $error) {
            abort($error->retryable ? 503 : 410, $error->getMessage());
        } catch (ConnectionException) {
            abort(503, 'Google Drive is unavailable.');
        }
        $headers = [
            'Content-Type' => $media->mime_type, 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Accept-Ranges' => 'bytes', 'X-Accel-Buffering' => 'no',
        ];
        foreach (['Content-Range', 'Content-Length'] as $name) {
            if ($upstream->header($name) !== '') {
                $headers[$name] = $upstream->header($name);
            }
        }
        $body = $upstream->toPsrResponse()->getBody();

        return response()->stream(function () use ($body): void {
            try {
                while (! $body->eof() && ! connection_aborted()) {
                    echo $body->read(65536);
                    flush();
                }
            } finally {
                $body->close();
            }
        }, $upstream->status(), $headers);
    }
}
