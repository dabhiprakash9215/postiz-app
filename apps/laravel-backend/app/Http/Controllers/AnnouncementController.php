<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementController
{
    public function index(): JsonResponse
    {
        $items = Announcement::query()->orderByDesc('created_at')->get();

        return response()->json($items->map(static fn (Announcement $item) => [
            'id' => $item->id,
            'title' => $item->title,
            'description' => $item->description,
            'color' => $item->color,
            'createdAt' => $item->created_at?->toISOString(),
        ])->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Unauthorized');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
            'color' => ['required', 'in:INFO,WARNING,ERROR'],
        ]);

        $item = Announcement::query()->create($data);

        return response()->json([
            'id' => $item->id,
            'title' => $item->title,
            'description' => $item->description,
            'color' => $item->color,
            'createdAt' => $item->created_at?->toISOString(),
        ], 201);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Unauthorized');
        $item = Announcement::query()->findOrFail($id);
        $item->delete();

        return response()->json(['id' => $id]);
    }
}
