<?php

namespace App\Orchestrator\Engine;

use DateTimeInterface;

/**
 * What a workflow step asks the runner to do next. Replaces Temporal's
 * durable sleep, activity retries and workflow completion with row updates.
 */
final class Step
{
    public const COMPLETE = 'complete';
    public const NEXT = 'next';
    public const RETRY = 'retry';
    public const FAIL = 'fail';

    private function __construct(
        public readonly string $kind,
        public readonly ?array $state = null,
        public readonly DateTimeInterface|int|null $at = null,
        public readonly ?string $error = null,
    ) {}

    /** The workflow finished. */
    public static function complete(): self
    {
        return new self(self::COMPLETE);
    }

    /**
     * Durable sleep: persist the progress and run the next step later. The
     * attempt counter starts over because the previous step succeeded. A null
     * state keeps the stored progress unchanged.
     */
    public static function next(?array $state, DateTimeInterface|int $at = 0): self
    {
        return new self(self::NEXT, $state, $at);
    }

    /** A transient failure: run the same step again after the backoff. */
    public static function retry(string $error, ?int $delaySeconds = null): self
    {
        return new self(self::RETRY, null, $delaySeconds, $error);
    }

    /** A terminal failure. */
    public static function fail(string $error): self
    {
        return new self(self::FAIL, null, null, $error);
    }
}
