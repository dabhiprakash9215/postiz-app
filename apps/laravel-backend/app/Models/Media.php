<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class Media extends Model
{
    use HasUuids;

    protected $table = 'media';

    protected $guarded = ['id'];

    protected $hidden = ['disk_path', 'drive_file_id', 'drive_owner_id', 'drive_account_email', 'processing_error', 'processing_job_id'];

    protected $attributes = ['status' => 'ready'];

    protected $casts = ['file_size' => 'integer'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function isVideo(): bool
    {
        return $this->mime_type === 'video/mp4';
    }

    public function uploadName(): string
    {
        return $this->drive_file_id ? $this->id.'.'.($this->extension() ?? 'bin') : basename($this->disk_path);
    }

    public function forEditor(Request $request): array
    {
        $prefix = $request->routeIs('public.*') ? '/api/public/v1/media/' : '/api/media/';

        $extension = $this->extension();
        $filename = $this->isVideo() ? 'video.mp4' : ($extension ? 'media.'.$extension : null);

        return [
            'id' => $this->id,
            'name' => $this->drive_file_id ? $this->original_name : $this->uploadName(),
            'storage' => $this->drive_file_id ? 'google-drive' : 'local',
            'originalName' => $this->original_name,
            'path' => $request->root().$prefix.$this->id.'/file'.($filename ? '?filename='.$filename : ''),
            'alt' => $this->alt,
            'thumbnail' => null,
            'thumbnailTimestamp' => null,
            'createdAt' => $this->created_at->toISOString(),
            // processing while the media service normalizes the upload; a
            // failed run keeps the original file in place
            'status' => $this->status ?? 'ready',
        ];
    }

    private function extension(): ?string
    {
        return match ($this->mime_type) {
            'video/mp4' => 'mp4',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => null,
        };
    }
}
