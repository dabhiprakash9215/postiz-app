<?php

namespace App\Http\Controllers;

use App\Models\Set;
use App\Policies\MembershipPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SetController
{
    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $sets = Set::query()->where('organization_id', $organization)->orderBy('created_at')->get();

        return response()->json($sets->map(static fn (Set $set) => [
            'id' => $set->id,
            'organizationId' => $set->organization_id,
            'name' => $set->name,
            'content' => $set->content,
            'createdAt' => $set->created_at?->toISOString(),
            'updatedAt' => $set->updated_at?->toISOString(),
        ])->values()->all());
    }

    public function store(Request $request): JsonResponse
    {
        return $this->upsert($request, update: false);
    }

    public function update(Request $request): JsonResponse
    {
        return $this->upsert($request, update: true);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $set = Set::query()->where('organization_id', $organization)->findOrFail($id);
        $set->delete();

        return response()->json(['id' => $set->id]);
    }

    private function upsert(Request $request, bool $update): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $data = $request->validate([
            'id' => [$update ? 'required' : 'nullable', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string', 'max:500000'],
        ]);

        $existing = ! empty($data['id'])
            ? Set::query()->where('organization_id', $organization)->findOrFail($data['id'])
            : null;
        $set = $existing ?? new Set(['organization_id' => $organization]);
        $set->fill(['name' => $data['name'], 'content' => $data['content']])->save();

        return response()->json([
            'id' => $set->id,
            'organizationId' => $set->organization_id,
            'name' => $set->name,
            'content' => $set->content,
        ], $existing ? 200 : 201);
    }
}
