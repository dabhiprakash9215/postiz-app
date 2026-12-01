<?php

namespace App\Social;

class DirectChannels
{
    private const PROVIDERS = [
        'discord' => Discord::class, 'telegram' => Telegram::class, 'slack' => Slack::class,
        'devto' => DevTo::class, 'hashnode' => Hashnode::class,
        'wordpress' => WordPress::class, 'listmonk' => Listmonk::class,
        'linkedin' => LinkedIn::class, 'linkedin-page' => LinkedInPage::class,
        'facebook' => FacebookPage::class, 'threads' => Threads::class,
        'instagram' => InstagramBusiness::class, 'instagram-standalone' => InstagramStandalone::class,
        'x' => X::class, 'reddit' => Reddit::class,
        'pinterest' => Pinterest::class, 'tumblr' => Tumblr::class,
        'youtube' => Youtube::class,
        'tiktok' => TikTok::class,
        'tiktok-business' => TikTokBusiness::class,
        'lemmy' => Lemmy::class, 'moltbook' => Moltbook::class,
        'twitch' => Twitch::class, 'kick' => Kick::class,
        'vk' => Vk::class,
        'gmb' => Gmb::class,
        'whop' => Whop::class,
        'wrapcast' => Farcaster::class,
        'dribbble' => Dribbble::class,
        'medium' => Medium::class,
        'nostr' => Nostr::class,
        'skool' => Skool::class,
        'mewe' => MeWe::class,
    ];

    public static function identifiers(): array
    {
        return array_keys(self::PROVIDERS);
    }

    public function find(string $identifier): ?DirectChannel
    {
        $provider = self::PROVIDERS[$identifier] ?? null;

        return $provider ? app($provider) : null;
    }
}
