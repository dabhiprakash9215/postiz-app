<?php

namespace App\Social;

use App\Models\Post;

/**
 * A channel that can publish the follow-up values of a post as comments or
 * thread replies (NestJS SocialProvider::comment). Channels without it only
 * publish the first value.
 */
interface Comments
{
    /**
     * Publishes $post, a child of a published post, as a reply. $rootId is the
     * release id of the root post; $previousId is the release id of the
     * comment before this one, or null for the first comment. Returns a
     * receipt like publish(). An uncertain write must not be retried.
     */
    public function comment(Post $post, string $rootId, ?string $previousId): array;

    /** Images a single comment may carry; 0 for text-only comments. */
    public function commentAttachmentLimit(): int;
}
