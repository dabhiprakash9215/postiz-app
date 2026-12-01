<?php

namespace App\Http\Controllers;

use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminController
{
    public function errors(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'platform' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'string', 'max:255'],
            'unknownFirst' => ['nullable', 'string'],
        ]);
        $page = (int) ($data['page'] ?? 0);
        $limit = (int) ($data['limit'] ?? 20);

        $query = Post::query()
            ->where(static function ($q): void {
                $q->whereIn('state', ['ERROR', 'FAILED'])->orWhereNotNull('last_error');
            })
            ->with(['connection:id,provider,handle,account_id', 'organization:id,name']);

        if (! empty($data['platform'])) {
            $platform = $data['platform'];
            $query->whereHas('connection', static fn ($q) => $q->where('provider', $platform));
        }
        if (! empty($data['email'])) {
            $email = '%'.$data['email'].'%';
            $query->whereHas('organization.memberships.user', static fn ($q) => $q->whereLike('email', $email));
        }

        $total = $query->count();
        $rows = $query->orderByDesc('updated_at')->offset($page * $limit)->limit($limit)->get();

        return response()->json([
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'errors' => $rows->map(static fn (Post $post) => [
                'id' => $post->id,
                'postId' => $post->id,
                'platform' => $post->connection?->provider,
                'handle' => $post->connection?->handle,
                'organizationId' => $post->organization_id,
                'organizationName' => $post->organization?->name,
                'message' => $post->last_error ?: 'Publishing failed',
                'state' => $post->state,
                'createdAt' => $post->updated_at?->toISOString(),
            ])->values()->all(),
        ]);
    }

    public function platforms(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $rows = DB::table('posts')
            ->join('social_connections', 'posts.social_connection_id', '=', 'social_connections.id')
            ->where(static function ($q): void {
                $q->whereIn('posts.state', ['ERROR', 'FAILED'])->orWhereNotNull('posts.last_error');
            })
            ->selectRaw('social_connections.provider as platform, COUNT(*) as count')
            ->groupBy('social_connections.provider')
            ->orderByDesc('count')
            ->get();

        return response()->json($rows->map(static fn ($row) => [
            'platform' => $row->platform,
            'count' => (int) $row->count,
        ])->values()->all());
    }

    public function stats(Request $request): JsonResponse
    {
        $this->assertSuperAdmin($request);
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'unknownOnly' => ['nullable', 'string'],
        ]);

        $from = ! empty($data['from']) ? Carbon::parse($data['from'], 'UTC')->startOfDay() : now()->subDays(30)->startOfDay();
        $to = ! empty($data['to']) ? Carbon::parse($data['to'], 'UTC')->endOfDay() : now()->endOfDay();

        $failedPosts = Post::query()
            ->whereBetween('updated_at', [$from, $to])
            ->where(static function ($q): void {
                $q->whereIn('state', ['ERROR', 'FAILED'])->orWhereNotNull('last_error');
            })
            ->count();

        return response()->json([
            'from' => $from->toISOString(),
            'to' => $to->toISOString(),
            'usersCount' => User::query()->count(),
            'organizationsCount' => Organization::query()->count(),
            'channelsCount' => SocialConnection::query()->where('disabled', false)->count(),
            'publishedPostsCount' => Post::query()->where('state', 'PUBLISHED')->whereBetween('published_at', [$from, $to])->count(),
            'failedPostsCount' => $failedPosts,
        ]);
    }

    public function queue(Request $request, string $name): JsonResponse
    {
        $this->assertSuperAdmin($request);

        $jobs = OrchestratorJob::query()
            ->where('type', 'like', $name.'%')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        return response()->json([
            'queue' => $name,
            'count' => $jobs->count(),
            'jobs' => $jobs->values()->all(),
        ]);
    }

    private function assertSuperAdmin(Request $request): void
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Unauthorized');
    }
}
