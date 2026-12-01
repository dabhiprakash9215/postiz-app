<?php

namespace App\Http\Controllers;

use App\Models\Tag;
use App\Policies\MembershipPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TagController
{
    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $tags = Tag::query()->where('organization_id', $organization)->orderBy('created_at')->get();

        return response()->json(['tags' => $tags->map(fn (Tag $tag) => $this->present($tag))->values()->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'color' => ['required', 'string', 'max:32'],
        ]);

        $tag = Tag::query()->create(['organization_id' => $organization] + $data);

        return response()->json($this->present($tag), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $tag = Tag::query()->where('organization_id', $organization)->findOrFail($id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'color' => ['required', 'string', 'max:32'],
        ]);

        $tag->update($data);

        return response()->json($this->present($tag->refresh()));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $tag = Tag::query()->where('organization_id', $organization)->findOrFail($id);
        $tag->delete();

        return response()->json(['id' => $tag->id]);
    }

    private function present(Tag $tag): array
    {
        return [
            'id' => $tag->id,
            'name' => $tag->name,
            'color' => $tag->color,
            'orgId' => $tag->organization_id,
        ];
    }
}
