<?php

namespace App\Social\Plugs;

/**
 * The plugs of one provider (NestJS @Plug and @PostPlug). A global plug method
 * is called as method(SocialConnection $channel, string $releaseId, array $fields): bool
 * and returns true when its remaining runs are not needed. An internal plug
 * method is called as method(SocialConnection $channel, SocialConnection $original,
 * string $releaseId, array $information): void.
 */
interface ChannelPlugs
{
    /** @return array<string, array{identifier: string, every: int, runs: int}> global plugs by method, every in seconds */
    public function plugs(): array;

    /** @return array<string, string> internal plug identifier => method */
    public function internalPlugs(): array;
}
