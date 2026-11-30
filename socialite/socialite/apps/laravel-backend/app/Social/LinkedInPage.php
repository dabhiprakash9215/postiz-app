<?php

namespace App\Social;

use App\Models\SocialConnection;

class LinkedInPage extends LinkedIn implements PageOAuth
{
    public function name(): string
    {
        return 'LinkedIn Page';
    }

    protected function identifier(): string
    {
        return 'linkedin-page';
    }

    protected function scopes(): array
    {
        return ['openid', 'profile', 'rw_organization_admin', 'w_organization_social'];
    }

    public function enabled(): bool
    {
        return parent::enabled() && (bool) config('postiz.linkedin_page_enabled');
    }

    public function pages(string $token): array
    {
        $pages = [];
        $count = 25;
        $start = 0;
        do {
            $response = $this->rest($token)->get(self::API.'rest/organizationAcls', [
                'q' => 'roleAssignee', 'state' => 'APPROVED', 'start' => $start, 'count' => $count,
            ]);
            $entries = $response->json('elements');
            if (! $response->successful() || ! is_array($entries)) {
                throw new PublishException('LinkedIn could not verify the Pages available to this account.', retryable: false);
            }
            foreach ($entries as $acl) {
                $urn = $acl['organization'] ?? $acl['organizationTarget'] ?? '';
                if (($acl['state'] ?? null) === 'APPROVED'
                    && in_array($acl['role'] ?? null, ['ADMINISTRATOR', 'CONTENT_ADMINISTRATOR', 'CONTENT_ADMIN'], true)
                    && is_string($urn) && preg_match('/\Aurn:li:organization:([0-9]{1,24})\z/', $urn, $parts)) {
                    $pages[$parts[1]] = 'LinkedIn Page '.$parts[1];
                }
            }
            $paging = $response->json('paging.links', []);
            $start += $count;
        } while ($entries !== [] && in_array('next', array_column($paging, 'rel'), true) && $start < 500);

        $result = [];
        foreach ($pages as $id => $name) {
            $organization = $this->rest($token)->get(self::API.'rest/organizations/'.$id);
            $display = $organization->json('localizedName');
            $result[] = [
                'id' => (string) $id, 'pageId' => (string) $id, 'username' => '',
                'name' => $organization->successful() && is_string($display) && $display !== '' ? $display : $name,
                'picture' => '/no-picture.jpg',
            ];
        }

        return $result;
    }

    protected function author(SocialConnection $channel): string
    {
        return 'urn:li:organization:'.$channel->account_id;
    }

    public function pageCredentials(array $credentials, array $page): array
    {
        return ['account_id' => $page['id'], 'handle' => $page['name']] + $credentials;
    }
}
