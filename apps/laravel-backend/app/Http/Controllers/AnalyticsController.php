<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\SocialAnalytics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class AnalyticsController
{
    private const APP_VIEW = 'https://public.api.bsky.app/xrpc/app.bsky.feed.getPosts';

    private const METRICS = ['likeCount' => 'Likes', 'replyCount' => 'Replies', 'repostCount' => 'Reposts', 'quoteCount' => 'Quotes'];

    public function __construct(private SocialAnalytics $socialAnalytics) {}

    public function channel(Request $request, string $id): JsonResponse
    {
        $connection = SocialConnection::query()->where('organization_id', $request->attributes->get('organization')->id)->findOrFail($id);
        $data = $request->validate(['date' => ['sometimes', 'integer', 'min:1', 'max:90']]);
        $days = (int) ($data['date'] ?? 7);
        if ($connection->provider !== 'bluesky') {
            return response()->json($this->socialAnalytics->channel($connection, $days));
        }

        $posts = $this->posts($request)->where('social_connection_id', $id)->where('state', 'PUBLISHED')
            ->whereNotNull('release_id')->where('published_at', '>=', now()->subDays($days)->startOfDay())
            ->orderByDesc('published_at')->limit(100)->get(['release_id', 'published_at']);

        return response()->json($this->metrics($posts));
    }

    public function post(Request $request, string $id): JsonResponse
    {
        $post = $this->posts($request)->with('connection')->findOrFail($id);
        $data = $request->validate(['date' => ['sometimes', 'integer', 'min:1', 'max:90']]);
        if ($post->connection->provider !== 'bluesky') {
            return response()->json(
                $post->state === 'PUBLISHED' && $post->release_id
                    ? $this->socialAnalytics->post($post, (int) ($data['date'] ?? 7))
                    : []
            );
        }

        $eligible = $post->state === 'PUBLISHED' && $post->release_id && $post->published_at;
        $series = $this->metrics($eligible ? collect([$post]) : collect());

        return response()->json(array_map(fn (array $metric) => $metric + ['snapshot' => true], $series));
    }

    private function metrics(Collection $posts): array
    {
        $groups = [];
        foreach ($posts->chunk(25) as $chunk) {
            $views = $this->views($chunk->pluck('release_id')->all());
            foreach ($chunk as $post) {
                if (! isset($views[$post->release_id])) {
                    continue;
                }
                $date = $post->published_at->toDateString();
                foreach (array_keys(self::METRICS) as $field) {
                    $groups[$date][$field] = ($groups[$date][$field] ?? 0) + max(0, (int) ($views[$post->release_id][$field] ?? 0));
                }
            }
        }
        ksort($groups);
        $series = [];
        foreach (self::METRICS as $field => $label) {
            if ($groups !== []) {
                $series[] = ['label' => $label, 'data' => array_map(
                    fn (string $day, array $metrics) => ['date' => $day, 'total' => $metrics[$field]],
                    array_keys($groups), $groups,
                )];
            }
        }

        return $series;
    }

    private function views(array $uris): array
    {
        sort($uris);
        $query = implode('&', array_map(fn (string $uri) => 'uris='.rawurlencode($uri), $uris));

        return Cache::remember('postiz-bluesky-views:'.hash('sha256', $query), 120, function () use ($query): array {
            try {
                $response = Http::acceptJson()->connectTimeout(3)->timeout(6)->withoutRedirecting()->get(self::APP_VIEW.'?'.$query);
            } catch (ConnectionException) {
                abort(502, 'Bluesky analytics is temporarily unavailable.');
            }
            abort_unless($response->successful() && is_array($items = $response->json('posts')), 502, 'Bluesky analytics is temporarily unavailable.');

            return collect($items)->filter(fn ($item) => is_array($item) && is_string($item['uri'] ?? null))->keyBy('uri')->all();
        });
    }

    private function posts(Request $request): Builder
    {
        return Post::query()->where('organization_id', $request->attributes->get('organization')->id);
    }
}
