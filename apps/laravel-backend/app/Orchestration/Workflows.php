<?php

namespace App\Orchestration;

use App\Models\OrchestratorJob;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Starts work for the Laravel orchestrator. The API and the orchestrator share
 * the database, so starting a workflow is a row insert that can join the
 * caller's transaction (an outbox). Payloads carry identifiers only.
 */
class Workflows
{
    public const EVENT_PREFIX = 'event:';

    // The whole publication completed: the root and every comment.
    public const POST_PUBLISHED = 'post.published';
    // The root post went live; its comments may still be waiting for their delay.
    public const POST_ROOT_PUBLISHED = 'post.root-published';
    public const POST_FAILED = 'post.failed';
    // A root post was scheduled, rescheduled, unscheduled or deleted. Payload
    // carries ids only; subscribers read the post's current state.
    public const POST_CHANGED = 'post.changed';
    public const CHANNEL_DISCONNECTED = 'channel.disconnected';
    public const MEDIA_UPLOADED = 'media.uploaded';

    /**
     * Starts a workflow. With a unique key a live job keeps running, like a
     * Temporal USE_EXISTING conflict policy; a finished one is started again.
     */
    public static function start(string $type, array $payload, ?string $uniqueKey = null, DateTimeInterface|int|null $at = null, ?string $organizationId = null): OrchestratorJob
    {
        $values = [
            'type' => $type, 'payload' => $payload, 'state' => null, 'organization_id' => $organizationId ?? ($payload['organization_id'] ?? null),
            'status' => OrchestratorJob::QUEUED, 'available_at' => self::time($at), 'attempts' => 0,
            'lease_id' => null, 'leased_until' => null, 'last_error' => null, 'finished_at' => null,
        ];
        if ($uniqueKey === null) {
            return OrchestratorJob::query()->create($values);
        }

        // No locking read: a FOR UPDATE on a missing key takes a gap lock, and
        // two callers inside their own transactions could deadlock. The unique
        // index arbitrates the insert, and a finished run restarts only while
        // it is still finished (compare-and-set).
        $existing = OrchestratorJob::query()->where('unique_key', $uniqueKey)->first();
        if (! $existing) {
            try {
                return DB::transaction(fn () => OrchestratorJob::query()->create($values + ['unique_key' => $uniqueKey]));
            } catch (UniqueConstraintViolationException) {
                $existing = OrchestratorJob::query()->where('unique_key', $uniqueKey)->firstOrFail();
            }
        }
        if (! $existing->isLive()) {
            OrchestratorJob::query()->whereKey($existing->id)->whereNotIn('status', OrchestratorJob::LIVE)->update(
                ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)] + array_diff_key($values, ['type' => true, 'payload' => true]) + ['type' => $type],
            );
            $existing->refresh();
        }

        return $existing;
    }

    /** Starts a workflow only if its key was never used, finished runs included. */
    public static function startOnce(string $type, array $payload, string $uniqueKey, DateTimeInterface|int|null $at = null, ?string $organizationId = null): OrchestratorJob
    {
        $existing = OrchestratorJob::query()->where('unique_key', $uniqueKey)->first();
        if ($existing) {
            return $existing;
        }

        try {
            return DB::transaction(fn () => OrchestratorJob::query()->create([
                'type' => $type, 'payload' => $payload, 'unique_key' => $uniqueKey,
                'organization_id' => $organizationId ?? ($payload['organization_id'] ?? null),
                'status' => OrchestratorJob::QUEUED, 'available_at' => self::time($at), 'attempts' => 0,
            ]));
        } catch (UniqueConstraintViolationException) {
            return OrchestratorJob::query()->where('unique_key', $uniqueKey)->firstOrFail();
        }
    }

    /** Wakes a waiting job now, or starts it (Temporal signalWithStart). */
    public static function wake(string $type, array $payload, string $uniqueKey, ?string $organizationId = null): OrchestratorJob
    {
        $job = self::start($type, $payload, $uniqueKey, null, $organizationId);
        OrchestratorJob::query()->whereKey($job->id)->where('status', OrchestratorJob::QUEUED)
            ->where('available_at', '>', now())->update(['available_at' => now()]);

        return $job;
    }

    /** Records a domain event. The orchestrator fans it out to its subscribers. */
    public static function emit(string $event, array $payload): OrchestratorJob
    {
        return self::start(self::EVENT_PREFIX.$event, $payload, null, null, $payload['organization_id'] ?? null);
    }

    public static function cancel(string $uniqueKey): bool
    {
        return OrchestratorJob::query()->where('unique_key', $uniqueKey)->where('status', OrchestratorJob::QUEUED)
            ->update(['status' => OrchestratorJob::CANCELLED, 'finished_at' => now()]) > 0;
    }

    private static function time(DateTimeInterface|int|null $at): DateTimeInterface
    {
        return match (true) {
            $at instanceof DateTimeInterface => $at,
            is_int($at) => now()->addSeconds(max(0, $at)),
            default => now(),
        };
    }
}
