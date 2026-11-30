<?php

namespace App\Social;

use App\Models\Media;
use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class FacebookPage extends OAuthChannel implements Comments, PageOAuth
{
    private const SCOPES = 'pages_show_list,pages_read_engagement,pages_manage_posts';

    public function name(): string
    {
        return 'Facebook Page';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.facebook_app_id') && (bool) config('postiz.facebook_app_secret')
            && (bool) config('postiz.frontend_url') && preg_match('/\Av[0-9]{1,2}\.0\z/', $this->version()) === 1;
    }

    public function authorizationUrl(string $state): string
    {
        return $this->authorizationFor($state, 'facebook', self::SCOPES);
    }

    public function authorizationFor(string $state, string $provider, string $scopes): string
    {
        return 'https://www.facebook.com/'.$this->version().'/dialog/oauth?'.http_build_query([
            'client_id' => config('postiz.facebook_app_id'), 'redirect_uri' => $this->oauthCallback($provider),
            'response_type' => 'code', 'state' => $state, 'scope' => $scopes,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        // The member token is only used to look up Pages. Save the selected Page token instead.
        return ['access_token' => $this->exchangeMemberCode('facebook', $credentials['code'])];
    }

    public function exchangeMemberCode(string $provider, string $code): string
    {
        $client = $this->client();
        $endpoint = $this->graph().'oauth/access_token';
        $app = ['client_id' => config('postiz.facebook_app_id'), 'client_secret' => config('postiz.facebook_app_secret')];
        $short = $this->accessToken($client->get($endpoint, $app + ['redirect_uri' => $this->oauthCallback($provider), 'code' => $code]));

        return $this->accessToken($this->client()->get($endpoint, $app + ['grant_type' => 'fb_exchange_token', 'fb_exchange_token' => $short]));
    }

    public function pages(string $token): array
    {
        return array_map(static fn (array $page): array => [
            'id' => $page['id'], 'pageId' => $page['id'], 'name' => $page['name'],
            'picture' => ['data' => ['url' => '/no-picture.jpg']], 'access_token' => $page['access_token'],
        ], $this->pageAccounts($token));
    }

    public function pageAccounts(string $token, string $extraFields = ''): array
    {
        $pages = [];
        $seen = [];
        $cursor = null;
        do {
            $query = ['fields' => 'id,name,access_token,tasks'.$extraFields, 'limit' => 50];
            if ($cursor !== null) {
                $query['after'] = $cursor;
            }
            $response = $this->api($token)->get($this->graph().'me/accounts', $query);
            $entries = $response->json('data');
            if (! $response->successful() || ! is_array($entries)) {
                throw new PublishException('Facebook could not verify the Pages available to this account.', retryable: false);
            }
            foreach ($entries as $page) {
                $id = $page['id'] ?? null;
                $name = $page['name'] ?? null;
                $access = $page['access_token'] ?? null;
                $tasks = $page['tasks'] ?? [];
                if (is_string($id) && preg_match('/\A[0-9]{1,30}\z/', $id) && is_string($name)
                    && is_string($access) && $access !== '' && is_array($tasks)
                    && array_intersect(['CREATE_CONTENT', 'PROFILE_PLUS_CREATE_CONTENT', 'MANAGE', 'PROFILE_PLUS_FULL_CONTROL'], $tasks)) {
                    $pages[$id] = $page;
                }
            }
            $cursor = $response->json('paging.next') ? $response->json('paging.cursors.after') : null;
            if (! is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
                break;
            }
            $seen[$cursor] = true;
        } while (count($seen) < 20);

        return array_values($pages);
    }

    public function pageCredentials(array $credentials, array $page): array
    {
        return ['account_id' => $page['id'], 'handle' => $page['name'], 'access_token' => $page['access_token']];
    }

    public function publish(Post $post): array
    {
        if (! $this->enabled()) {
            throw new PublishException('Facebook Page publishing is unavailable in the server configuration.', retryable: false);
        }
        if ($post->provider_write_started_at !== null) {
            throw new PublishException('Check the Facebook Page for this post before sending it again.', retryable: false);
        }
        $token = $this->token($post);
        $page = $post->connection->account_id;
        $endpoint = $this->graph().rawurlencode($page);
        $photos = $post->attachments->map(function (Media $media) use ($post, $token, $endpoint): array {
            $key = 'postiz:facebook-photo:'.$post->id.':'.$post->connection->credential_version.':'.$media->id;

            return ['media_fbid' => Cache::remember($key, now()->addHours(12), fn () => $this->upload($token, $endpoint, $media))];
        })->all();
        $body = ['message' => $post->content, 'published' => true];
        if ($photos !== []) {
            $body['attached_media'] = $photos;
        }
        $result = $this->write($post, fn () => $this->api($token)->post($endpoint.'/feed?fields=id,permalink_url', $body));
        $id = $result->json('id');
        if (! is_string($id) || ! preg_match('/\A[0-9]+(?:_[0-9]+)?\z/', $id)) {
            throw new PublishException('Facebook did not return a usable post receipt.', retryable: false);
        }
        $link = $result->json('permalink_url');

        return ['id' => $id, 'url' => is_string($link) && strlen($link) <= 255 && preg_match('~\Ahttps://(?:www\.)?facebook\.com/~', $link)
            ? $link : 'https://www.facebook.com/'.$page.'/posts/'.Str::afterLast($id, '_')];
    }

    public function comment(Post $post, string $rootId, ?string $previousId): array
    {
        if (! $this->enabled()) {
            throw new PublishException('Facebook Page publishing is unavailable in the server configuration.', retryable: false);
        }
        if ($post->attachments->isNotEmpty()) {
            throw new PublishException('Facebook Page comments support text only.', retryable: false);
        }
        // NestJS replies to the previous comment, or to the post for the first one.
        $target = $previousId ?? $rootId;
        if (! preg_match('/\A[0-9]+(?:_[0-9]+)?\z/', $target)) {
            throw new PublishException('The Facebook post this comment replies to has no usable ID.', retryable: false);
        }
        $token = $this->token($post);
        $result = $this->write($post, fn () => $this->api($token)->post($this->graph().$target.'/comments?fields=id,permalink_url', ['message' => $post->content]));
        $id = $result->json('id');
        if (! is_string($id) || ! preg_match('/\A[0-9]+(?:_[0-9]+)?\z/', $id)) {
            throw new PublishException('Facebook did not return a usable comment receipt.', retryable: false);
        }
        $link = $result->json('permalink_url');

        return ['id' => $id, 'url' => is_string($link) && strlen($link) <= 255 && preg_match('~\Ahttps://(?:www\.)?facebook\.com/~', $link) ? $link : null];
    }

    public function commentAttachmentLimit(): int
    {
        return 0;
    }

    private function upload(string $token, string $endpoint, Media $media): string
    {
        $response = $this->api($token)->attach('source', $this->image($media), basename($media->disk_path), ['Content-Type' => $media->mime_type])
            ->post($endpoint.'/photos', ['published' => 'false']);
        $id = $response->json('id');
        if (! $response->successful() || ! is_string($id) || ! preg_match('/\A[0-9]+\z/', $id)) {
            throw new PublishException('Facebook could not stage the photo.', retryable: $response->serverError() || $response->status() === 429);
        }

        return $id;
    }

    private function accessToken(Response $response): string
    {
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new PublishException('Facebook could not exchange the authorization code. Reconnect the Page.', retryable: false);
        }

        return $token;
    }

    private function api(string $token): PendingRequest
    {
        return $this->client()->withToken($token);
    }

    public function graph(): string
    {
        return 'https://graph.facebook.com/'.$this->version().'/';
    }

    private function version(): string
    {
        return (string) config('postiz.facebook_graph_version');
    }
}
