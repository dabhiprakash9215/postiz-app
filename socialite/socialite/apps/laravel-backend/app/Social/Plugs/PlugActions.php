<?php

namespace App\Social\Plugs;

use App\Models\ExistingPlugData;
use App\Models\Post;
use App\Models\SocialConnection;
use App\Social\PublishException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

trait PlugActions
{
    /**
     * Sends an irreversible provider action at most once per channel, plug
     * method and post. The ExisingPlugData row is the marker written before
     * the call: a reclaimed step finds it and does not repeat the action.
     *
     * @return Response|null null when the action was already sent
     */
    protected function once(SocialConnection $channel, string $method, string $releaseId, callable $send): ?Response
    {
        try {
            $marker = ExistingPlugData::query()->create([
                'social_connection_id' => $channel->id, 'method_name' => $method,
                // Long ids (Bluesky at:// URIs) are stored as a digest to fit the unique index.
                'value' => strlen($releaseId) <= 191 ? $releaseId : 'sha256:'.hash('sha256', $releaseId),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        try {
            $response = $send();
        } catch (ConnectionException) {
            throw new PublishException($this->name().' did not confirm the plug action.', retryable: false);
        }

        // A rejected request did not happen, so a later run may send it again.
        if (in_array($response->status(), [400, 401, 403, 404, 422, 429], true)) {
            $marker->delete();
        }
        if ($response->status() === 429) {
            $delay = $response->header('Retry-After');
            throw new PublishException($this->name().' is rate limiting this channel.', retryAfter: is_numeric($delay) ? max(1, min(86400, (int) $delay)) : 60);
        }
        if ($response->clientError()) {
            throw new PublishException($this->name().' rejected the plug action. Check channel permissions and content.', retryable: false);
        }
        if (! $response->successful()) {
            throw new PublishException($this->name().' did not confirm the plug action.', retryable: false);
        }

        return $response;
    }

    /** A read before the action: transient failures are retried by the workflow. */
    protected function read(Response $response): Response
    {
        if ($response->status() === 429 || $response->serverError()) {
            throw new PublishException($this->name().' could not load the post statistics.');
        }
        if (! $response->successful()) {
            throw new PublishException($this->name().' could not load the post statistics.', retryable: false);
        }

        return $response;
    }

    /** The token helpers of the adapters read the channel from a post. */
    protected function carrier(SocialConnection $channel): Post
    {
        return (new Post)->setRelation('connection', $channel);
    }

    /** The plug text is editor HTML, published as plain text like the posts. */
    protected function plainText(mixed $html): string
    {
        return trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>|<\/(?:p|div|li)>/i', "\n", (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
