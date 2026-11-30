<?php

namespace App\Http\Controllers;

use App\Models\SocialConnection;
use App\Models\Webhook;
use App\Orchestration\SafeUrl;
use App\Policies\MembershipPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class WebhookController
{
    public function __construct(private SafeUrl $safeUrl) {}

    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $webhooks = Webhook::query()->where('organization_id', $organization)
            ->with('integrations:id,handle')
            ->orderBy('created_at')->get();

        return response()->json($webhooks->map(static fn (Webhook $webhook) => [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'url' => $webhook->url,
            'organizationId' => $webhook->organization_id,
            'integrations' => $webhook->integrations->map(static fn (SocialConnection $channel) => [
                'integration' => [
                    'id' => $channel->id,
                    'name' => $channel->handle,
                    'picture' => '/no-picture.jpg',
                ],
            ])->values()->all(),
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
        $webhook = Webhook::query()->where('organization_id', $request->attributes->get('organization')->id)
            ->findOrFail($id);
        $webhook->delete();

        return response()->json(['id' => $webhook->id]);
    }

    public function send(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);
        $target = $this->safeUrl->resolve($data['url'], httpsOnly: true);
        if ($target === null) {
            throw ValidationException::withMessages([
                'url' => 'Webhook URL must be a public HTTPS URL and cannot point to internal network addresses',
            ]);
        }

        try {
            $this->safeUrl->client($target)->asJson()->post($target['url'], $request->all());
        } catch (Throwable) {
            // Node returns { send: true } even when the target endpoint rejects or times out.
        }

        return response()->json(['send' => true]);
    }

    private function upsert(Request $request, bool $update): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $data = $request->validate([
            'id' => [$update ? 'required' : 'nullable', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'url' => ['required', 'string', 'max:2048'],
            'integrations' => ['present', 'array', 'max:100'],
            'integrations.*.id' => ['required', 'uuid'],
        ]);

        if (! $this->safeUrl->isSafe($data['url'], httpsOnly: true)) {
            throw ValidationException::withMessages([
                'url' => 'Webhook URL must be a public HTTPS URL and cannot point to internal network addresses',
            ]);
        }

        $channelIds = array_values(array_unique(array_column($data['integrations'], 'id')));
        if ($channelIds !== []) {
            $ownedCount = SocialConnection::query()->where('organization_id', $organization)
                ->whereKey($channelIds)->count();
            if ($ownedCount !== count($channelIds)) {
                throw ValidationException::withMessages(['integrations' => 'Use channels from this organization.']);
            }
        }

        $existing = ! empty($data['id'])
            ? Webhook::query()->where('organization_id', $organization)->findOrFail($data['id'])
            : null;

        $webhook = DB::transaction(function () use ($existing, $organization, $data, $channelIds): Webhook {
            $record = $existing ?? new Webhook(['organization_id' => $organization]);
            $record->fill(['name' => $data['name'], 'url' => $data['url']])->save();
            $record->integrations()->sync($channelIds);

            return $record;
        }, attempts: 3);

        return response()->json(['id' => $webhook->id], $existing ? 200 : 201);
    }
}
