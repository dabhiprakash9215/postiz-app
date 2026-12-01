<?php

namespace App\Http\Controllers;

use App\Models\Clipping;
use App\Services\Media\Clipping\ClippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClippingController
{
    public function __construct(private ClippingService $clipping) {}

    public function start(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization');

        return response()->json($this->clipping->start($organization, $request->all()));
    }

    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:0', 'max:10000']]);
        $page = $data['page'] ?? 0;

        $query = Clipping::query()->where('organization_id', $organization);
        $total = $query->count();
        $items = $query->with('clips')
            ->orderByDesc('created_at')
            ->offset($page * 20)
            ->limit(20)
            ->get();

        return response()->json([
            'pages' => (int) ceil($total / 20),
            'clippings' => $items->map(fn (Clipping $item) => $this->present($item))->values()->all(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $clipping = $this->clipping->get($organization, $id);

        return response()->json($this->present($clipping));
    }

    public function widgetStatus(Request $request): JsonResponse
    {
        $data = $request->validate(['clippingId' => ['required', 'uuid']]);
        $organization = $request->attributes->get('organization')->id;
        $clipping = $this->clipping->get($organization, $data['clippingId']);

        return response()->json($this->present($clipping))->header('Cache-Control', 'no-store');
    }

    private function present(Clipping $clipping): array
    {
        return [
            'id' => $clipping->id,
            'url' => $clipping->url,
            'status' => $clipping->status,
            'error' => $clipping->error,
            'title' => $clipping->title,
            'thumbnail' => $clipping->thumbnail,
            'duration' => $clipping->duration,
            'maxClips' => $clipping->max_clips,
            'fit' => $clipping->fit,
            'integrations' => $clipping->integrations,
            'createdAt' => $clipping->created_at?->toISOString(),
            'clips' => $clipping->clips->map(static fn ($clip) => [
                'id' => $clip->id,
                'title' => $clip->title,
                'content' => $clip->content,
                'start' => $clip->start,
                'end' => $clip->end,
                'status' => $clip->status,
                'error' => $clip->error,
                'mediaId' => $clip->media_id,
                'draftedAt' => $clip->drafted_at?->toISOString(),
            ])->values()->all(),
        ];
    }
}
