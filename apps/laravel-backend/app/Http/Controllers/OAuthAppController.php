<?php

namespace App\Http\Controllers;

use App\Models\OAuthApp;
use App\Models\OAuthAuthorization;
use App\Policies\MembershipPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OAuthAppController
{
    public function show(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $app = OAuthApp::query()->where('organization_id', $organization)->where('is_dynamic', false)->first();

        return response()->json($app ? $this->present($app) : null);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        abort_if(
            OAuthApp::query()->where('organization_id', $organization)->where('is_dynamic', false)->exists(),
            409,
            'Organization already has an OAuth application.'
        );

        $data = $this->validateApp($request);
        $clientId = 'postiz_'.Str::random(24);
        $plainSecret = 'postiz_secret_'.Str::random(40);

        $app = OAuthApp::query()->create([
            'organization_id' => $organization,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'picture' => $data['picture'] ?? null,
            'client_id' => $clientId,
            'client_secret_hash' => hash('sha256', $plainSecret),
            'redirect_uris' => array_values($data['redirectUris']),
            'is_dynamic' => false,
        ]);

        return response()->json($this->present($app) + ['clientSecret' => $plainSecret], 201);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $app = OAuthApp::query()->where('organization_id', $organization)->where('is_dynamic', false)->firstOrFail();

        $data = $this->validateApp($request);
        $app->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? $app->description,
            'picture' => $data['picture'] ?? $app->picture,
            'redirect_uris' => array_values($data['redirectUris']),
        ]);

        return response()->json($this->present($app->refresh()));
    }

    public function destroy(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $app = OAuthApp::query()->where('organization_id', $organization)->where('is_dynamic', false)->firstOrFail();
        $app->delete();

        return response()->json(['deleted' => true]);
    }

    public function rotateSecret(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $app = OAuthApp::query()->where('organization_id', $organization)->where('is_dynamic', false)->firstOrFail();

        $plainSecret = 'postiz_secret_'.Str::random(40);
        $app->update(['client_secret_hash' => hash('sha256', $plainSecret)]);

        return response()->json(['clientId' => $app->client_id, 'clientSecret' => $plainSecret]);
    }

    public function approvedApps(Request $request): JsonResponse
    {
        $items = OAuthAuthorization::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('revoked_at')
            ->with('app:id,name,description,picture,client_id')
            ->orderByDesc('created_at')
            ->get();

        return response()->json($items->map(static fn (OAuthAuthorization $auth) => [
            'id' => $auth->id,
            'appId' => $auth->oauth_app_id,
            'name' => $auth->app?->name,
            'description' => $auth->app?->description,
            'picture' => $auth->app?->picture,
            'scopes' => $auth->scopes,
            'createdAt' => $auth->created_at?->toISOString(),
        ])->values()->all());
    }

    public function revokeApprovedApp(Request $request, string $id): JsonResponse
    {
        $auth = OAuthAuthorization::query()->where('user_id', $request->user()->id)->findOrFail($id);
        $auth->update(['revoked_at' => now()]);

        return response()->json(['id' => $auth->id, 'revoked' => true]);
    }

    private function validateApp(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'picture' => ['nullable', 'string', 'max:512'],
            'redirectUris' => ['required', 'array', 'min:1', 'max:10'],
            'redirectUris.*' => ['required', 'url', 'max:512'],
        ]);
    }

    private function present(OAuthApp $app): array
    {
        return [
            'id' => $app->id,
            'name' => $app->name,
            'description' => $app->description,
            'picture' => $app->picture,
            'clientId' => $app->client_id,
            'redirectUris' => $app->redirect_uris,
            'createdAt' => $app->created_at?->toISOString(),
            'updatedAt' => $app->updated_at?->toISOString(),
        ];
    }
}
