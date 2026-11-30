<?php

namespace App\Orchestrator\Plugs;

use App\Models\OrchestratorJob;
use App\Models\Plug;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Orchestration\Redact;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Social\Plugs\Plugs as ProviderPlugs;
use App\Social\PublishException;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The plugs part of NestJS postWorkflowV112, after the post is published: the
 * internal plugs of the post settings and the global plugs of the channel
 * (each repeated totalRuns times at delay × run), sorted by delay and run one
 * item per step. Like the Temporal loop, each item sleeps its own delay after
 * the previous one. A global plug that reports it is done drops its remaining
 * runs. The state holds identifiers, delays and indices only.
 */
class Plugs extends Workflow
{
    public const TYPE = 'plugs';

    // NestJS `iterate`: tries of one item before it is skipped.
    private const TRIES = 5;

    private const MAX_DELAY_MS = 366 * 86400 * 1000;

    public function __construct(private ProviderPlugs $plugs) {}

    public function handle(OrchestratorJob $job): Step
    {
        $post = Post::query()->with('connection')->where('organization_id', $job->organization_id)->find($job->payload['post_id'] ?? null);
        if (! $post || ! $post->connection || ! $post->publicationComplete() || ! is_string($post->release_id) || $post->release_id === '') {
            return Step::complete();
        }

        $state = $job->state;
        if ($state === null) {
            $items = $this->timeline($post);

            return $items === [] ? Step::complete() : Step::next(['items' => $items, 'at' => 0, 'tries' => 0], $this->wake($items[0]));
        }

        $items = $state['items'] ?? [];
        $at = (int) ($state['at'] ?? 0);
        $item = $items[$at] ?? null;
        if (! is_array($item)) {
            return Step::complete();
        }

        try {
            $done = $item['type'] === 'global' ? $this->global($post, $item) : $this->internal($post, $item);
        } catch (Throwable $exception) {
            $tries = (int) ($state['tries'] ?? 0) + 1;
            $retryable = ! $exception instanceof PublishException || $exception->retryable;
            Log::warning('Plug failed', ['job_id' => $job->id, 'type' => $item['type'], 'try' => $tries, 'error' => Redact::message($exception->getMessage(), 300)]);
            if ($retryable && $tries < self::TRIES) {
                $delay = $exception instanceof PublishException && $exception->retryAfter > 0 ? $exception->retryAfter : 120;

                return Step::next(['items' => $items, 'at' => $at, 'tries' => $tries], $delay);
            }
            $done = false;
        }

        if ($done && $item['type'] === 'global') {
            $items = array_values(array_filter($items, fn (array $next, int $index) => $index <= $at || ($next['plug'] ?? null) !== $item['plug'], ARRAY_FILTER_USE_BOTH));
        }
        $next = $at + 1;
        if (! isset($items[$next])) {
            return Step::complete();
        }

        return Step::next(['items' => $items, 'at' => $next, 'tries' => 0], $this->wake($items[$next]));
    }

    public function maxAttempts(): int
    {
        return 5;
    }

    /** NestJS checkInternalPlug + checkPlugs, sorted by delay (stable, internal plugs first). */
    private function timeline(Post $post): array
    {
        $items = [];
        foreach ($this->triggers($post) as $name => $trigger) {
            foreach ((array) ($trigger['integrations'] ?? []) as $integration) {
                $id = is_array($integration) ? ($integration['id'] ?? null) : null;
                if (is_string($id) && Str::isUuid($id)) {
                    $items[] = ['type' => 'internal', 'plug' => (string) $name, 'channel' => $id, 'delay' => $this->delay($trigger['delay'] ?? 0)];
                }
            }
        }

        $definitions = $this->plugs->find($post->connection->provider)?->plugs() ?? [];
        $plugs = Plug::query()->where('organization_id', $post->organization_id)->where('social_connection_id', $post->social_connection_id)
            ->where('activated', true)->whereIn('plug_function', array_keys($definitions))->orderBy('created_at')->orderBy('id')->get(['id', 'plug_function']);
        foreach ($plugs as $plug) {
            $definition = $definitions[$plug->plug_function];
            for ($run = 1; $run <= $definition['runs']; $run++) {
                $items[] = ['type' => 'global', 'plug' => $plug->id, 'delay' => $definition['every'] * 1000 * $run, 'run' => $run, 'runs' => $definition['runs']];
            }
        }

        usort($items, fn (array $a, array $b) => $a['delay'] <=> $b['delay']);

        return $items;
    }

    /** The `plug--{name}--{field}` keys of the post settings, grouped by plug name. */
    private function triggers(Post $post): array
    {
        $triggers = [];
        foreach ($post->provider_settings ?? [] as $key => $value) {
            if (! is_string($key) || ! str_contains($key, 'plug-')) {
                continue;
            }
            [, $name, $field] = array_pad(explode('--', $key), 3, null);
            if (is_string($name) && $name !== '' && is_string($field) && $field !== '') {
                $triggers[$name][$field] = $value;
            }
        }

        return $triggers;
    }

    /** NestJS processPlugs: true when the remaining runs of the plug are not needed. */
    private function global(Post $post, array $item): bool
    {
        $plug = Plug::query()->where('organization_id', $post->organization_id)
            ->where('social_connection_id', $post->social_connection_id)->find($item['plug']);
        $plugs = $this->plugs->find($post->connection->provider);
        if (! $plug || ! $plugs || ! isset($plugs->plugs()[$plug->plug_function])) {
            return true;
        }

        return $plugs->{$plug->plug_function}($post->connection, $post->release_id, $plug->fields()) || $item['run'] === $item['runs'];
    }

    /** NestJS processInternalPlug: another channel of the organization acts on the post. */
    private function internal(Post $post, array $item): bool
    {
        $channel = SocialConnection::query()->where('organization_id', $post->organization_id)->find($item['channel']);
        $plugs = $channel ? $this->plugs->find($channel->provider) : null;
        $method = $plugs?->internalPlugs()[$item['plug']] ?? null;
        if ($method !== null) {
            $plugs->{$method}($channel, $post->connection, $post->release_id, $this->triggers($post)[$item['plug']] ?? []);
        }

        return false;
    }

    private function delay(mixed $value): int
    {
        return is_numeric($value) ? (int) max(0, min(self::MAX_DELAY_MS, (float) $value)) : 0;
    }

    private function wake(array $item): DateTimeInterface
    {
        return now()->addMilliseconds($item['delay']);
    }
}
