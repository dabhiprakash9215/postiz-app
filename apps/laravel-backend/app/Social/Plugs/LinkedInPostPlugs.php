<?php

namespace App\Social\Plugs;

use App\Models\SocialConnection;
use App\Social\PublishException;
use Illuminate\Http\Client\ConnectionException;

/**
 * NestJS LinkedinProvider @PostPlug addComment / repostPostUsers, shared by the
 * member and Page adapters: author() makes the action a person or a Page.
 */
trait LinkedInPostPlugs
{
    use PlugActions;

    public function internalPlugs(): array
    {
        return ['linkedin-add-comment' => 'addComment', 'linkedin-repost-post-users' => 'repostPostUsers'];
    }

    /** Another LinkedIn account of the organization comments on the post. */
    public function addComment(SocialConnection $channel, SocialConnection $original, string $id, array $information): void
    {
        $this->postUrn($id);
        $token = $this->token($this->carrier($channel));
        $this->once($channel, __FUNCTION__, $id, fn () => $this->rest($token)->post(self::API.'rest/socialActions/'.rawurlencode($id).'/comments', [
            'actor' => $this->author($channel), 'object' => $id,
            'message' => ['text' => $this->escape($this->plainText($information['comment'] ?? ''))],
        ]));
    }

    /** Another LinkedIn account of the organization reposts the post. */
    public function repostPostUsers(SocialConnection $channel, SocialConnection $original, string $id, array $information): void
    {
        $this->postUrn($id);
        $token = $this->token($this->carrier($channel));
        $this->once($channel, __FUNCTION__, $id, fn () => $this->reshare($token, $channel, $id));
    }

    protected function reshare(string $token, SocialConnection $channel, string $id)
    {
        return $this->rest($token)->post(self::API.'rest/posts', [
            'author' => $this->author($channel), 'commentary' => '', 'visibility' => 'PUBLIC',
            'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
            'lifecycleState' => 'PUBLISHED', 'isReshareDisabledByAuthor' => false,
            'reshareContext' => ['parent' => $id],
        ]);
    }

    protected function totalLikes(string $token, string $id): int
    {
        $this->postUrn($id);
        try {
            $response = $this->read($this->rest($token)->get(self::API.'v2/socialActions/'.rawurlencode($id)));
        } catch (ConnectionException) {
            throw new PublishException('LinkedIn could not load the post statistics.');
        }

        return (int) $response->json('likesSummary.totalLikes', 0);
    }

    protected function postUrn(string $id): void
    {
        if (! preg_match('/\Aurn:li:(?:ugcPost|share|activity):[0-9]{1,24}\z/', $id)) {
            throw new PublishException('The LinkedIn post id is not usable.', retryable: false);
        }
    }

    /** The little text format of LinkedIn, escaped like the published posts. */
    protected function escape(string $text): string
    {
        return addcslashes($text, '\|{}@[]()<>#*_~');
    }
}
