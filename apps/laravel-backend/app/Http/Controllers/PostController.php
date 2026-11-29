<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Social\DirectChannels;
use App\Social\MarkdownContent;
use App\Social\MarkdownPublisher;
use App\Social\PostPublication;
use App\Social\PublishSettings;
use App\Social\ScheduledPublishing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PostController
{
    public function __construct(private DirectChannels $directChannels) {}

    public function validatePost(Request $request): JsonResponse
    {
        [$channel, , $content, $images, , $settings, $publisher] = $this->input($request);
        $settingsError = $publisher?->publishSettingsError($settings);

        return response()->json([[
            'id' => $channel->id, 'name' => $channel->handle, 'identifier' => $channel->provider,
            'valid' => $settingsError === null, 'settingsError' => $settingsError ?? '',
            'errors' => $this->attachmentError($channel, count($images)) ?? true,
            'emptyContent' => $content === '' && $images === [],
            'tooLong' => $channel->exceedsPostLimit($content, $images !== []),
        ]]);
    }

    public function save(Request $request, PostPublication $publication, ScheduledPublishing $scheduler): JsonResponse
    {
        [$channel, $key, $content, $images, $idempotent, $settings, $publisher] = $this->input($request);
        $data = $request->validate([
            'type' => ['required', 'in:draft,update,now,schedule'],
            'date' => ['nullable', 'date'],
            'posts.0.date' => ['nullable', 'date'],
            'inter' => ['nullable', 'numeric', 'size:0'],
        ], ['inter.size' => 'This pilot supports one-time posts.']);
        $publishNow = $data['type'] === 'now';
        abort_if($content === '' && $images === [], 422, 'Add text or an image before saving.');
        $requestedDate = data_get($data, 'posts.0.date') ?? $data['date'] ?? null;
        $date = $requestedDate !== null ? Carbon::parse($requestedDate, 'UTC')->utc() : null;

        [$post, $retry] = DB::transaction(function () use ($request, $channel, $key, $content, $images, $data, $publishNow, $date, $publication, $scheduler, $idempotent, $settings, $publisher): array {
            $connected = SocialConnection::query()->lockForUpdate()->findOrFail($channel->id);
            abort_unless($connected->canPublish(), 409, 'Reconnect the social account.');

            $post = $this->posts($request)->where('group_key', $key)->lockForUpdate()->first();
            abort_if($post && $post->social_connection_id !== $channel->id, 409, 'This draft belongs to a different channel.');
            if ($idempotent && $post) {
                return [$post, null];
            }
            if ($post?->publicationComplete() && $publishNow) {
                return [$post, false];
            }

            $scheduled = $data['type'] === 'schedule' || ($data['type'] === 'update' && $post?->state === 'QUEUE');
            $attachmentError = $this->attachmentError($channel, count($images));
            abort_if(($publishNow || $scheduled) && $attachmentError !== null, 422, $attachmentError ?? '');
            abort_if(($publishNow || $scheduled) && $channel->exceedsPostLimit($content, $images !== []), 422, $channel->limitMessage($images !== []));
            if ($post?->record_key !== null) {
                abort_unless($publishNow, 409, 'This post has a publication attempt. Retry the saved post to reconcile it.');
                abort_if($post->state === 'QUEUE', 409, 'A scheduled retry is already queued for this post.');
                abort_if($post->state === 'PUBLISHING' && $post->publish_started_at?->gt(now()->subMinutes(2)), 409, 'This post is already being published.');
                abort_if(ScheduledPublishJob::query()->whereKey($post->id)->where('status', ScheduledPublishJob::RUNNING)->exists(), 409, 'The scheduler is recovering this post.');
            } else {
                $settingsError = $publisher?->publishSettingsError($settings);
                abort_if(($publishNow || $scheduled) && $settingsError !== null, 422, $settingsError ?? '');
                $post ??= new Post([
                    'organization_id' => $channel->organization_id,
                    'social_connection_id' => $channel->id,
                    'group_key' => $key,
                ]);
                $publishDate = $publishNow ? now() : ($date ?? $post->publish_date);
                if ($scheduled) {
                    $this->requireFuture($publishDate);
                }
                $post->fill([
                    'content' => $content, 'publish_date' => $publishDate ?? now(),
                    'state' => $scheduled ? 'QUEUE' : 'DRAFT', 'provider_settings' => $publisher ? $settings : null,
                ])->save();
                $post->attachments()->sync($images);
            }

            if ($scheduled) {
                $scheduler->enqueue($post, $post->publish_date);
            } elseif ($post->record_key === null) {
                ScheduledPublishJob::query()->whereKey($post->id)->delete();
            }

            return [$post, $publishNow && $publication->reserve($post)];
        }, attempts: 3);

        if ($publishNow && $retry !== null && ! $post->publicationComplete()) {
            $claim = $this->posts($request)->whereKey($post->id)->where('state', 'PUBLISHING')
                ->where('publish_started_at', $post->getRawOriginal('publish_started_at'));
            $result = $publication->attempt($post, $retry);
            if (isset($result['receipt'])) {
                DB::transaction(function () use ($claim, $post, $publication, $result): void {
                    if ($claim->update($publication->published($result['receipt']))) {
                        ScheduledPublishJob::query()->whereKey($post->id)->where('status', ScheduledPublishJob::FAILED)
                            ->update(['status' => ScheduledPublishJob::PUBLISHED, 'last_error' => null]);
                    }
                }, attempts: 3);
            } else {
                $claim->update(['state' => 'ERROR', 'last_error' => $result['error']]);
                if (! $post->refresh()->publicationComplete()) {
                    return response()->json(['message' => $result['error'], 'id' => $post->id, 'group' => $post->group_key], 502);
                }
            }

            abort_unless($post->refresh()->publicationComplete(), 409, 'Another request is reconciling this post.');
        }

        return response()->json([[
            'id' => $post->id, 'group' => $post->group_key, 'state' => $post->state,
            'releaseId' => $post->release_id, 'releaseURL' => $post->release_url,
        ]]);
    }

    public function calendar(Request $request): JsonResponse
    {
        $dates = $request->validate(['startDate' => ['required', 'date'], 'endDate' => ['required', 'date', 'after_or_equal:startDate']]);
        $query = $this->posts($request)->with('connection')->whereBetween('publish_date', [
            Carbon::parse($dates['startDate'], 'UTC')->utc(), Carbon::parse($dates['endDate'], 'UTC')->utc(),
        ]);

        return response()->json(['posts' => $query->orderBy('publish_date')->get()->map(fn (Post $post) => $this->display($post))]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:0', 'max:100000'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'state' => ['sometimes', 'in:all,draft,published,scheduled,inbox_delivered'], 'integrations' => ['nullable', 'string', 'max:2048'],
        ]);
        $page = $data['page'] ?? 0;
        $limit = $data['limit'] ?? 20;
        $query = $this->posts($request)->with('connection');
        $state = $data['state'] ?? 'all';
        if ($state === 'scheduled') {
            $query->whereIn('state', ['QUEUE', 'PUBLISHING']);
        } elseif ($state !== 'all') {
            $query->where('state', strtoupper($state));
        }
        if (! empty($data['integrations'])) {
            $query->whereIn('social_connection_id', explode(',', $data['integrations']));
        }
        $total = $query->count();
        $items = $query->orderByDesc('publish_date')->orderByDesc('id')->offset($page * $limit)->limit($limit)->get();

        return response()->json([
            'posts' => $items->map(fn (Post $post) => $this->display($post)),
            'total' => $total, 'page' => $page, 'limit' => $limit, 'hasMore' => ($page + 1) * $limit < $total,
        ]);
    }

    public function group(Request $request, string $group): JsonResponse
    {
        return $this->editor($request, $this->posts($request)->where('group_key', $group)->firstOrFail());
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->editor($request, $this->posts($request)->findOrFail($id));
    }

    public function statistics(Request $request, string $id): JsonResponse
    {
        $this->posts($request)->findOrFail($id);

        return response()->json(['clicks' => []]);
    }

    public function releaseUrl(Request $request, string $id): JsonResponse
    {
        $post = $this->posts($request)->findOrFail($id);

        return response()->json(['releaseURL' => $post->release_url ?? '', 'pending' => in_array($post->state, ['QUEUE', 'PUBLISHING'], true)]);
    }

    public function changeDate(Request $request, string $id, ScheduledPublishing $scheduler): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date'], 'action' => ['sometimes', 'in:update,schedule']]);
        $date = Carbon::parse($data['date'], 'UTC')->utc();

        $post = DB::transaction(function () use ($request, $id, $data, $date, $scheduler): Post {
            $post = $this->posts($request)->lockForUpdate()->findOrFail($id);
            $this->requireEditable($post);
            $schedule = $post->state === 'QUEUE' || ($data['action'] ?? 'update') === 'schedule';
            if ($schedule) {
                $this->requireFuture($date);
                abort_unless($post->connection->canPublish(), 409, 'Reconnect the social account.');
                $attachmentCount = $post->attachments()->count();
                $withImages = $attachmentCount > 0;
                $attachmentError = $this->attachmentError($post->connection, $attachmentCount);
                abort_if($attachmentError !== null, 422, $attachmentError ?? '');
                abort_if($post->connection->exceedsPostLimit($post->content, $withImages), 422, $post->connection->limitMessage($withImages));
                $settingsError = $this->publishSettings($post->connection)?->publishSettingsError($post->provider_settings ?? []);
                abort_if($settingsError !== null, 422, $settingsError ?? '');
                $scheduler->enqueue($post, $date);
            }
            $post->update(['publish_date' => $date, 'state' => $schedule ? 'QUEUE' : 'DRAFT']);

            return $post;
        }, attempts: 3);

        return response()->json(['id' => $post->id, 'state' => $post->state, 'publishDate' => $post->publish_date->toISOString()]);
    }

    public function deleteDraft(Request $request, string $group): JsonResponse
    {
        $id = DB::transaction(function () use ($request, $group): string {
            $post = $this->posts($request)->where('group_key', $group)->lockForUpdate()->firstOrFail();
            $this->requireEditable($post);
            $post->delete(); // The foreign key removes an unclaimed schedule in the same transaction.

            return $post->id;
        }, attempts: 3);

        return response()->json(['id' => $id]);
    }

    public function deleteById(Request $request, string $id): JsonResponse
    {
        $post = $this->posts($request)->findOrFail($id);

        return $this->deleteDraft($request, $post->group_key);
    }

    private function input(Request $request): array
    {
        $data = $request->validate([
            'posts' => ['required', 'array', 'size:1'],
            'posts.0.integration.id' => ['required', 'uuid'],
            'posts.0.group' => ['nullable', 'regex:/\A[a-zA-Z0-9-]{1,64}\z/'],
            'posts.0.value' => ['required', 'array', 'size:1'],
            'posts.0.value.0.content' => ['nullable', 'string', 'max:15000'],
            'posts.0.value.0.image' => ['sometimes', 'array', 'max:4'],
            'posts.0.value.0.image.*.id' => ['required', 'uuid', 'distinct'],
            'posts.0.value.0.image.*.alt' => ['nullable', 'string', 'max:1000'],
        ], [
            'posts.size' => 'Select one channel for this post.',
            'posts.0.value.size' => 'Publish a single post without replies.',
        ]);
        $group = $data['posts'][0];
        $value = $group['value'][0];
        $text = $value['content'] ?? '';
        $organization = $request->attributes->get('organization')->id;
        $channel = SocialConnection::query()->where('organization_id', $organization)
            ->where('disabled', false)->connected()->findOrFail($group['integration']['id']);
        $adapter = $this->directChannels->find($channel->provider);
        abort_if(($value['image'] ?? []) !== [] && $adapter?->supportsAttachments() === false, 422, 'This channel supports text posts. Remove the attachments to continue.');
        $publisher = $adapter instanceof PublishSettings ? $adapter : null;
        $settings = [];
        if ($publisher) {
            $settingsData = $request->validate(['posts.0.settings' => ['nullable', 'array']]);
            $settings = $publisher->settings(data_get($settingsData, 'posts.0.settings') ?? []);
        }
        if ($publisher instanceof MarkdownPublisher) {
            $content = $request->routeIs('public.*') ? trim($text) : MarkdownContent::fromHtml($text);
            abort_unless(($value['image'] ?? []) === [], 422, 'Use the image options in this channel’s settings or add a public image link in the body.');
        } else {
            $content = trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/(?:p|div|li)>/i', "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $images = [];
        foreach (($value['image'] ?? []) as $position => $image) {
            $images[$image['id']] = ['position' => $position, 'alt' => $image['alt'] ?? null];
        }
        if ($images !== []) {
            $media = Media::query()->where('organization_id', $organization)->whereKey(array_keys($images))->get(['id', 'mime_type']);
            if ($media->count() !== count($images)) {
                throw ValidationException::withMessages(['image' => 'Use media from this organization.']);
            }
            if ($adapter?->requiresVideo()) {
                abort_if($media->contains(fn (Media $file) => ! $file->isVideo()) || $media->count() > 1, 422, 'Attach one MP4 video to this '.$adapter->name().' post.');
            } else {
                abort_if($media->contains(fn (Media $file) => $file->isVideo()), 422, 'Choose JPEG or PNG images for this channel.');
            }
        }

        $groupKey = $group['group'] ?? null;
        $idempotent = $groupKey === null && $request->routeIs('public.posts.save') && $request->hasHeader('Idempotency-Key');
        if ($idempotent) {
            $key = (string) $request->header('Idempotency-Key');
            abort_unless(preg_match('/\A[a-zA-Z0-9_.:-]{1,128}\z/', $key), 422, 'Invalid Idempotency-Key.');
            $groupKey = hash('sha256', $key);
        }

        return [$channel, $groupKey ?? (string) Str::uuid(), $content, $images, $idempotent, $settings, $publisher];
    }

    private function publishSettings(SocialConnection $channel): ?PublishSettings
    {
        $provider = $this->directChannels->find($channel->provider);

        return $provider instanceof PublishSettings ? $provider : null;
    }

    private function attachmentError(SocialConnection $channel, int $count): ?string
    {
        return $this->directChannels->find($channel->provider)?->attachmentError($count);
    }

    private function requireFuture(?Carbon $date): void
    {
        abort_unless($date?->isFuture(), 422, 'Choose a future date for scheduled publishing.');
    }

    private function requireEditable(Post $post): void
    {
        abort_unless($post->record_key === null && in_array($post->state, ['DRAFT', 'QUEUE'], true), 409, 'This post has already entered publishing.');
    }

    private function posts(Request $request): Builder
    {
        return Post::query()->where('organization_id', $request->attributes->get('organization')->id);
    }

    private function display(Post $post): array
    {
        $lines = explode("\n", $post->content);
        $content = count($lines) === 1
            ? e($post->content)
            : implode('', array_map(static fn (string $line) => '<p>'.e($line).'</p>', $lines));
        if ($this->publishSettings($post->connection) instanceof MarkdownPublisher) {
            $content = MarkdownContent::toHtml($post->content);
        }

        return [
            'id' => $post->id, 'group' => $post->group_key, 'content' => $content,
            'publishDate' => $post->publish_date->toISOString(), 'actualDate' => $post->published_at?->toISOString(),
            'state' => $post->state === 'PUBLISHING' ? 'QUEUE' : $post->state,
            'releaseId' => $post->release_id, 'releaseURL' => $post->release_url, 'tags' => [],
            'error' => $post->last_error,
            'integration' => [
                'id' => $post->social_connection_id, 'providerIdentifier' => $post->connection->provider,
                'name' => $post->connection->handle, 'picture' => '/no-picture.jpg',
            ],
        ];
    }

    private function editor(Request $request, Post $post): JsonResponse
    {
        $post->load('connection', 'attachments');
        $entry = $this->display($post) + ['delay' => 0, 'image' => $post->attachments->map(function (Media $media) use ($request): array {
            return array_replace($media->forEditor($request), ['alt' => $media->pivot->alt ?? $media->alt]);
        })];

        $settings = $post->provider_settings ?? [];
        foreach ($settings as $key => $value) {
            if (is_array($value)) {
                $settings[$key] = $post->connection->provider === 'youtube' && $key === 'tags'
                    ? array_map(static fn (string $tag) => ['label' => $tag, 'value' => $tag], $value)
                    : implode(', ', $value);
            }
        }

        return response()->json([
            'group' => $post->group_key, 'posts' => [$entry], 'siblings' => [],
            'integration' => $post->social_connection_id, 'integrationPicture' => '/no-picture.jpg', 'settings' => (object) $settings,
        ]);
    }

}
