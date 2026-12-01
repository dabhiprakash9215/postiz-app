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

    /** @return list<array{name: string, identifier: string, plugs: list<array>}> */
    public function catalog(): array
    {
        $catalog = [];
        foreach (self::PROVIDERS as $identifier => $class) {
            /** @var ChannelPlugs $provider */
            $provider = app($class);
            $defined = $provider->plugs();
            if ($defined === []) {
                continue;
            }
            $items = [];
            foreach ($defined as $method => $meta) {
                $descriptor = $this->globalDescriptor($identifier, $method, $meta);
                if ($descriptor !== null) {
                    $items[] = $descriptor;
                }
            }
            if ($items !== []) {
                $catalog[] = [
                    'name' => $this->displayName($identifier),
                    'identifier' => $identifier,
                    'plugs' => $items,
                ];
            }
        }

        return $catalog;
    }

    /** @return list<array> */
    public function internalCatalog(string $identifier): array
    {
        $provider = $this->find($identifier);
        if (! $provider) {
            return [];
        }
        $items = [];
        foreach ($provider->internalPlugs() as $plugId => $method) {
            $descriptor = $this->internalDescriptor($plugId, $method);
            if ($descriptor !== null) {
                $items[] = $descriptor;
            }
        }

        return $items;
    }

    private function displayName(string $identifier): string
    {
        return match ($identifier) {
            'x' => 'X',
            'bluesky' => 'Bluesky',
            'threads' => 'Threads',
            'linkedin' => 'LinkedIn',
            'linkedin-page' => 'LinkedIn Page',
            default => ucfirst($identifier),
        };
    }

    private function globalDescriptor(string $identifier, string $method, array $meta): ?array
    {
        $likesField = [
            'name' => 'likesAmount',
            'type' => 'number',
            'placeholder' => 'Amount of likes',
            'description' => 'The amount of likes to trigger the repost',
            'validation' => '/^\d+$/',
        ];
        $postField = [
            'name' => 'post',
            'type' => 'richtext',
            'placeholder' => 'Post to plug',
            'description' => 'Message content to plug',
            'validation' => '/^[\s\S]{3,}$/g',
        ];

        $details = match ($method) {
            'autoRepostPost' => [
                'title' => 'Auto Repost Posts',
                'description' => 'When a post reached a certain number of likes, repost it to increase engagement (1 week old posts)',
                'fields' => [$likesField],
            ],
            'autoPlugPost' => [
                'title' => 'Auto plug post',
                'description' => 'When a post reached a certain number of likes, add another post to it so you followers get a notification about your promotion',
                'fields' => [$likesField, $postField],
            ],
            default => null,
        };
        if ($details === null) {
            return null;
        }

        return [
            'identifier' => $meta['identifier'],
            'title' => $details['title'],
            'description' => $details['description'],
            'runEveryMilliseconds' => ((int) $meta['every']) * 1000,
            'totalRuns' => (int) $meta['runs'],
            'methodName' => $method,
            'fields' => $details['fields'],
        ];
    }

    private function internalDescriptor(string $identifier, string $method): ?array
    {
        return match ($identifier) {
            'x-repost-post-users' => [
                'identifier' => $identifier,
                'title' => 'Add Re-posters',
                'description' => 'Add accounts to repost your post',
                'pickIntegration' => ['x'],
                'methodName' => $method,
                'fields' => [],
            ],
            'linkedin-add-comment' => [
                'identifier' => $identifier,
                'title' => 'Add comments by a different account',
                'description' => 'Add accounts to comment on your post',
                'pickIntegration' => ['linkedin', 'linkedin-page'],
                'methodName' => $method,
                'fields' => [[
                    'name' => 'comment',
                    'description' => 'The comment to add to the post',
                    'type' => 'textarea',
                    'placeholder' => 'Enter your comment here',
                ]],
            ],
            'linkedin-repost-post-users' => [
                'identifier' => $identifier,
                'title' => 'Add Re-posters',
                'description' => 'Add accounts to repost your post',
                'pickIntegration' => ['linkedin', 'linkedin-page'],
                'methodName' => $method,
                'fields' => [],
            ],
            default => null,
        };
    }
}
