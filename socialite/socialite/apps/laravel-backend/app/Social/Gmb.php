<?php

namespace App\Social;

use App\Models\Post;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;

class Gmb extends OAuthChannel implements PageOAuth, PublishSettings
{
    protected const RENEWS_WITH = self::RENEW_REFRESH_TOKEN;

    private const ADMIN = 'https://mybusinessaccountmanagement.googleapis.com/v1/';
    private const INFORMATION = 'https://mybusinessbusinessinformation.googleapis.com/v1/';
    private const POSTS = 'https://mybusiness.googleapis.com/v4/';

    public function name(): string
    {
        return 'Google Business Profile';
    }

    public function enabled(): bool
    {
        return (bool) config('postiz.google_gmb_client_id') && (bool) config('postiz.google_gmb_client_secret')
            && str_starts_with((string) config('postiz.frontend_url'), 'https://');
    }

    public function supportsAttachments(): bool
    {
        return false;
    }

    public function authorizationUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('postiz.google_gmb_client_id'), 'redirect_uri' => $this->oauthCallback('gmb'),
            'response_type' => 'code', 'state' => $state, 'access_type' => 'offline', 'prompt' => 'consent',
            'scope' => 'https://www.googleapis.com/auth/business.manage',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(array $credentials): array
    {
        $session = $this->tokenSession($this->exchange([
            'grant_type' => 'authorization_code', 'code' => $credentials['code'], 'redirect_uri' => $this->oauthCallback('gmb'),
        ]));
        if (! isset($session['refresh_token'])) {
            throw new PublishException('Google did not grant offline access. Reconnect the Business Profile.', retryable: false);
        }

        return $session;
    }

    public function pages(string $token): array
    {
        $client = $this->client()->withToken($token);
        $locations = [];
        foreach ($this->listRecords($client, self::ADMIN.'accounts', 'accounts', ['pageSize' => 20]) as $account) {
            if (! preg_match('~\Aaccounts/([0-9]{1,25})\z~', $account['name'] ?? '', $accountId)) {
                continue;
            }
            $query = ['readMask' => 'name,title,storefrontAddress,languageCode', 'pageSize' => 100];
            foreach ($this->listRecords($client, self::INFORMATION.$account['name'].'/locations', 'locations', $query) as $location) {
                if (! preg_match('~\Alocations/([0-9]{1,25})\z~', $location['name'] ?? '', $locationId) || ! is_string($location['title'] ?? null)) {
                    continue;
                }
                $id = $accountId[1].'-'.$locationId[1];
                $address = $location['storefrontAddress'] ?? [];
                $locations[$id] = [
                    'id' => $id, 'name' => mb_substr($location['title'], 0, 255),
                    'address' => implode(', ', array_filter([$address['addressLines'][0] ?? null, $address['locality'] ?? null, $address['regionCode'] ?? null], 'is_string')),
                    'language' => $location['languageCode'] ?? null,
                ];
            }
        }

        return array_values($locations);
    }

    public function pageCredentials(array $credentials, array $page): array
    {
        return ['account_id' => $page['id'], 'handle' => $page['name'], 'provider_data' => ['language' => $page['language']]] + $credentials;
    }

    public function settings(array $settings): array
    {
        return Validator::make(['settings' => $settings], [
            'settings.topicType' => ['nullable', 'in:STANDARD,EVENT,OFFER'],
            'settings.callToActionType' => ['nullable', 'in:NONE,BOOK,ORDER,SHOP,LEARN_MORE,SIGN_UP,CALL'],
            'settings.callToActionUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.eventTitle' => ['nullable', 'string', 'max:255'],
            'settings.eventStartDate' => ['nullable', 'date_format:Y-m-d'],
            'settings.eventEndDate' => ['nullable', 'date_format:Y-m-d'],
            'settings.eventStartTime' => ['nullable', 'date_format:H:i'],
            'settings.eventEndTime' => ['nullable', 'date_format:H:i'],
            'settings.offerCouponCode' => ['nullable', 'string', 'max:255'],
            'settings.offerRedeemUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'settings.offerTerms' => ['nullable', 'string', 'max:5000'],
            'settings.photoUrl' => ['nullable', 'url:https', 'max:2048'],
        ])->validate()['settings'] ?? [];
    }

    public function publishSettingsError(array $settings): ?string
    {
        $topic = $settings['topicType'] ?? 'STANDARD';
        $action = $settings['callToActionType'] ?? 'NONE';
        if ($topic !== 'OFFER' && ! in_array($action, ['NONE', 'CALL'], true) && empty($settings['callToActionUrl'])) {
            return 'Enter a URL for the call to action.';
        }
        if ($topic === 'STANDARD') {
            return null;
        }
        if (empty($settings['eventTitle']) || empty($settings['eventStartDate']) || empty($settings['eventEndDate'])) {
            return 'Enter a title, start date and end date for the event or offer.';
        }
        $start = $settings['eventStartDate'].' '.($settings['eventStartTime'] ?? '00:00');
        $end = $settings['eventEndDate'].' '.($settings['eventEndTime'] ?? '23:59');

        return $start > $end ? 'The end date and time must follow the start.' : null;
    }

