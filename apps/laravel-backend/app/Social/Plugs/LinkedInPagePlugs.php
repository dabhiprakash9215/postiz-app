<?php

namespace App\Social\Plugs;

use App\Models\SocialConnection;
use App\Social\LinkedInPage;

/** NestJS LinkedinPageProvider @Plug autoRepostPost / autoPlugPost, plus the inherited post plugs. */
class LinkedInPagePlugs extends LinkedInPage implements ChannelPlugs
{
    use LinkedInPostPlugs;

    public function plugs(): array
    {
        return [
            'autoRepostPost' => ['identifier' => 'linkedin-page-autoRepostPost', 'every' => 21600, 'runs' => 3],
            'autoPlugPost' => ['identifier' => 'linkedin-page-autoPlugPost', 'every' => 21600, 'runs' => 3],
        ];
    }

    /** Reshares the post from the Page once it has the likes. */
    public function autoRepostPost(SocialConnection $channel, string $id, array $fields): bool
    {
        $token = $this->token($this->carrier($channel));
        if ($this->totalLikes($token, $id) < (int) ($fields['likesAmount'] ?? 0)) {
            return false;
        }
        $this->once($channel, __FUNCTION__, $id, fn () => $this->reshare($token, $channel, $id));

        return true;
    }

    /** Comments the plug text on the post from the Page once it has the likes. */
    public function autoPlugPost(SocialConnection $channel, string $id, array $fields): bool
    {
        $token = $this->token($this->carrier($channel));
        if ($this->totalLikes($token, $id) < (int) ($fields['likesAmount'] ?? 0)) {
            return false;
        }
        $this->once($channel, __FUNCTION__, $id, fn () => $this->client()->withToken($token)->post(self::API.'v2/socialActions/'.rawurlencode($id).'/comments', [
            'actor' => $this->author($channel), 'object' => $id,
            'message' => ['text' => $this->escape($this->plainText($fields['post'] ?? ''))],
        ]));

        return true;
    }
}
