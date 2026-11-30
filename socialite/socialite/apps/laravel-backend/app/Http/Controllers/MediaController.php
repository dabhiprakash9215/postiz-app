<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Orchestration\Workflows;
use App\Services\Media\MediaProcessing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class MediaController
{
    public function upload(Request $request, MediaProcessing $processing): Response
    {
        $data = $request->validate(['file' => ['required', 'file', 'mimetypes:image/jpeg,image/png,video/mp4', 'max:51200']]);
        $file = $data['file'];
        $mime = $file->getMimeType();
        $isVideo = $mime === 'video/mp4';
        $dimensions = [0, 0];
        if (! $isVideo) {
            $request->validate(['file' => ['image', 'max:976']]);
            $dimensions = getimagesize($file->getPathname());
            abort_unless($dimensions && $dimensions[0] <= 6000 && $dimensions[1] <= 6000, 422, 'Invalid image dimensions.');
            $mime = $dimensions['mime'];
        }

        $organization = $request->attributes->get('organization')->id;
        $directory = 'social-media/'.$organization;
        $path = $isVideo ? $file->storeAs($directory, pathinfo($file->hashName(), PATHINFO_FILENAME).'.mp4', 'local') : $file->store($directory, 'local');
        abort_unless($path, 503, 'Could not store the media file.');

        try {
            $media = Media::create([
                'organization_id' => $organization, 'disk_path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'mime_type' => $mime,
                'width' => $dimensions[0], 'height' => $dimensions[1],
            ]);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        // Only with the media service configured: the orchestrator normalizes
        // the file and the status flips back to ready (or failed) on its own.
        if ($processing->shouldProcess($media)) {
            try {
                DB::transaction(function () use ($media, $organization): void {
                    $media->update(['status' => 'processing']);
                    Workflows::emit(Workflows::MEDIA_UPLOADED, ['media_id' => $media->id, 'organization_id' => $organization]);
                });
            } catch (\Throwable $exception) {
                // no event means nothing would ever flip the status
                Log::warning('Media processing could not be started', ['media_id' => $media->id, 'error' => $exception->getMessage()]);
                $media->refresh();
            }
        }

        return response()->json($media->forEditor($request), 201);
    }

    public function index(Request $request): Response
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:0', 'max:100000'], 'search' => ['nullable', 'string', 'max:255']]);
        $query = $this->records($request);
        if (! empty($data['search'])) {
            $query->whereLike('original_name', '%'.$data['search'].'%');
        }
        $count = $query->count();
        $results = $query->orderByDesc('created_at')->orderByDesc('id')->offset(($data['page'] ?? 0) * 18)->limit(18)->get();

        return response()->json(['pages' => (int) ceil($count / 18), 'results' => $results->map(fn (Media $item) => $item->forEditor($request))]);
    }

    public function file(Request $request, string $id): Response
    {
        $media = $this->records($request)->findOrFail($id);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->disk_path), 404);

        $headers = [
            'Content-Type' => $media->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        return $media->isVideo()
            ? response()->file($disk->path($media->disk_path), $headers)
            : $disk->response($media->disk_path, basename($media->disk_path), $headers);
    }

    public function status(Request $request, string $id): Response
    {
        return response()->json($this->records($request)->findOrFail($id)->forEditor($request));
    }

    public function information(Request $request): Response
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'alt' => ['nullable', 'string', 'max:1000']]);
        $media = $this->records($request)->findOrFail($data['id']);
        $media->update(['alt' => $data['alt'] ?? null]);

        return response()->json($media->forEditor($request));
    }

    public function delete(Request $request, string $id): Response
    {
        $media = $this->records($request)->findOrFail($id);
        try {
            $media->delete();
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) === 1451) {
                return response()->json(['message' => 'Remove the media from its posts before deleting it.'], 409);
            }

            throw $exception;
        }

        Storage::disk('local')->delete($media->disk_path);

        return response()->json(['id' => $id]);
    }

    private function records(Request $request): Builder
    {
        return Media::query()->where('organization_id', $request->attributes->get('organization')->id);
    }
}
