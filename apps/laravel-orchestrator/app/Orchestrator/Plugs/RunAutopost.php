<?php

namespace App\Orchestrator\Plugs;

use App\Models\AutoPost as AutoPost;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\Billing\RazorpayBilling;
use App\Social\DirectChannels;
use App\Social\PublishSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One run of NestJS autoPostWorkflow (AutopostService.startAutopost): reads
 * the feed, and when its newest item is new, creates a draft for each selected
 * channel at the next free slot. The drafts and the new last URL are written
 * in one transaction, so a retried step never creates them twice.
 */
class RunAutopost extends Workflow
{
    public const TYPE = 'plugs.autopost';

    // NestJS findFreeDateTime without posting times: minutes after midnight UTC.
    private const SLOTS = [120, 400, 700];

    public function __construct(private FeedReader $feeds, private DirectChannels $directChannels, private RazorpayBilling $billing) {}

    public function handle(OrchestratorJob $job): Step
    {
        $autopost = AutoPost::query()->where('organization_id', $job->organization_id)->find($job->payload['autopost_id'] ?? null);
        if (! $autopost || ! $autopost->active || ! $this->billing->allows($autopost->organization_id)) {
            return Step::complete();
        }

        $load = $this->feeds->latest($autopost->url);
        if ($load === null || $load['url'] === $autopost->last_url || strlen($load['url']) > 2048) {
            return Step::complete();
        }

        $channels = $this->channels($autopost);
        if ($channels->isEmpty()) {
            return Step::complete();
        }

        if ($autopost->generate_content && ! config('postiz.openai_api_key')) {
            // NestJS fails this run and tries again next hour; the item stays new.
            Log::warning('Autopost needs OPENAI_API_KEY to write the post text', ['autopost_id' => $autopost->id]);

            return Step::complete();
        }
        $description = $autopost->generate_content ? $this->generate($load) : (string) $autopost->content;
        $content = trim(str_replace("\n", "\n\n", $description)."\n\n".$load['url']);
        if (mb_strlen($content, 'UTF-8') > 15000) {
            // Skip the item: the next run would only write the same text again.
            Log::warning('Autopost text is longer than a post can be', ['autopost_id' => $autopost->id]);
            AutoPost::query()->whereKey($autopost->id)->where('last_url', $autopost->last_url)->update(['last_url' => $load['url']]);

            return Step::complete();
        }

        $date = $this->freeSlot($autopost->organization_id);
        DB::transaction(function () use ($autopost, $load, $channels, $content, $date): void {
            $claimed = AutoPost::query()->whereKey($autopost->id)->where('active', true)
                ->where('last_url', $autopost->last_url)->update(['last_url' => $load['url']]);
            if ($claimed !== 1) {
                return;
            }
            foreach ($channels as $channel) {
                // Saved like a PostController draft: the length is checked when it is scheduled.
                Post::query()->create([
                    'organization_id' => $channel->organization_id, 'social_connection_id' => $channel->id,
                    'group_key' => (string) Str::uuid(), 'content' => $content, 'publish_date' => $date,
                    'state' => 'DRAFT', 'provider_settings' => $this->settings($channel),
                ]);
            }
        }, attempts: 3);

        return Step::complete();
    }

    public function retryDelay(int $attempt): int
    {
        return 120;
    }

    /** The selected channels, or every channel of the organization when none is selected. */
    private function channels(AutoPost $autopost): Collection
    {
        $channels = SocialConnection::query()->where('organization_id', $autopost->organization_id)
            ->where('disabled', false)->connected()->orderBy('created_at')->get();
        $selected = collect($autopost->integrations ?? [])->map(fn ($integration) => is_array($integration) ? ($integration['id'] ?? null) : null)->filter();

        return $selected->isEmpty() ? $channels : $channels->whereIn('id', $selected->all())->values();
    }

    private function settings(SocialConnection $channel): ?array
    {
        $publisher = $this->directChannels->find($channel->provider);
        if (! $publisher instanceof PublishSettings) {
            return null;
        }
        try {
            return $publisher->settings([]);
        } catch (Throwable) {
            return [];
        }
    }

    /** NestJS findFreeDateTime: the earliest future default slot without a post of the organization. */
    private function freeSlot(string $organizationId): Carbon
    {
        $day = now()->utc()->startOfDay();
        for ($checked = 0; $checked <= 365; $checked++, $day = $day->copy()->addDay()) {
            $slots = array_map(fn (int $minutes) => $day->copy()->addMinutes($minutes), self::SLOTS);
            $taken = Post::query()->where('organization_id', $organizationId)->whereIn('publish_date', $slots)->pluck('publish_date')
                ->map(fn ($date) => Carbon::parse($date)->getTimestamp())->all();
            foreach ($slots as $slot) {
                if ($slot->isFuture() && ! in_array($slot->getTimestamp(), $taken, true)) {
                    return $slot;
                }
            }
        }

        return $day->copy()->addMinutes(self::SLOTS[0]);
    }

    /** NestJS generateDescription with OpenAI: a short post from the item or its page. */
    private function generate(array $load): string
    {
        $description = $load['description'] !== '' ? $load['description'] : $this->feeds->page($load['url']);
        if ($description === '') {
            return '';
        }

        $prompt = "You are an assistant that gets raw 'description' of a content and generate a social media post content.\n"
            ."Rules:\n- Maximum 100 chars\n- Try to make it a short as possible to fit any social media\n"
            ."- Add line breaks between sentences (\\n)\n- Don't add hashtags\n- Add emojis when needed\n\n"
            ."'description':\n".mb_substr($description, 0, 20000);
        $response = Http::acceptJson()->withToken((string) config('postiz.openai_api_key'))->connectTimeout(5)->timeout(60)
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => config('postiz.openai_model'),
                'messages' => [['role' => 'user', 'content' => $prompt]],
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'post', 'strict' => true, 'schema' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['socialMediaPostContent'],
                    'properties' => ['socialMediaPostContent' => ['type' => 'string', 'description' => 'Content for social media posts max 120 chars']],
                ]]],
            ]);
        $text = json_decode((string) $response->json('choices.0.message.content'), true)['socialMediaPostContent'] ?? null;
        if (! $response->successful() || ! is_string($text)) {
            throw new RuntimeException('OpenAI did not write the autopost text.');
        }

        return $text;
    }
}
