<?php

namespace App\Orchestrator\Google;

use App\Models\GoogleWorkspaceAccount;
use App\Models\OrchestratorJob;
use App\Models\Post;
use App\Orchestrator\Engine\Step;
use App\Orchestrator\Engine\Workflow;
use App\Services\GoogleWorkspaceService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * post.changed / post.published / post.failed: mirrors a root post on the
 * calendars its author connected (or the one account in the payload, for a
 * full sync); other members never see it. Reads the post's current
 * state, so events arriving out of order still converge. Each account is its
 * own step; an account error is recorded on it and never blocks the others.
 */
class SyncCalendarEvent extends Workflow
{
    public const TYPE = GoogleWorkspaceService::CALENDAR_WORKFLOW;

    public function __construct(private GoogleWorkspaceService $google) {}

    public function handle(OrchestratorJob $job): Step
    {
        $postId = (string) ($job->payload['post_id'] ?? '');
        $post = Post::query()->with('connection')->where('organization_id', $job->organization_id)->find($postId);
        // Only the author's own calendars mirror a post. A deleted post's
        // author comes from the event payload.
        $authorId = $post?->created_by_user_id ?? ($job->payload['user_id'] ?? null);
        if ($authorId === null) {
            return Step::complete();
        }

        $pending = $job->state['pending'] ?? null;
        if ($pending === null) {
            $pending = GoogleWorkspaceAccount::query()->active()->where('organization_id', $job->organization_id)
                ->where('user_id', $authorId)->where('calendar_enabled', true)
                ->when($job->payload['account_id'] ?? null, fn ($query, $id) => $query->whereKey($id))
                ->orderBy('created_at')->pluck('id')->all();

            return $pending === [] ? Step::complete() : Step::next(['pending' => $pending]);
        }

        $account = GoogleWorkspaceAccount::query()->active()->where('organization_id', $job->organization_id)
            ->where('user_id', $authorId)->where('calendar_enabled', true)->find($pending[0] ?? null);
        if ($account) {
            try {
                if ($post && $post->parent_post_id === null && in_array($post->state, GoogleWorkspaceService::CALENDAR_STATES, true)) {
                    $this->google->upsertCalendarEvent($account, $post);
                } else {
                    $this->google->deleteCalendarEvent($account, $postId);
                }
            } catch (ConnectionException|RequestException $exception) {
                // Network errors, rate limits and outages retry; on the last
                // attempt the error is recorded and the other accounts go on.
                if ($job->attempts < $this->maxAttempts()) {
                    return Step::retry('Google Calendar is unavailable: '.$exception->getMessage());
                }
                $account->forceFill(['last_error' => Str::limit('Google Calendar is unavailable: '.$exception->getMessage(), 250)])->save();
            } catch (Throwable $exception) {
                Log::info('Google Calendar sync failed', ['account_id' => $account->id, 'post_id' => $postId, 'error' => $exception->getMessage()]);
                $account->forceFill(['last_error' => Str::limit($exception->getMessage(), 250)])->save();
            }
        }

        array_shift($pending);

        return $pending === [] ? Step::complete() : Step::next(['pending' => $pending]);
    }
}
