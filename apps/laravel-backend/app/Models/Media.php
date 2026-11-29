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

    protected $hidden = ['disk_path'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public function isVideo(): bool
    {
        return $this->mime_type === 'video/mp4';
    }

    public function forEditor(Request $request): array
    {
        $prefix = $request->routeIs('public.*') ? '/api/public/v1/media/' : '/api/media/';

        return [
            'id' => $this->id,
            'name' => basename($this->disk_path),
            'originalName' => $this->original_name,
            'path' => $request->root().$prefix.$this->id.'/file'.($this->isVideo() ? '?filename=video.mp4' : ''),
            'alt' => $this->alt,
            'thumbnail' => null,
            'thumbnailTimestamp' => null,
            'createdAt' => $this->created_at->toISOString(),
            'status' => 'ready',
        ];
    }
}
