<?php

namespace App\Social\Plugs;

class Plugs
{
    private const PROVIDERS = [
        'x' => XPlugs::class, 'bluesky' => BlueskyPlugs::class, 'threads' => ThreadsPlugs::class,
        'linkedin' => LinkedInPlugs::class, 'linkedin-page' => LinkedInPagePlugs::class,
    ];

    public function find(string $provider): ?ChannelPlugs
    {
        $plugs = self::PROVIDERS[$provider] ?? null;

        return $plugs ? app($plugs) : null;
    }
}
