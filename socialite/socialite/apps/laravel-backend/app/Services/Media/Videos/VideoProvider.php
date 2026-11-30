<?php

namespace App\Services\Media\Videos;

use App\Models\OrchestratorJob;

/**
 * One AI video generator (videos/* in NestJS). A generation can take tens of
 * minutes, so instead of one long process() call a provider advances in short
 * steps: each call returns the next state and a delay, or the result. A call
 * that submits paid external work is only ever made from a state the caller
 * persisted first (see GenerateVideoWorkflow), so a crash never submits twice.
 */
abstract class VideoProvider
{
    abstract public function identifier(): string;

    abstract public function title(): string;

    /** Whether trial organizations may use it. */
    abstract public function trial(): bool;

    abstract public function available(): bool;

    /** Validation rules of the custom params, keyed under customParams. */
    abstract public function rules(): array;

    /**
     * Returns the next state and its delay, an https URL of the finished
     * video, or a bucket key of it.
     *
     * @return array{state: array, delay: int}|array{url: string}|array{key: string}
     */
    abstract public function advance(OrchestratorJob $job, string $organizationId, string $output, array $params, array $state): array;

    /** Whether a transport error in this state may be retried. Submitting states never are. */
    abstract public function retryable(array $state): bool;

    /** Bucket keys the generation leaves behind. */
    abstract public function cleanup(OrchestratorJob $job, array $state): array;
}
