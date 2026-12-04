<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use App\Services\Media\MediaContent;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class InstagramMedia
{
    public function base(): ?string
    {
        $base = rtrim((string) config('postiz.instagram_media_url'), '/');
        if (! extension_loaded('gd') || ! filter_var($base, FILTER_VALIDATE_URL) || ! preg_match('~\Ahttps://[a-z0-9.-]+(?::[0-9]{1,5})?\z~i', $base)) {
            return null;
        }

        $host = rtrim(strtolower(parse_url($base, PHP_URL_HOST)), '.');
        if (! str_contains($host, '.') || str_ends_with($host, '.localhost')) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return null;
        }

        return $base;
    }

    public function url(Post $post, Media $media): string
    {
        return $this->base().URL::temporarySignedRoute('instagram.media', now()->addHour(), ['post' => $post->id, 'media' => $media->id], absolute: false);
    }

    public function compatible(Media $media): bool
    {
        if ($media->drive_file_id && str_starts_with($media->mime_type, 'image/') && (! $media->width || ! $media->height)) {
            $bytes = app(MediaContent::class)->bytes($media);
            $dimensions = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            if ($dimensions !== false) {
                $media->update(['width' => $dimensions[0], 'height' => $dimensions[1]]);
            }
        }

        return $media->height > 0 && $media->width > 0 && $media->width * $media->height <= 12000000
            && $media->width / $media->height >= 0.8 && $media->width / $media->height <= 1.91;
    }

    public function show(string $post, string $media): Response
    {
        abort_unless($this->base(), 404);
        $publication = Post::query()->whereKey($post)->whereNotNull('record_key')->whereIn('state', ['PUBLISHING', 'QUEUE', 'ERROR'])
            ->whereHas('connection', fn ($channel) => $channel->whereIn('provider', ['instagram', 'instagram-standalone'])->where('disabled', false))
            ->firstOrFail();
        $image = $publication->attachments()->where('media.organization_id', $publication->organization_id)->findOrFail($media);
        try {
            abort_unless($this->compatible($image), 404);
            $bytes = app(MediaContent::class)->bytes($image);
        } catch (PublishException $error) {
            abort($error->retryable ? 503 : 410, $error->getMessage());
        }
        abort_unless(is_string($bytes), 404);
        $jpg = $image->mime_type === 'image/jpeg' && $image->width >= 320 && $image->width <= 1440
            ? $bytes : $this->convert($bytes, $image);

        return response($jpg, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function convert(string $bytes, Media $media): string
    {
        $original = @imagecreatefromstring($bytes);
        abort_unless($original, 404);
        $width = min(1440, max(320, $media->width));
        $height = (int) round($width * $media->height / $media->width);
        $canvas = imagecreatetruecolor($width, $height);
        abort_unless($canvas, 503);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $original, 0, 0, 0, 0, $width, $height, $media->width, $media->height);
        ob_start();
        try {
            $saved = imagejpeg($canvas, null, 88);
            $jpg = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        abort_unless($saved && is_string($jpg), 503);

        return $jpg;
    }
}