    public function publish(Post $post): array
    {
        if (! preg_match('/\A([0-9]{1,25})-([0-9]{1,25})\z/', $post->connection->account_id, $location)) {
            throw new PublishException('Reconnect and choose a Google Business Profile location.', retryable: false);
        }
        $settings = $post->provider_settings ?? [];
        $error = $this->publishSettingsError($settings);
        if ($error !== null) {
            throw new PublishException($error, retryable: false);
        }
        $client = $this->client()->withToken($this->refreshableToken($post, $this->renew(...)));
        $parent = 'accounts/'.$location[1].'/locations/'.$location[2].'/localPosts';
        $response = $post->release_id === null
            ? $this->write($post, fn () => $client->post(self::POSTS.$parent, $this->payload($post, $settings)))
            : $client->get(self::POSTS.$parent.'/'.rawurlencode($post->release_id));
        if (! $response->successful()) {
            throw new PublishException('Google could not check the accepted post. Check the Business Profile location.',
                retryable: $response->serverError() || in_array($response->status(), [404, 429], true));
        }
        $name = $response->json('name');
        if (! is_string($name) || ! preg_match('~\A'.preg_quote($parent, '~').'/([A-Za-z0-9_-]{1,128})\z~', $name, $receipt)
            || ($post->release_id !== null && $post->release_id !== $receipt[1])) {
            throw new PublishException('Google did not return a usable post receipt. Check the Business Profile location.', retryable: false);
        }
        if ($post->release_id === null && $this->writeClaim($post)->whereNull('release_id')->update(['release_id' => $receipt[1]]) !== 1) {
            throw new PublishException('The publishing attempt changed while Google created the post.', retryable: false);
        }

        $state = $response->json('state');
        if ($state === 'REJECTED') {
            throw new PublishException('Google rejected this Business Profile post. Check the content in Google.', retryable: false);
        }
        if (! in_array($state, ['LIVE', 'RECURRING'], true)) {
            throw new PublishException('Google is processing this Business Profile post. Retry the saved post to check its status.');
        }
        $url = $response->json('searchUrl');
        $link = is_string($url) && strlen($url) <= 255
            && preg_match('~\Ahttps://(?:(?:[a-z0-9-]+\.)?google\.com|g\.page|posts\.gle)/~i', $url)
            && filter_var($url, FILTER_VALIDATE_URL);

        return ['id' => $receipt[1], 'url' => $link ? $url : null];
    }

    private function payload(Post $post, array $settings): array
    {
        $language = $post->connection->provider_data['language'] ?? '';
        $topic = $settings['topicType'] ?? 'STANDARD';
        $payload = [
            'languageCode' => is_string($language) && preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $language) ? $language : 'en-US',
            'summary' => $post->content, 'topicType' => $topic,
        ];
        $action = $settings['callToActionType'] ?? 'NONE';
        if ($topic !== 'OFFER' && $action !== 'NONE') {
            $payload['callToAction'] = ['actionType' => $action] + ($action === 'CALL' ? [] : ['url' => $settings['callToActionUrl']]);
        }
        if ($topic !== 'STANDARD') {
            $payload['event'] = ['title' => $settings['eventTitle'], 'schedule' => [
                'startDate' => $this->eventDate($settings['eventStartDate']), 'endDate' => $this->eventDate($settings['eventEndDate']),
                'startTime' => $this->eventTime($settings['eventStartTime'] ?? '00:00'), 'endTime' => $this->eventTime($settings['eventEndTime'] ?? '23:59'),
            ]];
        }
        if ($topic === 'OFFER') {
            $payload['offer'] = (object) array_filter([
                'couponCode' => $settings['offerCouponCode'] ?? null, 'redeemOnlineUrl' => $settings['offerRedeemUrl'] ?? null,
                'termsConditions' => $settings['offerTerms'] ?? null,
            ], static fn ($value) => $value !== null && $value !== '');
        }
        if (! empty($settings['photoUrl'])) {
            $payload['media'] = [['mediaFormat' => 'PHOTO', 'sourceUrl' => $settings['photoUrl']]];
        }

        return $payload;
    }

    private function eventDate(string $date): array
    {
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return compact('year', 'month', 'day');
    }

    private function eventTime(string $time): array
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return compact('hours', 'minutes');
    }

    private function listRecords(PendingRequest $client, string $url, string $key, array $query): iterable
    {
        $seen = [];
        do {
            $response = $client->get($url, $query);
            if (! $response->successful()) {
                throw new PublishException('Google could not load business '.$key.'. Check API approval and access permissions.');
            }
            $records = $response->json($key) ?? [];
            if (! is_array($records)) {
                throw new PublishException('Google returned an invalid list of business '.$key.'.');
            }
            foreach ($records as $record) {
                if (is_array($record)) {
                    yield $record;
                }
            }
            $token = $response->json('nextPageToken');
            if (! is_string($token) || $token === '' || isset($seen[$token])) {
                break;
            }
            $seen[$token] = true;
            $query['pageToken'] = $token;
        } while (count($seen) < 10);
    }

    protected function renew(string $refresh): array
    {
        return $this->tokenSession($this->exchange([
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh,
        ]));
    }

    private function exchange(array $form): Response
    {
        return $this->client()->asForm()->post('https://oauth2.googleapis.com/token', $form + [
            'client_id' => config('postiz.google_gmb_client_id'), 'client_secret' => config('postiz.google_gmb_client_secret'),
        ]);
    }
}
