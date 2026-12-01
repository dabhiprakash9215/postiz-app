<?php

namespace App\Social;

use App\Models\Post;
use App\Models\SocialConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SocialAnalytics
{
    private const META_GRAPH = 'https://graph.facebook.com/v23.0';

    public function channel(SocialConnection $connection, int $days): array
    {
        if (! $connection->access_token) {
            return [];
        }

        $key = 'postiz-analytics:'.$connection->id.':'.$days.':'.substr(hash('sha256', (string) $connection->access_token), 0, 12);

        return Cache::remember($key, 600, function () use ($connection, $days): array {
            try {
                return match ($connection->provider) {
                    'facebook' => $this->facebook($connection, $days),
                    'instagram', 'instagram-standalone' => $this->instagram($connection, $days),
                    'threads' => $this->threads($connection, $days),
                    'linkedin-page' => $this->linkedinPage($connection, $days),
                    'pinterest' => $this->pinterest($connection, $days),
                    'youtube' => $this->youtube($connection, $days),
                    'gmb' => $this->gmb($connection, $days),
                    'tiktok-business' => $this->tiktokBusiness($connection),
                    'tiktok' => $this->tiktok($connection),
                    'x' => $this->x($connection, $days),
                    default => [],
                };
            } catch (ConnectionException) {
                return [];
            }
        });
    }

    public function post(Post $post, int $days): array
    {
        $connection = $post->connection;
        if (! $connection?->access_token || ! $post->release_id) {
            return [];
        }

        try {
            $series = match ($connection->provider) {
                'facebook' => $this->facebookPost($connection, $post->release_id),
                'instagram', 'instagram-standalone' => $this->instagramPost($connection, $post->release_id),
                'threads' => $this->threadsPost($connection, $post->release_id),
                'pinterest' => $this->pinterestPost($connection, $post->release_id, $days),
                'youtube' => $this->youtubePost($connection, $post->release_id),
                'tiktok-business' => $this->tiktokBusinessPost($connection, $post->release_id),
                'tiktok' => $this->tiktokPost($connection, $post->release_id),
                'x' => $this->xPost($connection, $post->release_id),
                default => [],
            };

            return array_map(static fn (array $metric) => $metric + ['snapshot' => true], $series);
        } catch (ConnectionException) {
            return [];
        }
    }

    private function facebook(SocialConnection $connection, int $days): array
    {
        if (config('postiz.facebook_disable_insights')) {
            return [];
        }
        $since = now()->subDays($days)->startOfDay()->timestamp;
        $until = now()->endOfDay()->timestamp;
        $res = $this->get(self::META_GRAPH.'/'.$connection->account_id.'/insights', [
            'metric' => 'page_total_media_view_unique,page_media_view,page_post_engagements,page_daily_follows',
            'access_token' => $connection->access_token,
            'period' => 'day',
            'since' => $since,
            'until' => $until,
        ]);
        if (! $res->successful() || $res->json('error')) {
            return [];
        }

        $labels = [
            'page_total_media_view_unique' => 'Page Impressions',
            'page_post_engagements' => 'Posts Engagement',
            'page_daily_follows' => 'Page followers',
            'page_media_view' => 'Media views',
        ];

        return collect($res->json('data', []))->map(static fn (array $metric) => [
            'label' => $labels[$metric['name'] ?? ''] ?? ($metric['name'] ?? 'Metric'),
            'percentageChange' => 5,
            'data' => array_map(static fn (array $v) => [
                'total' => is_array($v['value'] ?? null) ? array_sum(array_map('intval', $v['value'])) : (int) ($v['value'] ?? 0),
                'date' => Carbon::parse($v['end_time'] ?? 'now')->toDateString(),
            ], $metric['values'] ?? []),
        ])->values()->all();
    }

    private function facebookPost(SocialConnection $connection, string $releaseId): array
    {
        $today = now()->toDateString();
        $res = $this->get(self::META_GRAPH.'/'.$releaseId.'/insights', [
            'metric' => 'post_total_media_view_unique,post_reactions_by_type_total,post_clicks',
            'access_token' => $connection->access_token,
        ]);
        if (! $res->successful()) {
            return [];
        }

        return collect($res->json('data', []))->map(static function (array $metric) use ($today): ?array {
            $value = $metric['values'][0]['value'] ?? null;
            if ($value === null) {
                return null;
            }
            $total = is_array($value) ? array_sum(array_map('intval', $value)) : (int) $value;
            $label = match ($metric['name'] ?? '') {
                'post_total_media_view_unique' => 'Reach',
                'post_reactions_by_type_total' => 'Reactions',
                'post_clicks' => 'Clicks',
                default => $metric['name'] ?? 'Metric',
            };

            return ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $total, 'date' => $today]]];
        })->filter()->values()->all();
    }

    private function instagram(SocialConnection $connection, int $days): array
    {
        [$token] = explode('___', (string) $connection->access_token, 2);
        $host = $connection->provider === 'instagram-standalone' ? 'graph.instagram.com' : 'graph.facebook.com';
        $since = now()->subDays($days)->startOfDay()->timestamp;
        $until = now()->startOfDay()->timestamp;

        $res = $this->get('https://'.$host.'/v23.0/'.$connection->account_id.'/insights', [
            'metric' => 'follower_count,reach', 'access_token' => $token, 'period' => 'day', 'since' => $since, 'until' => $until,
        ]);
        $res2 = $this->get('https://'.$host.'/v23.0/'.$connection->account_id.'/insights', [
            'metric_type' => 'total_value', 'metric' => 'likes,views,comments,shares,saves,replies',
            'access_token' => $token, 'period' => 'day', 'since' => $since, 'until' => $until,
        ]);

        $series = [];
        foreach (($res->json('data') ?? []) as $metric) {
            $series[] = [
                'label' => ucwords(str_replace('_', ' ', (string) ($metric['name'] ?? 'metric'))),
                'percentageChange' => 5,
                'data' => array_map(static fn (array $v) => [
                    'total' => (int) ($v['value'] ?? 0),
                    'date' => Carbon::parse($v['end_time'] ?? 'now')->toDateString(),
                ], $metric['values'] ?? []),
            ];
        }
        $today = now()->toDateString();
        foreach (($res2->json('data') ?? []) as $metric) {
            $series[] = [
                'label' => ucwords(str_replace('_', ' ', (string) ($metric['name'] ?? 'metric'))),
                'percentageChange' => 5,
                'data' => [['total' => (int) ($metric['total_value']['value'] ?? 0), 'date' => $today]],
            ];
        }

        return $series;
    }

    private function instagramPost(SocialConnection $connection, string $releaseId): array
    {
        [$token] = explode('___', (string) $connection->access_token, 2);
        $host = $connection->provider === 'instagram-standalone' ? 'graph.instagram.com' : 'graph.facebook.com';
        $res = $this->get('https://'.$host.'/v23.0/'.$releaseId.'/insights', [
            'metric' => 'views,reach,saved,likes,comments,shares',
            'access_token' => $token,
        ]);
        if (! $res->successful()) {
            return [];
        }
        $today = now()->toDateString();

        return collect($res->json('data', []))->map(static fn (array $m) => [
            'label' => $m['name'] === 'saved' ? 'Saves' : ucfirst((string) $m['name']),
            'percentageChange' => 0,
            'data' => [['total' => (string) ($m['values'][0]['value'] ?? 0), 'date' => $today]],
        ])->values()->all();
    }

    private function threads(SocialConnection $connection, int $days): array
    {
        $res = $this->get('https://graph.threads.net/v1.0/'.$connection->account_id.'/threads_insights', [
            'metric' => 'views,likes,replies,reposts,quotes',
            'access_token' => $connection->access_token,
            'period' => 'day',
            'since' => now()->subDays($days)->timestamp,
            'until' => now()->endOfDay()->timestamp,
        ]);
        if (! $res->successful()) {
            return [];
        }
        $today = now()->toDateString();

        return collect($res->json('data', []))->map(static fn (array $m) => [
            'label' => ucfirst((string) ($m['name'] ?? 'Metric')),
            'percentageChange' => 5,
            'data' => isset($m['total_value'])
                ? [['total' => (int) ($m['total_value']['value'] ?? 0), 'date' => $today]]
                : array_map(static fn (array $v) => ['total' => (int) ($v['value'] ?? 0), 'date' => Carbon::parse($v['end_time'] ?? 'now')->toDateString()], $m['values'] ?? []),
        ])->values()->all();
    }

    private function threadsPost(SocialConnection $connection, string $releaseId): array
    {
        $res = $this->get('https://graph.threads.net/v1.0/'.$releaseId.'/insights', [
            'metric' => 'views,likes,replies,reposts,quotes',
            'access_token' => $connection->access_token,
        ]);
        if (! $res->successful()) {
            return [];
        }
        $today = now()->toDateString();

        return collect($res->json('data', []))->map(static fn (array $m) => [
            'label' => ucfirst((string) ($m['name'] ?? 'Metric')),
            'percentageChange' => 0,
            'data' => [['total' => (string) ($m['values'][0]['value'] ?? 0), 'date' => $today]],
        ])->values()->all();
    }

    private function linkedinPage(SocialConnection $connection, int $days): array
    {
        $end = now()->getTimestampMs();
        $start = now()->subDays($days)->getTimestampMs();
        $urn = rawurlencode('urn:li:organization:'.$connection->account_id);
        $interval = "(timeRange:(start:{$start},end:{$end}),timeGranularityType:DAY)";
        $headers = [
            'Authorization' => 'Bearer '.$connection->access_token,
            'Linkedin-Version' => '202601',
            'X-Restli-Protocol-Version' => '2.0.0',
        ];
        $res = Http::withHeaders($headers)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get("https://api.linkedin.com/v2/organizationPageStatistics?q=organization&organization={$urn}&timeIntervals={$interval}");
        $res2 = Http::withHeaders($headers)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get("https://api.linkedin.com/v2/organizationalEntityShareStatistics?q=organizationalEntity&organizationalEntity={$urn}&timeIntervals={$interval}");

        $series = ['Page Views' => [], 'Impressions' => [], 'Clicks' => [], 'Likes' => [], 'Comments' => []];
        foreach (($res->json('elements') ?? []) as $row) {
            if (isset($row['totalPageStatistics']['views']['allPageViews']['pageViews'])) {
                $day = Carbon::createFromTimestampMs($row['timeRange']['start'] ?? $start)->toDateString();
                $series['Page Views'][] = ['total' => (int) $row['totalPageStatistics']['views']['allPageViews']['pageViews'], 'date' => $day];
            }
        }
        foreach (($res2->json('elements') ?? []) as $row) {
            $stats = $row['totalShareStatistics'] ?? [];
            $day = Carbon::createFromTimestampMs($row['timeRange']['start'] ?? $start)->toDateString();
            foreach (['impressionCount' => 'Impressions', 'clickCount' => 'Clicks', 'likeCount' => 'Likes', 'commentCount' => 'Comments'] as $key => $label) {
                if (isset($stats[$key])) {
                    $series[$label][] = ['total' => (int) $stats[$key], 'date' => $day];
                }
            }
        }

        return collect($series)->filter(fn ($data) => $data !== [])
            ->map(fn ($data, $label) => ['label' => $label, 'percentageChange' => 5, 'data' => $data])
            ->values()->all();
    }

    private function pinterest(SocialConnection $connection, int $days): array
    {
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://api.pinterest.com/v5/user_account/analytics', [
                'start_date' => now()->subDays(min($days, 89))->toDateString(),
                'end_date' => now()->toDateString(),
            ]);
        if (! $res->successful()) {
            return [];
        }
        $map = [
            'PIN_CLICK_RATE' => 'Pin click rate',
            'IMPRESSION' => 'Impressions',
            'PIN_CLICK' => 'Pin Clicks',
            'ENGAGEMENT' => 'Engagement',
            'SAVE' => 'Saves',
        ];
        $buckets = array_fill_keys(array_values($map), []);
        foreach (($res->json('all.daily_metrics') ?? []) as $item) {
            foreach ($map as $metric => $label) {
                if (isset($item['metrics'][$metric])) {
                    $buckets[$label][] = ['date' => $item['date'] ?? '', 'total' => $item['metrics'][$metric]];
                }
            }
        }

        return collect($buckets)->map(fn ($data, $label) => ['label' => $label, 'data' => $data])->values()->all();
    }

    private function pinterestPost(SocialConnection $connection, string $releaseId, int $days): array
    {
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://api.pinterest.com/v5/pins/'.$releaseId.'/analytics', [
                'start_date' => now()->subDays(min($days, 89))->toDateString(),
                'end_date' => now()->toDateString(),
                'metric_types' => 'IMPRESSION,PIN_CLICK,SAVE,OUTBOUND_CLICK',
            ]);
        if (! $res->successful()) {
            return [];
        }
        $summary = $res->json('all.summary_metrics', []);
        $today = now()->toDateString();

        return collect(['IMPRESSION' => 'Impressions', 'PIN_CLICK' => 'Pin Clicks', 'SAVE' => 'Saves', 'OUTBOUND_CLICK' => 'Outbound Clicks'])
            ->filter(fn ($label, $key) => isset($summary[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $summary[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function youtube(SocialConnection $connection, int $days): array
    {
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://youtubeanalytics.googleapis.com/v2/reports', [
                'ids' => 'channel==MINE',
                'startDate' => now()->subDays($days)->toDateString(),
                'endDate' => now()->toDateString(),
                'metrics' => 'views,estimatedMinutesWatched,averageViewDuration,averageViewPercentage,subscribersGained,likes,subscribersLost',
                'dimensions' => 'day',
                'sort' => 'day',
            ]);
        if (! $res->successful()) {
            return [];
        }
        $headers = array_column($res->json('columnHeaders', []), 'name');
        $rows = $res->json('rows', []);
        if ($headers === [] || $rows === []) {
            return [];
        }
        $dayIdx = array_search('day', $headers, true);
        $metrics = [
            'estimatedMinutesWatched' => 'Estimated Minutes Watched',
            'averageViewDuration' => 'Average View Duration',
            'averageViewPercentage' => 'Average View Percentage',
            'subscribersGained' => 'Subscribers Gained',
            'subscribersLost' => 'Subscribers Lost',
            'likes' => 'Likes',
        ];
        $out = [];
        foreach ($metrics as $col => $label) {
            $idx = array_search($col, $headers, true);
            if ($idx === false) {
                continue;
            }
            $out[] = [
                'label' => $label,
                'data' => array_map(static fn (array $r) => ['total' => $r[$idx] ?? 0, 'date' => $dayIdx !== false ? ($r[$dayIdx] ?? '') : ''], $rows),
            ];
        }

        return $out;
    }

    private function youtubePost(SocialConnection $connection, string $releaseId): array
    {
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://www.googleapis.com/youtube/v3/videos', [
                'part' => 'statistics',
                'id' => $releaseId,
            ]);
        $stats = $res->json('items.0.statistics');
        if (! $res->successful() || ! is_array($stats)) {
            return [];
        }
        $today = now()->toDateString();

        return collect(['viewCount' => 'Views', 'likeCount' => 'Likes', 'commentCount' => 'Comments'])
            ->filter(fn ($label, $key) => isset($stats[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $stats[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function gmb(SocialConnection $connection, int $days): array
    {
        $locationId = explode('/locations/', (string) $connection->account_id)[1] ?? $connection->account_id;
        $start = now()->subDays($days);
        $end = now();
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://businessprofileperformance.googleapis.com/v1/locations/'.$locationId.':fetchMultiDailyMetricsTimeSeries', [
                'dailyMetrics' => ['WEBSITE_CLICKS', 'CALL_CLICKS', 'BUSINESS_DIRECTION_REQUESTS', 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS'],
                'dailyRange.startDate.year' => $start->year, 'dailyRange.startDate.month' => $start->month, 'dailyRange.startDate.day' => $start->day,
                'dailyRange.endDate.year' => $end->year, 'dailyRange.endDate.month' => $end->month, 'dailyRange.endDate.day' => $end->day,
            ]);
        if (! $res->successful()) {
            return [];
        }
        $labels = [
            'WEBSITE_CLICKS' => 'Website Clicks',
            'CALL_CLICKS' => 'Phone Calls',
            'BUSINESS_DIRECTION_REQUESTS' => 'Direction Requests',
            'BUSINESS_IMPRESSIONS_DESKTOP_MAPS' => 'Desktop Map Views',
            'BUSINESS_IMPRESSIONS_MOBILE_MAPS' => 'Mobile Map Views',
        ];
        $series = $res->json('multiDailyMetricTimeSeries.0.dailyMetricTimeSeries', []);

        return collect($series)->map(static fn (array $s) => [
            'label' => $labels[$s['dailyMetric'] ?? ''] ?? ($s['dailyMetric'] ?? 'Metric'),
            'data' => array_map(static fn (array $d) => [
                'total' => (int) ($d['value'] ?? 0),
                'date' => sprintf('%04d-%02d-%02d', $d['date']['year'] ?? 1970, $d['date']['month'] ?? 1, $d['date']['day'] ?? 1),
            ], $s['timeSeries']['datedValues'] ?? []),
        ])->values()->all();
    }

    private function tiktokBusiness(SocialConnection $connection): array
    {
        $today = now()->toDateString();
        $res = Http::withHeaders(['Access-Token' => (string) $connection->access_token])->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://business-api.tiktok.com/open_api/v1.3/business/get/', [
                'business_id' => $connection->account_id,
                'fields' => json_encode(['followers_count', 'following_count', 'total_likes', 'videos_count']),
            ]);
        $stats = $res->json('data');
        if (! $res->successful() || ($res->json('code') ?? -1) !== 0 || ! is_array($stats)) {
            return [];
        }
        $map = ['followers_count' => 'Followers', 'following_count' => 'Following', 'total_likes' => 'Total Likes', 'videos_count' => 'Videos'];

        return collect($map)->filter(fn ($label, $key) => isset($stats[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $stats[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function tiktokBusinessPost(SocialConnection $connection, string $releaseId): array
    {
        $today = now()->toDateString();
        $res = Http::withHeaders(['Access-Token' => (string) $connection->access_token])->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://business-api.tiktok.com/open_api/v1.3/business/video/list/', [
                'business_id' => $connection->account_id,
                'fields' => json_encode(['item_id', 'likes', 'comments', 'shares', 'video_views']),
                'filters' => json_encode(['video_ids' => [$releaseId]]),
            ]);
        $video = $res->json('data.videos.0');
        if (! $res->successful() || ($res->json('code') ?? -1) !== 0 || ! is_array($video)) {
            return [];
        }

        return collect(['video_views' => 'Views', 'likes' => 'Likes', 'comments' => 'Comments', 'shares' => 'Shares'])
            ->filter(fn ($label, $key) => isset($video[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $video[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function tiktok(SocialConnection $connection): array
    {
        $today = now()->toDateString();
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://open.tiktokapis.com/v2/user/info/', ['fields' => 'follower_count,following_count,likes_count,video_count']);
        $user = $res->json('data.user');
        if (! $res->successful() || ! is_array($user)) {
            return [];
        }

        return collect(['follower_count' => 'Followers', 'following_count' => 'Following', 'likes_count' => 'Total Likes', 'video_count' => 'Videos'])
            ->filter(fn ($label, $key) => isset($user[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $user[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function tiktokPost(SocialConnection $connection, string $releaseId): array
    {
        $today = now()->toDateString();
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->post('https://open.tiktokapis.com/v2/video/query/?fields=id,like_count,comment_count,share_count,view_count', [
                'filters' => ['video_ids' => [$releaseId]],
            ]);
        $video = $res->json('data.videos.0');
        if (! $res->successful() || ! is_array($video)) {
            return [];
        }

        return collect(['view_count' => 'Views', 'like_count' => 'Likes', 'comment_count' => 'Comments', 'share_count' => 'Shares'])
            ->filter(fn ($label, $key) => isset($video[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $video[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function x(SocialConnection $connection, int $days): array
    {
        $since = now()->subDays(min($days, 100))->startOfDay();
        $until = now()->endOfDay();
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://api.x.com/2/users/'.$connection->account_id.'/tweets', [
                'max_results' => 100,
                'start_time' => $since->toIso8601String(),
                'end_time' => $until->toIso8601String(),
                'tweet.fields' => 'public_metrics',
            ]);
        $tweets = $res->json('data', []);
        if (! $res->successful() || $tweets === []) {
            return [];
        }
        $totals = ['impression_count' => 0, 'bookmark_count' => 0, 'like_count' => 0, 'quote_count' => 0, 'reply_count' => 0, 'retweet_count' => 0];
        foreach ($tweets as $tweet) {
            foreach ($totals as $metric => $sum) {
                $totals[$metric] = $sum + (int) ($tweet['public_metrics'][$metric] ?? 0);
            }
        }

        return collect($totals)->map(static fn (int $val, string $key) => [
            'label' => strtoupper(str_replace('_', ' ', str_replace('_count', '', $key))),
            'percentageChange' => 5,
            'data' => [
                ['total' => '0', 'date' => $since->toDateString()],
                ['total' => (string) $val, 'date' => $until->toDateString()],
            ],
        ])->values()->all();
    }

    private function xPost(SocialConnection $connection, string $releaseId): array
    {
        $today = now()->toDateString();
        $res = Http::withToken((string) $connection->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
            ->get('https://api.x.com/2/tweets/'.$releaseId, ['tweet.fields' => 'public_metrics']);
        $metrics = $res->json('data.public_metrics');
        if (! $res->successful() || ! is_array($metrics)) {
            return [];
        }

        return collect([
            'impression_count' => 'Impressions', 'like_count' => 'Likes',
            'retweet_count' => 'Retweets', 'reply_count' => 'Replies', 'bookmark_count' => 'Bookmarks',
        ])->filter(fn ($label, $key) => isset($metrics[$key]))
            ->map(fn ($label, $key) => ['label' => $label, 'percentageChange' => 0, 'data' => [['total' => (string) $metrics[$key], 'date' => $today]]])
            ->values()->all();
    }

    private function get(string $url, array $query): Response
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10)->get($url, $query);
    }
}
