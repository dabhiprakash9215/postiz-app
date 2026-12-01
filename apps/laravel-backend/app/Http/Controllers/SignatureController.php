<?php

namespace App\Http\Controllers;

use App\Models\Signature;
use App\Policies\MembershipPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SignatureController
{
    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $signatures = Signature::query()->where('organization_id', $organization)->orderBy('created_at')->get();

        return response()->json($signatures->map(fn (Signature $signature) => $this->present($signature))->values()->all());
    }

    public function defaultSignature(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $signature = Signature::query()->where('organization_id', $organization)->where('auto_add', true)->first();

        return response()->json($signature ? $this->present($signature) : (object) []);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->upsert($request);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return $this->upsert($request, $id);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $signature = Signature::query()->where('organization_id', $organization)->findOrFail($id);
        $signature->delete();

        return response()->json(['id' => $signature->id]);
    }

    private function upsert(Request $request, ?string $id = null): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $data = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
            'autoAdd' => ['required', 'boolean'],
        ]);

        $existing = $id !== null
            ? Signature::query()->where('organization_id', $organization)->findOrFail($id)
            : null;

        $signature = DB::transaction(function () use ($existing, $organization, $data): Signature {
            if ($data['autoAdd']) {
                Signature::query()->where('organization_id', $organization)->update(['auto_add' => false]);
            }
            $record = $existing ?? new Signature(['organization_id' => $organization]);
            $record->fill(['content' => $data['content'], 'auto_add' => $data['autoAdd']])->save();

            return $record;
        }, attempts: 3);

        return response()->json($this->present($signature), $existing ? 200 : 201);
    }

    private function present(Signature $signature): array
    {
        return [
            'id' => $signature->id,
            'organizationId' => $signature->organization_id,
            'content' => $signature->content,
            'autoAdd' => $signature->auto_add,
            'createdAt' => $signature->created_at?->toISOString(),
        ];
    }
}
