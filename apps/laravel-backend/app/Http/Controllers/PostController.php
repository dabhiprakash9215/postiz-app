<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Models\Tag;
use App\Orchestration\Workflows;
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
    private const MEDIA_NOT_READY = 'Wait until the attached media finishes processing, or replace media that failed processing, before publishing.';

    // The root and its comments. Deletes walk the chain from its end, so the
    // self-referencing foreign key never cascades deeper than MySQL allows.
    private const MAX_VALUES = 20;

    public function __construct(private DirectChannels $directChannels, private PostPublication $publication) {}

    public function validatePost(Request $request): JsonResponse
    {
        $entries = $this->inputs($request);

        return response()->json(array_map(function (array $item): array {
            [$channel, , $content, $images, , $settings, $publisher, $comments] = $item;
            $settingsError = $publisher?->publishSettingsError($settings);

            return [
                'id' => $channel->id, 'name' => $channel->handle, 'identifier' => $channel->provider,
                'valid' => $settingsError === null, 'settingsError' => $settingsError ?? '',
                'errors' => $this->attachmentError($channel, count($images)) ?? true,
                'emptyContent' => $content === '' && $images === [],
                'tooLong' => $channel->exceedsPostLimit($content, $images !== [])
                    || collect($comments)->contains(fn (array $comment) => $channel->exceedsPostLimit($comment['content'], $comment['images'] !== [])),
            ];
        }, $entries));
    }

    public function save(Request $request, PostPublication $publication, ScheduledPublishing $scheduler): JsonResponse
    {
        $entries = $this->inputs($request);
        $data = $request->validate([
            'type' => ['required', 'in:draft,update,now,schedule'],
            'date' => ['nullable', 'date'],
            'posts.*.date' => ['nullable', 'date'],
            'inter' => ['nullable', 'integer', 'min:0', 'max:365'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*.value' => ['required_with:tags', 'uuid'],
        ]);
        $publishNow = $data['type'] === 'now';
        foreach ($entries as $item) {
            abort_if($item[2] === '' && $item[3] === [], 422, 'Add text or an image before saving.');
        }

        $tagIds = [];
        if (! empty($data['tags'])) {
            $requestedTagIds = array_values(array_unique(array_column($data['tags'], 'value')));
            $tagIds = Tag::query()->where('organization_id', $request->attributes->get('organization')->id)
                ->whereKey($requestedTagIds)->pluck('id')->all();
            abort_unless(count($tagIds) === count($requestedTagIds), 422, 'Use tags from this organization.');
        }

        $single = count($entries) === 1;
        $batchId = $single ? null : (string) Str::uuid();
        $saved = DB::transaction(function () use ($request, $entries, $data, $publishNow, $publication, $scheduler, $batchId, $tagIds): array {
            $organization = $request->attributes->get('organization')->id;
            $results = [];
            $sharedBatch = $batchId;
            if ($sharedBatch !== null) {
                $keys = array_column($entries, 1);
                $existingBatch = Post::query()->where('organization_id', $organization)->whereNull('parent_post_id')
                    ->whereIn('group_key', $keys)->whereNotNull('batch_id')->value('batch_id');
                $sharedBatch = $existingBatch ?? $sharedBatch;
            }

            foreach ($entries as $index => $item) {
                [$channel, $key, $content, $images, $idempotent, $settings, $publisher, $comments, $plugSettings] = $item;
                $requestedDate = data_get($data, "posts.$index.date") ?? $data['date'] ?? null;
                $date = $requestedDate !== null ? Carbon::parse($requestedDate, 'UTC')->utc() : null;

                $connected = SocialConnection::query()->lockForUpdate()->findOrFail($channel->id);
                abort_unless($connected->canPublish() && ! $connected->refresh_needed, 409, 'Reconnect the social account.');

                $post = $this->posts($request)->where('group_key', $key)->lockForUpdate()->first();
                abort_if($post && $post->social_connection_id !== $channel->id, 409, 'This draft belongs to a different channel.');
                if ($idempotent && $post) {
                    $results[] = [$post, null];

                    continue;
                }
                if ($post?->publicationComplete() && $publishNow) {
                    $results[] = [$post, false];

                    continue;
                }

                $scheduled = $data['type'] === 'schedule' || ($data['type'] === 'update' && $post?->state === 'QUEUE');
                $attachmentError = $this->attachmentError($channel, count($images));
                abort_if(($publishNow || $scheduled) && $attachmentError !== null, 422, $attachmentError ?? '');
                abort_if(($publishNow || $scheduled) && $channel->exceedsPostLimit($content, $images !== []), 422, $channel->limitMessage($images !== []));
                $mediaIds = array_merge(array_keys($images), ...array_map(fn (array $comment) => array_keys($comment['images']), $comments));
                abort_if(($publishNow || $scheduled) && $this->mediaNotReady($channel->organization_id, $mediaIds), 422, self::MEDIA_NOT_READY);
                foreach ($comments as $comment) {
                    $withImages = $comment['images'] !== [];
                    abort_if(($publishNow || $scheduled) && $channel->exceedsPostLimit($comment['content'], $withImages), 422, $channel->limitMessage($withImages));
                }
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
                    // The author owns the post's Google Calendar / Sheets sync. A post
                    // without one (public API, clipping draft) is claimed by the first
                    // member who saves it from the dashboard.
                    $post->created_by_user_id ??= $request->user()?->id;
                    $publishDate = $publishNow ? now() : ($date ?? $post->publish_date);
                    if ($scheduled) {
                        $this->requireFuture($publishDate);
                    }
                    $post->fill([
                        'batch_id' => $post->batch_id ?? $sharedBatch,
                        'content' => $content, 'publish_date' => $publishDate ?? now(),
                        'state' => $scheduled ? 'QUEUE' : 'DRAFT',
                        'provider_settings' => $publisher || $plugSettings !== [] ? $settings + $plugSettings : null,
                        'interval_in_days' => ($data['inter'] ?? 0) ?: null,
                    ])->save();
                    $post->attachments()->sync($images);
                    if (array_key_exists('tags', $data)) {
                        $post->tags()->sync($tagIds);
                    }
                    $this->saveComments($post, $comments);
                }

                if ($scheduled) {
                    $scheduler->enqueue($post, $post->publish_date);
                } elseif ($post->record_key === null && ScheduledPublishJob::query()->whereKey($post->id)->delete() > 0) {
                    // A scheduled post went back to draft.
                    Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $post->organization_id, 'user_id' => $post->created_by_user_id]);
                }

                $results[] = [$post, $publishNow && $publication->reserve($post)];
            }

            return $results;
        }, attempts: 3);

        $responses = [];
        $firstFailure = null;
        foreach ($saved as [$post, $retry]) {
            if ($publishNow && $retry !== null && ! $post->publicationComplete()) {
                $claim = $this->posts($request)->whereKey($post->id)->where('state', 'PUBLISHING')
                    ->where('publish_started_at', $post->getRawOriginal('publish_started_at'));
                $result = $publication->attempt($post, $retry);
                if (isset($result['receipt'])) {
                    DB::transaction(function () use ($claim, $post, $publication, $scheduler, $result): void {
                        if ($claim->update($publication->published($result['receipt']))) {
                            ScheduledPublishJob::query()->whereKey($post->id)->where('status', ScheduledPublishJob::FAILED)
                                ->update(['status' => ScheduledPublishJob::PUBLISHED, 'last_error' => null]);
                            // Queues the first comment, or completes the publication.
                            $scheduler->advance($post->refresh());
                        }
                    }, attempts: 3);
                } elseif ($result['pending'] ?? false) {
                    // The provider is processing the post: the scheduler checks it
                    // again instead of this request publishing it again.
                    DB::transaction(function () use ($claim, $post, $scheduler, $result): void {
                        if ($claim->update(['state' => 'QUEUE', 'last_error' => $result['error']])) {
                            $scheduler->enqueue($post, now()->addMinute());
                            ScheduledPublishJob::query()->whereKey($post->id)->update(['pending_checks' => 1]);
                        }
                    }, attempts: 3);
                } elseif ($result['retryable'] ?? false) {
                    // NestJS retries a publish-now inside its workflow: the scheduler
                    // takes over with its backoff, and this attempt counts as the first.
                    DB::transaction(function () use ($claim, $post, $scheduler, $result): void {
                        if ($claim->update(['state' => 'QUEUE', 'last_error' => $result['error']])) {
                            $scheduler->enqueue($post, now()->addSeconds(max(60, $result['retryAfter'] ?? 0)));
                            ScheduledPublishJob::query()->whereKey($post->id)->update(['attempts' => 1]);
                        }
                    }, attempts: 3);
                } else {
                    DB::transaction(function () use ($claim, $post, $result): void {
                        if ($claim->update(['state' => 'ERROR', 'last_error' => $result['error']])) {
                            Workflows::emit(Workflows::POST_FAILED, ['post_id' => $post->id, 'organization_id' => $post->organization_id]);
                        }
                    }, attempts: 3);
                    if (! $post->refresh()->publicationComplete()) {
                        if ($single) {
                            return response()->json(['message' => $result['error'], 'id' => $post->id, 'group' => $post->group_key], 502);
                        }
                        $firstFailure ??= $result['error'];
                    }
                }

                abort_unless(
                    $post->refresh()->publicationComplete() || ($result['pending'] ?? false) || ($result['retryable'] ?? false) || (! $single && $post->state === 'ERROR'),
                    409,
                    'Another request is reconciling this post.'
                );
            }

            $responses[] = [
                'id' => $post->id, 'group' => $post->group_key, 'state' => $post->state,
                'releaseId' => $post->release_id, 'releaseURL' => $post->release_url,
            ] + ($post->state === 'ERROR' && $post->last_error ? ['error' => $post->last_error] : []);
        }

        if ($firstFailure !== null && collect($responses)->every(fn (array $item) => $item['state'] === 'ERROR')) {
            return response()->json(['message' => $firstFailure, 'posts' => $responses], 502);
        }

        return response()->json($responses);
    }

    public function calendar(Request $request): JsonResponse
    {
        $dates = $request->validate(['startDate' => ['required', 'date'], 'endDate' => ['required', 'date', 'after_or_equal:startDate']]);
        $query = $this->posts($request)->with(['connection', 'tags'])->whereBetween('publish_date', [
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
        $query = $this->posts($request)->with(['connection', 'tags']);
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
                $mediaIds = DB::table('post_media')->whereIn('post_id', [$post->id, ...$post->comments()->pluck('id')])->pluck('media_id')->all();
                abort_if($this->mediaNotReady($post->organization_id, $mediaIds), 422, self::MEDIA_NOT_READY);
                $settingsError = $this->publishSettings($post->connection)?->publishSettingsError($post->provider_settings ?? []);
                abort_if($settingsError !== null, 422, $settingsError ?? '');
                $scheduler->enqueue($post, $date);
            }
            $post->update(['publish_date' => $date, 'state' => $schedule ? 'QUEUE' : 'DRAFT']);
            $post->comments(lock: true)->each->update(['publish_date' => $date, 'state' => $post->state]);

            return $post;
        }, attempts: 3);

        return response()->json(['id' => $post->id, 'state' => $post->state, 'publishDate' => $post->publish_date->toISOString()]);
    }

    public function deleteDraft(Request $request, string $group): JsonResponse
    {
        $id = DB::transaction(function () use ($request, $group): string {
            $post = $this->posts($request)->where('group_key', $group)->lockForUpdate()->firstOrFail();
            $this->requireEditable($post);
            // The foreign keys remove unclaimed schedules in the same transaction.
            $post->comments(lock: true)->reverse()->each->delete();
            $post->delete();
            if ($post->state !== 'DRAFT') {
                Workflows::emit(Workflows::POST_CHANGED, ['post_id' => $post->id, 'organization_id' => $post->organization_id, 'user_id' => $post->created_by_user_id]);
            }

            return $post->id;
        }, attempts: 3);

        return response()->json(['id' => $id]);
    }

    public function deleteById(Request $request, string $id): JsonResponse
    {
        $post = $this->posts($request)->findOrFail($id);

        return $this->deleteDraft($request, $post->group_key);
    }

    /** @return list<array> */
    private function inputs(Request $request): array
    {
        $data = $request->validate([
            'posts' => ['required', 'array', 'min:1', 'max:50'],
            'posts.*.integration.id' => ['required', 'uuid'],
            'posts.*.group' => ['nullable', 'regex:/\A[a-zA-Z0-9-]{1,64}\z/'],
            'posts.*.value' => ['required', 'array', 'min:1', 'max:'.self::MAX_VALUES],
            'posts.*.value.*.content' => ['nullable', 'string', 'max:15000'],
            'posts.*.value.*.delay' => ['nullable', 'integer', 'min:0', 'max:525600'],
            'posts.*.value.*.image' => ['sometimes', 'array', 'max:4'],
            'posts.*.value.*.image.*.id' => ['required', 'uuid'],
            'posts.*.value.*.image.*.alt' => ['nullable', 'string', 'max:1000'],
            'posts.*.settings' => ['nullable', 'array'],
        ], [
            'posts.min' => 'Select at least one channel for this post.',
            'posts.*.value.max' => 'A post can have up to '.(self::MAX_VALUES - 1).' comments.',
        ]);

        $channelIds = array_map(fn (array $item) => $item['integration']['id'], $data['posts']);
        abort_if(count($channelIds) !== count(array_unique($channelIds)), 422, 'Select each channel once per post.');

        $organization = $request->attributes->get('organization')->id;
        $channels = SocialConnection::query()->where('organization_id', $organization)
            ->where('disabled', false)->connected()->whereKey($channelIds)->get()->keyBy('id');

        $entries = [];
        foreach ($data['posts'] as $index => $group) {
            $channel = $channels->get($group['integration']['id']);
            abort_unless($channel, 404);

            $value = $group['value'][0];
            $text = $value['content'] ?? '';
            $adapter = $this->directChannels->find($channel->provider);
            foreach ($group['value'] as $entry) {
                $ids = array_column($entry['image'] ?? [], 'id');
                abort_if(count($ids) !== count(array_unique($ids)), 422, 'Attach each image once per post or comment.');
            }
            abort_if(($value['image'] ?? []) !== [] && $adapter?->supportsAttachments() === false, 422, 'This channel supports text posts. Remove the attachments to continue.');
            $comments = $this->comments($channel, array_slice($group['value'], 1), $organization);
            $publisher = $adapter instanceof PublishSettings ? $adapter : null;
            $rawSettings = $group['settings'] ?? [];
            $settings = $publisher ? $publisher->settings($rawSettings) : [];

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
                $groupKey = hash('sha256', $index === 0 ? $key : $key.':'.$index);
            }

            $entries[] = [$channel, $groupKey ?? (string) Str::uuid(), $content, $images, $idempotent, $settings, $publisher, $comments, $this->plugSettings($rawSettings)];
        }

        return $entries;
    }

    /**
     * The `plug--{name}--{field}` settings of the composer. They are kept for
     * every channel because internal plugs (another channel acting on this
     * post after it publishes) read them from the post settings.
     */
    private function plugSettings(array $raw): array
    {
        $plugs = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'plug--')) {
                continue;
            }
            abort_unless(preg_match('/\Aplug--[A-Za-z0-9_]+(?:-[A-Za-z0-9_]+)*--[A-Za-z0-9_]+(?:-[A-Za-z0-9_]+)*\z/', $key) === 1
                && strlen($key) <= 128 && count($plugs) < 50, 422, 'Invalid plug settings.');
            if (str_ends_with($key, '--integrations')) {
                // The composer sends whole channel objects; only their ids are kept.
                abort_unless(is_array($value) && count($value) <= 50, 422, 'Invalid plug settings.');
                $plugs[$key] = array_values(array_map(function (mixed $channel): array {
                    $id = is_array($channel) ? ($channel['id'] ?? null) : $channel;
                    abort_unless(is_string($id) && Str::isUuid($id), 422, 'Invalid plug settings.');

                    return ['id' => $id];
                }, $value));

                continue;
            }
            abort_unless((is_scalar($value) || $value === null) && mb_strlen((string) $value, 'UTF-8') <= 1000, 422, 'Invalid plug settings.');
            $plugs[$key] = $value;
        }

        return $plugs;
    }

    /** Media still being processed, or whose processing failed, cannot be published. */
    private function mediaNotReady(string $organization, array $ids): bool
    {
        return $ids !== [] && Media::query()->where('organization_id', $organization)->whereKey($ids)->where('status', '!=', 'ready')->exists();
    }

    /**
     * The follow-up values of the composer (thread replies and comments).
     * NestJS publishes only the first value on channels without comment();
     * here the user is told before anything is saved.
     */
    private function comments(SocialConnection $channel, array $values, string $organization): array
    {
        if ($values === []) {
            return [];
        }
        $commenter = $this->publication->comments($channel->provider);
        abort_unless($commenter, 422, 'This channel publishes a single post. Remove the comments to continue.');

        $comments = [];
        foreach ($values as $value) {
            $content = trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/(?:p|div|li)>/i', "\n", $value['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $images = [];
            foreach (($value['image'] ?? []) as $position => $image) {
                $images[$image['id']] = ['position' => $position, 'alt' => $image['alt'] ?? null];
            }
            $limit = $commenter->commentAttachmentLimit();
            abort_if($content === '' && $images === [], 422, 'Add text or an image to each comment.');
            abort_if(count($images) > $limit, 422, $limit === 0
                ? 'Comments on this channel are text only. Remove the attachments to continue.'
                : 'Attach up to '.$limit.' images to each comment.');
            if ($images !== []) {
                $media = Media::query()->where('organization_id', $organization)->whereKey(array_keys($images))->get(['id', 'mime_type']);
                if ($media->count() !== count($images)) {
                    throw ValidationException::withMessages(['image' => 'Use media from this organization.']);
                }
                abort_if($media->contains(fn (Media $file) => $file->isVideo()), 422, 'Choose JPEG or PNG images for comments.');
            }
            $comments[] = ['content' => $content, 'images' => $images, 'delay' => (int) ($value['delay'] ?? 0)];
        }

        return $comments;
    }

    /** Saves the comments as a chain after the root, reusing the existing rows in order. */
    private function saveComments(Post $root, array $comments): void
    {
        $existing = $root->comments(lock: true);
        $parent = $root;
        foreach ($comments as $index => $value) {
            $comment = $existing->get($index) ?? new Post([
                'organization_id' => $root->organization_id, 'social_connection_id' => $root->social_connection_id,
                'group_key' => (string) Str::uuid(),
            ]);
            $comment->fill([
                'parent_post_id' => $parent->id, 'content' => $value['content'], 'delay' => $value['delay'],
                'publish_date' => $root->publish_date, 'state' => $root->state === 'QUEUE' ? 'QUEUE' : 'DRAFT',
                'provider_settings' => $root->provider_settings,
            ])->save();
            $comment->attachments()->sync($value['images']);
            $parent = $comment;
        }
        $existing->slice(count($comments))->reverse()->each->delete();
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

    /** Root posts of the organization; comments are reached through their root. */
    private function posts(Request $request): Builder
    {
        return Post::query()->where('organization_id', $request->attributes->get('organization')->id)->whereNull('parent_post_id');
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
            'releaseId' => $post->release_id, 'releaseURL' => $post->release_url,
            'tags' => $post->relationLoaded('tags')
                ? $post->tags->map(static fn (Tag $tag) => ['tag' => ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color]])->values()->all()
                : [],
            'error' => $post->last_error,
            'integration' => [
                'id' => $post->social_connection_id, 'providerIdentifier' => $post->connection->provider,
                'name' => $post->connection->handle, 'picture' => '/no-picture.jpg',
            ],
        ];
    }

    public function shouldShortlink(Request $request): JsonResponse
    {
        $domain = (string) config('postiz.shortlink_domain', 'empty');
        if ($domain === '' || $domain === 'empty') {
            return response()->json(['ask' => false]);
        }
        $data = $request->validate([
            'messages' => ['required', 'array', 'max:50'],
            'messages.*' => ['nullable', 'string', 'max:15000'],
        ]);
        $merged = implode(' ', array_filter($data['messages'], 'is_string'));
        if (! preg_match_all('/https?:\/\/(?:www\.)?[-a-zA-Z0-9@:%._+~#=]{1,256}\.[a-zA-Z0-9()]{1,6}\b(?:[-a-zA-Z0-9()@:%_+.~#?&\/=]*)/', $merged, $matches)) {
            return response()->json(['ask' => false]);
        }
        foreach ($matches[0] as $url) {
            if (! str_contains($url, $domain)) {
                return response()->json(['ask' => true]);
            }
        }

        return response()->json(['ask' => false]);
    }

    private function editor(Request $request, Post $post): JsonResponse
    {
        $siblings = [];
        if ($post->batch_id !== null) {
            $siblings = $this->posts($request)->where('batch_id', $post->batch_id)
                ->where('group_key', '!=', $post->group_key)
                ->where('social_connection_id', '!=', $post->social_connection_id)
                ->where(fn (Builder $query) => $post->interval_in_days === null
                    ? $query->whereNull('interval_in_days')
                    : $query->where('interval_in_days', $post->interval_in_days))
                ->orderBy('created_at')->get()->unique('social_connection_id')
                ->map(fn (Post $sibling) => $this->groupPayload($request, $sibling))
                ->values()->all();
        }

        return response()->json($this->groupPayload($request, $post) + ['siblings' => $siblings]);
    }

    private function groupPayload(Request $request, Post $post): array
    {
        $post->load(['connection', 'tags']);
        $entries = [];
        foreach ([$post, ...$post->comments()] as $value) {
            $value->setRelation('connection', $post->connection)->load('attachments');
            $entries[] = $this->display($value) + [
                'delay' => $value->delay, 'intervalInDays' => $post->interval_in_days,
                'image' => $value->attachments->map(function (Media $media) use ($request): array {
                    return array_replace($media->forEditor($request), ['alt' => $media->pivot->alt ?? $media->alt]);
                }),
            ];
        }

        $settings = $post->provider_settings ?? [];
        foreach ($settings as $key => $value) {
            if (is_array($value) && ! str_starts_with((string) $key, 'plug--')) {
                $settings[$key] = $post->connection->provider === 'youtube' && $key === 'tags'
                    ? array_map(static fn (string $tag) => ['label' => $tag, 'value' => $tag], $value)
                    : implode(', ', $value);
            }
        }

        return [
            'group' => $post->group_key, 'posts' => $entries,
            'integration' => $post->social_connection_id, 'integrationPicture' => '/no-picture.jpg', 'settings' => (object) $settings,
            'comments' => $post->reviewComments()->with('user:id,email,name')->get()->map(static fn (PostComment $comment) => [
                'id' => $comment->id,
                'content' => $comment->content,
                'resolved' => $comment->resolved,
                'parentCommentId' => $comment->parent_comment_id,
                'createdAt' => $comment->created_at?->toISOString(),
                'user' => ['id' => $comment->user?->id, 'email' => $comment->user?->email, 'name' => $comment->user?->name],
            ])->values()->all(),
        ];
    }

    public function findSlot(Request $request, ?string $id = null): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $connection = $id
            ? SocialConnection::query()->where('organization_id', $organization)->findOrFail($id)
            : null;
        $times = collect($connection?->posting_times ?? [])->pluck('time')->filter(static fn ($value) => is_numeric($value))->map('intval')->sort()->values();
        if ($times->isEmpty()) {
            $times = collect([540, 840, 1140]); // 09:00, 14:00, 19:00 UTC
        }

        $taken = Post::query()
            ->where('organization_id', $organization)
            ->when($connection, fn (Builder $query) => $query->where('social_connection_id', $connection->id))
            ->whereIn('state', ['QUEUE', 'PUBLISHING'])
            ->where('publish_date', '>=', now()->utc())
            ->pluck('publish_date')
            ->map(static fn ($dt) => Carbon::parse($dt, 'UTC')->format('Y-m-d H:i'))
            ->flip()
            ->all();

        $floor = now()->utc()->addMinutes(5);
        for ($day = 0; $day < 60; $day++) {
            $base = now()->utc()->startOfDay()->addDays($day);
            foreach ($times as $minutes) {
                $candidate = $base->copy()->addMinutes($minutes);
                if ($candidate->gt($floor) && ! isset($taken[$candidate->format('Y-m-d H:i')])) {
                    return response()->json(['date' => $candidate->toISOString()]);
                }
            }
        }

        return response()->json(['date' => $floor->startOfMinute()->toISOString()]);
    }

    public function separatePosts(Request $request): JsonResponse
    {
        $data = $request->validate([
            'content' => ['required', 'string', 'max:50000'],
            'len' => ['required', 'integer', 'min:10', 'max:15000'],
        ]);
        $words = preg_split('/\s+/u', trim($data['content'])) ?: [];
        $chunks = [];
        $current = '';
        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }
            $candidate = $current === '' ? $word : $current.' '.$word;
            if (mb_strlen($candidate) <= $data['len']) {
                $current = $candidate;
            } else {
                if ($current !== '') {
                    $chunks[] = $current;
                }
                $current = mb_strlen($word) > $data['len'] ? mb_substr($word, 0, $data['len']) : $word;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return response()->json(array_map(static fn (string $text) => ['content' => $text, 'image' => []], $chunks));
    }

    public function createComment(Request $request, string $id): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $post = Post::query()->where('organization_id', $organization)->findOrFail($id);
        $data = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
            'parentCommentId' => ['nullable', 'uuid'],
        ]);

        $comment = PostComment::query()->create([
            'post_id' => $post->id,
            'organization_id' => $organization,
            'user_id' => $request->user()->id,
            'parent_comment_id' => $data['parentCommentId'] ?? null,
            'content' => $data['content'],
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'id' => $comment->id,
            'postId' => $comment->post_id,
            'content' => $comment->content,
            'resolved' => $comment->resolved,
            'parentCommentId' => $comment->parent_comment_id,
            'createdAt' => $comment->created_at?->toISOString(),
        ], 201);
    }

    public function resolveComment(Request $request, string $commentId): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $comment = PostComment::query()->where('organization_id', $organization)->findOrFail($commentId);
        $data = $request->validate(['resolved' => ['required', 'boolean']]);
        $comment->update(['resolved' => $data['resolved']]);

        return response()->json(['id' => $comment->id, 'resolved' => $comment->resolved]);
    }

    public function missing(Request $request, string $id): JsonResponse
    {
        $post = $this->posts($request)->with('connection')->findOrFail($id);
        $missing = [];
        if (trim($post->content) === '' && $post->attachments()->count() === 0) {
            $missing[] = 'content_or_media';
        }
        if ($post->connection && ! $post->connection->canPublish()) {
            $missing[] = 'connection_credentials';
        }

        return response()->json(['id' => $post->id, 'missing' => $missing, 'releaseId' => $post->release_id]);
    }

    public function updateReleaseId(Request $request, string $id): JsonResponse
    {
        $post = Post::query()->where('organization_id', $request->attributes->get('organization')->id)->findOrFail($id);
        $data = $request->validate(['releaseId' => ['required', 'string', 'max:512']]);
        $post->update(['release_id' => $data['releaseId']]);

        return response()->json(['id' => $post->id, 'releaseId' => $post->release_id]);
    }

    public function old(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['nullable', 'date']]);
        $cutoff = ! empty($data['date']) ? Carbon::parse($data['date'], 'UTC')->utc() : now()->utc();
        $posts = $this->posts($request)
            ->with(['connection', 'tags'])
            ->where('state', 'PUBLISHED')
            ->where('publish_date', '<=', $cutoff)
            ->orderByDesc('publish_date')
            ->limit(50)
            ->get();

        return response()->json(['posts' => $posts->map(fn (Post $post) => $this->display($post))->values()->all()]);
    }

    public function debugExport(Request $request, string $group): JsonResponse
    {
        abort_unless((bool) $request->user()?->is_super_admin, 403, 'Forbidden');
        $organization = $request->attributes->get('organization')->id;
        $posts = Post::query()->where('organization_id', $organization)->where('group_key', $group)
            ->with(['connection', 'attachments', 'tags', 'reviewComments'])->orderBy('created_at')->get();
        abort_if($posts->isEmpty(), 404);
        $jobs = OrchestratorJob::query()->where('organization_id', $organization)
            ->whereIn('id', $posts->pluck('id')->all())->get();

        return response()->json([
            'group' => $group,
            'posts' => $posts->map(static fn (Post $p) => [
                'id' => $p->id, 'state' => $p->state, 'publishDate' => $p->publish_date?->toISOString(),
                'publishedAt' => $p->published_at?->toISOString(), 'lastError' => $p->last_error,
                'releaseId' => $p->release_id, 'releaseURL' => $p->release_url,
                'provider' => $p->connection?->provider, 'accountId' => $p->connection?->account_id,
                'attachmentsCount' => $p->attachments->count(), 'commentsCount' => $p->reviewComments->count(),
            ])->values()->all(),
            'jobs' => $jobs,
        ]);
    }

}
