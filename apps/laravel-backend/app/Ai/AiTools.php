<?php

namespace App\Ai;

use App\Models\AiActionLog;
use App\Models\AiPostGeneration;
use App\Models\Notification;
use App\Models\Post;
use App\Models\ScheduledPublishJob;
use App\Models\SocialConnection;
use App\Models\User;
use App\Social\DirectChannels;
use App\Social\PublishSettings;
use App\Social\ScheduledPublishing;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The website functions the AI agent may call (Gemini function calling).
 *
 * Each tool declares its schema, validation rules and whether it writes.
 * Everything runs as the signed-in user inside their current organization,
 * through the same checks as the dashboard. Read tools run at once; write
 * tools only record a pending action, which runs after the user confirms it
 * (bound to the user, tool and exact arguments, single use, expiring).
 */
class AiTools
{
    public function __construct(
        private ScheduledPublishing $scheduler,
        private DirectChannels $directChannels,
        private AiScheduledPosts $aiPosts,
    ) {}

    /** @return array<string, array{description: string, parameters: array, rules: array, write: bool, summary?: callable}> */
    public function definitions(): array
    {
        $channel = ['type' => 'STRING', 'description' => 'Channel id from list_channels'];
        $date = ['type' => 'STRING', 'description' => 'ISO 8601 date and time with timezone offset, e.g. 2026-12-01T09:30:00+05:30'];

        return [
            'list_channels' => [
                'description' => 'List the social media channels (accounts) connected to the current organization.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
                'rules' => [], 'write' => false,
            ],
            'list_posts' => [
                'description' => 'List posts of the organization in a date range (defaults: from now, next 30 days), newest first when looking back.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'from' => $date + ['description' => 'Range start (ISO 8601)'],
                    'to' => $date + ['description' => 'Range end (ISO 8601)'],
                    'state' => ['type' => 'STRING', 'enum' => ['DRAFT', 'QUEUE', 'PUBLISHED', 'ERROR'], 'description' => 'Only posts in this state'],
                    'limit' => ['type' => 'INTEGER', 'description' => '1 to 50, default 20'],
                ]],
                'rules' => ['from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'state' => ['nullable', 'in:DRAFT,QUEUE,PUBLISHED,ERROR'], 'limit' => ['nullable', 'integer', 'min:1', 'max:50']],
                'write' => false,
            ],
            'get_post' => [
                'description' => 'Get one post of the organization with its full text, state and error.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['post_id' => ['type' => 'STRING']], 'required' => ['post_id']],
                'rules' => ['post_id' => ['required', 'uuid']], 'write' => false,
            ],
            'list_notifications' => [
                'description' => 'List the latest notifications of the organization (publishing results, errors).',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['limit' => ['type' => 'INTEGER', 'description' => '1 to 20, default 10']]],
                'rules' => ['limit' => ['nullable', 'integer', 'min:1', 'max:20']], 'write' => false,
            ],
            'list_ai_scheduled_posts' => [
                'description' => 'List the posts this user scheduled for AI writing, and whether the AI wrote them or the previous post was reused.',
                'parameters' => ['type' => 'OBJECT', 'properties' => (object) []],
                'rules' => [], 'write' => false,
            ],
            'create_draft_post' => [
                'description' => 'Save a text post as a draft on one channel. Requires the user to confirm.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['channel_id' => $channel, 'content' => ['type' => 'STRING']], 'required' => ['channel_id', 'content']],
                'rules' => ['channel_id' => ['required', 'uuid'], 'content' => ['required', 'string', 'max:15000']], 'write' => true,
            ],
            'schedule_post' => [
                'description' => 'Schedule a text post with the given content on one channel at a future time. Requires the user to confirm.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['channel_id' => $channel, 'content' => ['type' => 'STRING'], 'publish_at' => $date], 'required' => ['channel_id', 'content', 'publish_at']],
                'rules' => ['channel_id' => ['required', 'uuid'], 'content' => ['required', 'string', 'max:15000'], 'publish_at' => ['required', 'date']], 'write' => true,
            ],
            'schedule_ai_post' => [
                'description' => 'Schedule a post that the AI writes from a description shortly before it publishes, with this user\'s own Gemini connection. If the AI fails then, the previous post is reused and the user is notified. Requires the user to confirm.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['channel_id' => $channel, 'prompt' => ['type' => 'STRING', 'description' => 'What the post should be about'], 'publish_at' => $date], 'required' => ['channel_id', 'prompt', 'publish_at']],
                'rules' => ['channel_id' => ['required', 'uuid'], 'prompt' => ['required', 'string', 'max:4000'], 'publish_at' => ['required', 'date']], 'write' => true,
            ],
            'reschedule_post' => [
                'description' => 'Move a scheduled (not yet published) post to another future time. Requires the user to confirm.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['post_id' => ['type' => 'STRING'], 'publish_at' => $date], 'required' => ['post_id', 'publish_at']],
                'rules' => ['post_id' => ['required', 'uuid'], 'publish_at' => ['required', 'date']], 'write' => true,
            ],
        ];
    }

    /** Gemini functionDeclarations. */
    public function declarations(): array
    {
        return collect($this->definitions())->map(fn (array $tool, string $name) => array_filter([
            'name' => $name, 'description' => $tool['description'],
            'parameters' => $tool['parameters'] == ['type' => 'OBJECT', 'properties' => (object) []] ? null : $tool['parameters'],
        ]))->values()->all();
    }

    /**
     * Handles one function call of the model. Returns the functionResponse
     * payload and the audit log row.
     *
     * @return array{response: array, log: AiActionLog}
     */
    public function call(User $user, string $organizationId, ?string $conversationId, string $name, mixed $arguments): array
    {
        $arguments = is_array($arguments) ? $arguments : [];
        $tool = $this->definitions()[$name] ?? null;
        $log = new AiActionLog([
            'user_id' => $user->id, 'organization_id' => $organizationId, 'conversation_id' => $conversationId, 'tool' => Str::limit($name, 64, ''),
            'arguments' => $arguments, 'arguments_hash' => self::hash($name, $arguments), 'requires_confirmation' => (bool) ($tool['write'] ?? false),
        ]);
        if (! $tool) {
            $log->fill(['status' => AiActionLog::REJECTED, 'error' => 'Unknown tool'])->save();

            return ['response' => ['error' => "Unknown function $name."], 'log' => $log];
        }
        $validator = Validator::make($arguments, $tool['rules']);
        if ($validator->fails()) {
            $log->fill(['status' => AiActionLog::REJECTED, 'error' => Str::limit($validator->errors()->first(), 490)])->save();

            return ['response' => ['error' => 'Invalid arguments: '.$validator->errors()->first()], 'log' => $log];
        }
        $arguments = $validator->validated();
        $log->arguments = $arguments;
        $log->arguments_hash = self::hash($name, $arguments);

        if ($tool['write']) {
            // Checked now so the user is not asked to confirm something that cannot run.
            try {
                $preview = $this->preview($name, $arguments, $organizationId);
            } catch (HttpException|ValidationException|ModelNotFoundException|GeminiError $exception) {
                $log->fill(['status' => AiActionLog::REJECTED, 'error' => Str::limit(self::message($exception), 490)])->save();

                return ['response' => ['error' => self::message($exception)], 'log' => $log];
            }
            $log->fill([
                'status' => AiActionLog::PENDING, 'result' => ['preview' => $preview],
                'expires_at' => now()->addMinutes(max(1, (int) config('ai.confirmation_ttl_minutes', 15))),
            ])->save();

            return ['response' => [
                'status' => 'waiting_for_user_confirmation', 'action_id' => $log->id, 'preview' => $preview,
                'note' => 'Nothing was changed yet. Ask the user to press Confirm or Cancel on the card shown in the chat.',
            ], 'log' => $log];
        }

        try {
            $result = $this->run($name, $arguments, $user, $organizationId);
            $log->fill(['status' => AiActionLog::EXECUTED, 'executed_at' => now(), 'result' => ['count' => is_array($result) ? count($result) : 1]])->save();

            return ['response' => ['data' => $result], 'log' => $log];
        } catch (HttpException|ValidationException|ModelNotFoundException|GeminiError $exception) {
            $log->fill(['status' => AiActionLog::FAILED, 'error' => Str::limit(self::message($exception), 490)])->save();

            return ['response' => ['error' => self::message($exception)], 'log' => $log];
        }
    }

    /**
     * Runs a pending write action once, after the user confirmed it. The
     * compare-and-set on the status makes double clicks and replays no-ops.
     */
    public function confirm(User $user, string $organizationId, string $actionId): AiActionLog
    {
        $claimed = AiActionLog::query()->whereKey($actionId)->where('user_id', $user->id)->where('organization_id', $organizationId)
            ->where('status', AiActionLog::PENDING)->where('expires_at', '>', now())
            ->update(['status' => AiActionLog::EXECUTING, 'confirmed_at' => now()]);
        $log = AiActionLog::query()->where('user_id', $user->id)->where('organization_id', $organizationId)->findOrFail($actionId);
        if ($claimed !== 1) {
            if ($log->status === AiActionLog::PENDING) {
                $log->update(['status' => AiActionLog::EXPIRED]);
            }
            abort(409, $log->status === AiActionLog::EXPIRED ? 'This action expired. Ask the agent again.' : 'This action was already handled.');
        }
        $tool = $this->definitions()[$log->tool] ?? null;
        $arguments = (array) $log->arguments;
        if (! $tool || ! $tool['write'] || ! hash_equals($log->arguments_hash, self::hash($log->tool, $arguments))) {
            $log->update(['status' => AiActionLog::FAILED, 'error' => 'The action no longer matches what was confirmed.']);
            abort(409, 'The action no longer matches what was confirmed.');
        }
        try {
            $result = $this->run($log->tool, $arguments, $user, $organizationId);
            $log->update(['status' => AiActionLog::SUCCEEDED, 'executed_at' => now(), 'result' => ['preview' => $log->result['preview'] ?? null, 'outcome' => $result]]);
        } catch (HttpException|ValidationException|ModelNotFoundException|GeminiError $exception) {
            $log->update(['status' => AiActionLog::FAILED, 'executed_at' => now(), 'error' => Str::limit(self::message($exception), 490)]);
        } catch (\Throwable $exception) {
            Log::error('AI agent action failed', ['action_id' => $log->id, 'tool' => $log->tool, 'error' => $exception->getMessage()]);
            $log->update(['status' => AiActionLog::FAILED, 'executed_at' => now(), 'error' => 'The action failed unexpectedly.']);
        }

        return $log->refresh();
    }

    public function cancel(User $user, string $organizationId, string $actionId): AiActionLog
    {
        $log = AiActionLog::query()->where('user_id', $user->id)->where('organization_id', $organizationId)->findOrFail($actionId);
        $cancelled = AiActionLog::query()->whereKey($log->id)->where('status', AiActionLog::PENDING)->update(['status' => AiActionLog::CANCELLED]);
        abort_unless($cancelled === 1, 409, 'This action was already handled.');

        return $log->refresh();
    }

    /** A human readable summary of a write action, after validating that it can run. */
    private function preview(string $name, array $arguments, string $organizationId): array
    {
        return match ($name) {
            'create_draft_post' => ['action' => 'Save draft', 'channel' => $this->channelLabel($this->channel($organizationId, $arguments['channel_id'])), 'content' => $arguments['content']],
            'schedule_post' => $this->schedulePreview($organizationId, $arguments),
            'schedule_ai_post' => [
                'action' => 'Schedule AI-written post', 'channel' => $this->channelLabel($this->channel($organizationId, $arguments['channel_id'], true)),
                'prompt' => $arguments['prompt'], 'publish_at' => $this->future($arguments['publish_at'])->toISOString(),
            ],
            'reschedule_post' => (function () use ($organizationId, $arguments): array {
                $post = $this->rootPosts($organizationId)->with('connection')->findOrFail($arguments['post_id']);
                abort_unless($post->state === 'QUEUE' && $post->record_key === null, 409, 'Only scheduled posts that have not started publishing can be moved.');

                return ['action' => 'Reschedule post', 'channel' => $this->channelLabel($post->connection), 'content' => Str::limit($post->content, 300),
                    'from' => $post->publish_date->toISOString(), 'publish_at' => $this->future($arguments['publish_at'])->toISOString()];
            })(),
        };
    }

    private function schedulePreview(string $organizationId, array $arguments): array
    {
        $channel = $this->channel($organizationId, $arguments['channel_id'], true);
        $this->checkText($channel, $arguments['content']);

        return ['action' => 'Schedule post', 'channel' => $this->channelLabel($channel), 'content' => $arguments['content'], 'publish_at' => $this->future($arguments['publish_at'])->toISOString()];
    }

    private function run(string $name, array $arguments, User $user, string $organizationId): array
    {
        return match ($name) {
            'list_channels' => SocialConnection::query()->where('organization_id', $organizationId)->orderBy('provider')->limit(100)->get()
                ->map(fn (SocialConnection $channel) => [
                    'id' => $channel->id, 'provider' => $channel->provider, 'name' => $channel->handle,
                    'disabled' => $channel->disabled, 'needs_reconnect' => (bool) $channel->refresh_needed,
                ])->all(),
            'list_posts' => $this->listPosts($organizationId, $arguments),
            'get_post' => $this->postData($this->rootPosts($organizationId)->with('connection')->findOrFail($arguments['post_id']), 5000),
            'list_notifications' => Notification::query()->where('organization_id', $organizationId)->orderByDesc('created_at')
                ->limit($arguments['limit'] ?? 10)->get()->map(fn (Notification $notification) => [
                    'content' => Str::limit($notification->content, 500), 'created_at' => $notification->created_at?->toISOString(),
                ])->all(),
            'list_ai_scheduled_posts' => AiPostGeneration::query()->where('user_id', $user->id)->where('organization_id', $organizationId)
                ->orderByDesc('created_at')->limit(20)->get()->map(fn (AiPostGeneration $generation) => $generation->toPublicArray())->all(),
            'create_draft_post' => $this->savePost($user, $organizationId, $arguments['channel_id'], $arguments['content'], null),
            'schedule_post' => $this->savePost($user, $organizationId, $arguments['channel_id'], $arguments['content'], $this->future($arguments['publish_at'])),
            'schedule_ai_post' => (function () use ($user, $organizationId, $arguments): array {
                $generation = $this->aiPosts->schedule($user, $organizationId, $arguments['channel_id'], $arguments['prompt'], $this->future($arguments['publish_at']));

                return ['post_id' => $generation->post_id, 'state' => 'QUEUE', 'publish_at' => $this->future($arguments['publish_at'])->toISOString()];
            })(),
            'reschedule_post' => $this->reschedule($organizationId, $arguments['post_id'], $this->future($arguments['publish_at'])),
        };
    }

    private function listPosts(string $organizationId, array $arguments): array
    {
        $from = isset($arguments['from']) ? Carbon::parse($arguments['from'])->utc() : null;
        $to = isset($arguments['to']) ? Carbon::parse($arguments['to'])->utc() : null;
        if (! $from && ! $to) {
            $from = now();
            $to = now()->addDays(30);
        }
        $query = $this->rootPosts($organizationId)->with('connection')
            ->when($from, fn ($q) => $q->where('publish_date', '>=', $from))
            ->when($to, fn ($q) => $q->where('publish_date', '<=', $to))
            ->when($arguments['state'] ?? null, fn ($q, $state) => $state === 'QUEUE' ? $q->whereIn('state', ['QUEUE', 'PUBLISHING']) : $q->where('state', $state));

        return $query->orderBy('publish_date')->limit($arguments['limit'] ?? 20)->get()->map(fn (Post $post) => $this->postData($post, 400))->all();
    }

    private function postData(Post $post, int $length): array
    {
        return [
            'id' => $post->id, 'state' => $post->state === 'PUBLISHING' ? 'QUEUE' : $post->state,
            'channel' => $post->connection ? $this->channelLabel($post->connection) : null,
            'publish_date' => $post->publish_date?->toISOString(), 'published_at' => $post->published_at?->toISOString(),
            'content' => Str::limit($post->content, $length), 'url' => $post->release_url, 'error' => $post->last_error,
        ];
    }

    /** The dashboard's save path for a text-only post (see PostController::save). */
    private function savePost(User $user, string $organizationId, string $channelId, string $content, ?Carbon $date): array
    {
        $content = trim($content);
        $post = DB::transaction(function () use ($user, $organizationId, $channelId, $content, $date): Post {
            $channel = SocialConnection::query()->where('organization_id', $organizationId)->where('disabled', false)->connected()
                ->lockForUpdate()->findOrFail($channelId);
            abort_unless($channel->canPublish() && ! $channel->refresh_needed, 409, 'Reconnect the social account.');
            if ($date) {
                $this->checkText($channel, $content);
            }
            $post = Post::query()->create([
                'organization_id' => $organizationId, 'social_connection_id' => $channel->id, 'created_by_user_id' => $user->id,
                'group_key' => (string) Str::uuid(), 'content' => $content, 'state' => $date ? 'QUEUE' : 'DRAFT',
                'publish_date' => $date ?? now(),
            ]);
            if ($date) {
                $this->scheduler->enqueue($post, $date);
            }

            return $post;
        }, attempts: 3);

        return ['post_id' => $post->id, 'state' => $post->state, 'publish_date' => $post->publish_date->toISOString()];
    }

    /** The dashboard's date change for a scheduled post (see PostController::changeDate). */
    private function reschedule(string $organizationId, string $postId, Carbon $date): array
    {
        $post = DB::transaction(function () use ($organizationId, $postId, $date): Post {
            $post = $this->rootPosts($organizationId)->with('connection')->lockForUpdate()->findOrFail($postId);
            abort_unless($post->state === 'QUEUE' && $post->record_key === null, 409, 'Only scheduled posts that have not started publishing can be moved.');
            abort_unless($post->connection->canPublish(), 409, 'Reconnect the social account.');
            abort_if(ScheduledPublishJob::query()->whereKey($post->id)->where('status', ScheduledPublishJob::RUNNING)->exists(), 409, 'This post is being published.');
            $this->scheduler->enqueue($post, $date);
            $post->update(['publish_date' => $date]);
            $post->comments(lock: true)->each->update(['publish_date' => $date]);

            return $post;
        }, attempts: 3);

        return ['post_id' => $post->id, 'state' => $post->state, 'publish_date' => $post->publish_date->toISOString()];
    }

    private function checkText(SocialConnection $channel, string $content): void
    {
        abort_if(trim($content) === '', 422, 'The post text is empty.');
        $adapter = $this->directChannels->find($channel->provider);
        abort_if($adapter?->requiresVideo() || $adapter?->attachmentError(0) !== null, 422, 'This channel needs media; schedule it from the post composer.');
        abort_if($channel->exceedsPostLimit($content), 422, $channel->limitMessage());
        $settingsError = $adapter instanceof PublishSettings ? $adapter->publishSettingsError([]) : null;
        abort_if($settingsError !== null, 422, 'This channel needs extra settings ('.$settingsError.'); schedule it from the post composer.');
    }

    private function channel(string $organizationId, string $id, bool $publishable = false): SocialConnection
    {
        $channel = SocialConnection::query()->where('organization_id', $organizationId)->where('disabled', false)->connected()->findOrFail($id);
        abort_if($publishable && (! $channel->canPublish() || $channel->refresh_needed), 409, 'Reconnect the social account.');

        return $channel;
    }

    private function channelLabel(SocialConnection $channel): string
    {
        return ucfirst($channel->provider).' - '.$channel->handle;
    }

    private function future(string $date): Carbon
    {
        $parsed = Carbon::parse($date)->utc();
        abort_unless($parsed->gt(now()->addMinute()), 422, 'Choose a future date and time.');
        abort_if($parsed->gt(now()->addYear()), 422, 'Choose a date within the next year.');

        return $parsed;
    }

    private function rootPosts(string $organizationId)
    {
        return Post::query()->where('organization_id', $organizationId)->whereNull('parent_post_id');
    }

    private static function hash(string $name, array $arguments): string
    {
        ksort($arguments);

        return hash('sha256', $name.'|'.json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function message(\Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            return (string) collect($exception->errors())->flatten()->first();
        }
        if ($exception instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
            return 'Not found in this organization.';
        }

        return $exception->getMessage() !== '' ? $exception->getMessage() : 'The action could not be completed.';
    }
}
