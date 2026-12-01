<?php

namespace App\Http\Controllers;

use App\Models\AutoPost;
use App\Models\SocialConnection;
use App\Orchestration\SafeUrl;
use App\Orchestration\Workflows;
use App\Policies\MembershipPolicy;
use App\Services\RssFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AutoPostController
{
    private const WORKFLOW_TYPE = 'plugs.autopost';

    public function __construct(private SafeUrl $safeUrl, private RssFeedService $feeds) {}

    public function index(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $autoposts = AutoPost::query()->where('organization_id', $organization)
            ->orderBy('created_at')->get();

        return response()->json($autoposts->map(fn (AutoPost $autopost) => $this->present($autopost))->values()->all());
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
        $autopost = AutoPost::query()->where('organization_id', $organization)->findOrFail($id);

        DB::transaction(function () use ($autopost): void {
            $autopost->update(['active' => false]);
            $autopost->delete();
            Workflows::cancel(self::WORKFLOW_TYPE.':'.$autopost->id);
        }, attempts: 3);

        return response()->json(['id' => $autopost->id]);
    }

    public function changeActive(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $organization = $request->attributes->get('organization')->id;
        $autopost = AutoPost::query()->where('organization_id', $organization)->findOrFail($id);

        DB::transaction(function () use ($autopost, $data): void {
            $autopost->update(['active' => $data['active']]);
            $this->syncWorkflow($autopost);
        }, attempts: 3);

        return response()->json($this->present($autopost->refresh()));
    }

    public function send(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);
        if (! $this->safeUrl->isSafe($data['url'], httpsOnly: true)) {
            throw ValidationException::withMessages([
                'url' => 'URL must be a public HTTPS URL and cannot point to internal network addresses',
            ]);
        }

        $latest = $this->feeds->latest($data['url']);
        if ($latest === null) {
            return response()->json(['success' => false]);
        }

        return response()->json(['success' => true] + $latest);
    }

    private function upsert(Request $request, ?string $id = null): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'content' => ['nullable', 'string', 'max:15000'],
            'lastUrl' => ['nullable', 'string', 'max:2048'],
            'onSlot' => ['required', 'boolean'],
            'syncLast' => ['required', 'boolean'],
            'url' => ['required', 'string', 'max:2048'],
            'active' => ['required', 'boolean'],
            'addPicture' => ['required', 'boolean'],
            'generateContent' => ['required', 'boolean'],
            'integrations' => ['present', 'array', 'max:100'],
            'integrations.*.id' => ['required', 'uuid'],
        ]);

        if (! $this->safeUrl->isSafe($data['url'], httpsOnly: true)) {
            throw ValidationException::withMessages([
                'url' => 'Autopost URL must be a public HTTPS URL and cannot point to internal network addresses',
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

        $existing = $id !== null
            ? AutoPost::query()->where('organization_id', $organization)->findOrFail($id)
            : null;

        $autopost = DB::transaction(function () use ($existing, $organization, $data, $channelIds): AutoPost {
            $record = $existing ?? new AutoPost(['organization_id' => $organization]);
            $record->fill([
                'title' => $data['title'],
                'content' => $data['content'] ?? null,
                'last_url' => (string) ($data['lastUrl'] ?? ''),
                'on_slot' => $data['onSlot'],
                'sync_last' => $data['syncLast'],
                'url' => $data['url'],
                'active' => $data['active'],
                'add_picture' => $data['addPicture'],
                'generate_content' => $data['generateContent'],
                'integrations' => array_map(static fn (string $channelId) => ['id' => $channelId], $channelIds),
            ])->save();

            $this->syncWorkflow($record);

            return $record;
        }, attempts: 3);

        return response()->json([
            'id' => $autopost->id,
            'active' => $autopost->active,
        ], $existing ? 200 : 201);
    }

    private function syncWorkflow(AutoPost $autopost): void
    {
        $key = self::WORKFLOW_TYPE.':'.$autopost->id;
        if ($autopost->active) {
            Workflows::start(
                self::WORKFLOW_TYPE,
                ['autopost_id' => $autopost->id, 'organization_id' => $autopost->organization_id],
                $key,
                null,
                $autopost->organization_id,
            );
        } else {
            Workflows::cancel($key);
        }
    }

    private function present(AutoPost $autopost): array
    {
        return [
            'id' => $autopost->id,
            'organizationId' => $autopost->organization_id,
            'title' => $autopost->title,
            'content' => $autopost->content ?? '',
            'onSlot' => $autopost->on_slot,
            'syncLast' => $autopost->sync_last,
            'url' => $autopost->url,
            'lastUrl' => $autopost->last_url,
            'active' => $autopost->active,
            'addPicture' => $autopost->add_picture,
            'generateContent' => $autopost->generate_content,
            'integrations' => json_encode($autopost->integrations ?? [], JSON_THROW_ON_ERROR),
        ];
    }
}
