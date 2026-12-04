<?php

namespace App\Http\Controllers;

use App\Models\OrchestratorJob;
use App\Models\Organization;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AdminMonitoringController
{
    public function dashboard(Request $request): JsonResponse
    {
        $data = $request->validate(['days' => ['sometimes', 'integer', 'in:7,30,90']]);
        $days = (int) ($data['days'] ?? 30);
        $today = Carbon::now('UTC')->startOfDay();
        $from = $today->copy()->subDays($days - 1);
        $to = $today->copy()->endOfDay();
        $published = Post::query()->where('state', 'PUBLISHED')->whereBetween('published_at', [$from, $to]);
        $byDate = (clone $published)->selectRaw('DATE(published_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(published_at)')->pluck('total', 'day');
        $channels = SocialConnection::query()->whereHas('organization')->where('disabled', false)->connected()
            ->selectRaw('provider, COUNT(*) as total')->groupBy('provider')->orderByDesc('total')->get()
            ->map(fn (SocialConnection $row) => ['provider' => $row->provider, 'count' => (int) $row->total]);
        $trend = [];
        for ($day = $from->copy(); $day->lte($today); $day->addDay()) {
            $date = $day->toDateString();
            $trend[] = ['day' => $date, 'count' => (int) ($byDate[$date] ?? 0)];
        }

        return response()->json([
            'from' => $from->toDateString(), 'to' => $today->toDateString(),
            'users' => User::query()->count(), 'workspaces' => Organization::query()->count(),
            'channels' => $channels->sum('count'), 'published' => $published->count(),
            'failed' => $this->failedPosts()->whereBetween('updated_at', [$from, $to])->count(),
            'trend' => $trend, 'platforms' => $channels,
            'alerts' => $this->failedPosts()->whereBetween('updated_at', [$from, $to])
                ->with('connection:id,provider')->latest('updated_at')->limit(5)->get()
                ->map(fn (Post $post) => ['id' => $post->id, 'platform' => $post->connection?->provider, 'at' => $post->updated_at?->toISOString()]),
            'services' => [
                $this->heartbeat('Publishing scheduler', 'publish_scheduler_activity'),
                $this->heartbeat('Background orchestrator', 'orchestrator_activity'),
            ],
        ]);
    }

    public function errors(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'provider' => ['nullable', 'string', 'max:64'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
        ]);
        $detail = $request->user()->is_super_admin;
        $query = $this->failedPosts()->with(['connection:id,provider,handle', 'organization:id,name']);
        if ($provider = $data['provider'] ?? null) {
            $query->whereHas('connection', fn (Builder $connection) => $connection->where('provider', $provider));
        }
        if ($detail && ($search = $data['q'] ?? null)) {
            $query->where(function (Builder $posts) use ($search): void {
                $like = '%'.$search.'%';
                $posts->whereLike('last_error', $like)->orWhere('id', $search)
                    ->orWhereHas('connection', fn (Builder $connection) => $connection->whereLike('handle', $like));
            });
        }
        $providers = SocialConnection::query()->whereIn('id', $this->failedPosts()->select('social_connection_id'))
            ->select('provider')->distinct()->orderBy('provider')->pluck('provider');
        $items = $query->latest('updated_at')->orderBy('id')->paginate(25)->through(fn (Post $post) => [
            'id' => $post->id, 'platform' => $post->connection?->provider,
            'workspace' => $detail ? $post->organization?->name : null,
            'handle' => $detail ? $post->connection?->handle : null,
            'message' => $detail ? $this->redact($post->last_error) : 'Publishing failed',
            'state' => $post->state, 'at' => $post->updated_at?->toISOString(),
        ]);

        return response()->json(['items' => $items->items(), 'page' => $items->currentPage(), 'pages' => $items->lastPage(), 'providers' => $providers]);
    }

    public function queues(Request $request): JsonResponse
    {
        $data = $request->validate(['queue' => ['sometimes', 'in:all,publish,sync,analytics,media']]);
        $queue = $data['queue'] ?? 'all';
        $publish = ScheduledPublishJob::query();
        $jobs = OrchestratorJob::query();
        $prefixes = match ($queue) {
            'sync' => ['google.', 'integrations.refresh-token', 'gmail.'],
            'analytics' => ['analytics.'],
            'media' => ['media.', 'clipping', 'video.'],
            default => [],
        };
        if ($prefixes !== []) {
            $jobs->where(function (Builder $query) use ($prefixes): void {
                foreach ($prefixes as $prefix) {
                    $query->orWhere('type', 'like', $prefix.'%');
                }
            });
        }
        $includePublish = in_array($queue, ['all', 'publish'], true);
        $includeOther = $queue !== 'publish';
        $counts = ['queued' => 0, 'running' => 0, 'failed' => 0, 'completed' => 0];
        foreach (array_filter([$includePublish ? $publish : null, $includeOther ? $jobs : null]) as $source) {
            foreach ((clone $source)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status') as $status => $count) {
                $key = $status === 'published' ? 'completed' : $status;
                if (isset($counts[$key])) $counts[$key] += (int) $count;
            }
        }
        $rows = collect();
        if ($includePublish) {
            $rows = $publish->latest('updated_at')->orderBy('post_id')->limit(50)
                ->get(['post_id', 'status', 'attempts', 'available_at', 'updated_at'])
                ->map(fn (ScheduledPublishJob $job) => $this->job($job->post_id, 'publish', $job));
        }
        if ($includeOther) {
            $rows = $rows->concat($jobs->latest('updated_at')->orderBy('id')->limit(50)
                ->get(['id', 'type', 'status', 'attempts', 'available_at', 'updated_at'])
                ->map(fn (OrchestratorJob $job) => $this->job($job->id, $job->type, $job)));
        }

        return response()->json(['counts' => $counts, 'items' => $rows->sortByDesc('updatedAt')->take(50)->values()]);
    }

    private function failedPosts(): Builder
    {
        return Post::query()->whereIn('state', ['ERROR', 'FAILED']);
    }

    private function heartbeat(string $name, string $table): array
    {
        $time = DB::table($table)->where('id', 1)->value('last_finished_at');
        $at = $time ? Carbon::parse($time)->toISOString() : null;
        return ['name' => $name, 'at' => $at, 'status' => $at === null ? 'No heartbeat' : (Carbon::parse($time)->lt(now()->subMinutes(5)) ? 'Delayed' : 'Reporting')];
    }

    private function job(string $id, string $type, ScheduledPublishJob|OrchestratorJob $job): array
    {
        return [
            'id' => $id, 'type' => $type, 'status' => $job->status, 'attempts' => $job->attempts,
            'availableAt' => $job->available_at?->toISOString(), 'updatedAt' => $job->updated_at?->toISOString(),
        ];
    }

    private function redact(?string $message): string
    {
        if (! $message || preg_match('/[{}\r\n]|https?:\/\/|token|password|secret|authorization|credential|bearer/i', $message)) {
            return 'Publishing failed. Provider details were withheld.';
        }

        return mb_substr($message, 0, 250);
    }
}
