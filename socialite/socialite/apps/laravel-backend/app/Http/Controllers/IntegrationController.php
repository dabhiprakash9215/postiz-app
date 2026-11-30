<?php

namespace App\Http\Controllers;

use App\Models\SocialConnection;
use App\Policies\MembershipPolicy;
use App\Social\MarkdownPublisher;
use App\Social\Bluesky;
use App\Social\BlueskyException;
use App\Social\DirectChannels;
use App\Social\InstagramStandalone;
use App\Social\LinkedIn;
use App\Social\OAuthChannel;
use App\Social\PageOAuth;
use App\Social\Pinterest;
use App\Social\Mastodon;
use App\Social\PublishException;
use App\Social\Threads;
use App\Social\TikTok;
use App\Social\Whop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class IntegrationController
{
    public function catalog(Mastodon $mastodon, DirectChannels $directChannels): JsonResponse
    {
        $providers = [[
            'name' => 'Bluesky',
            'identifier' => 'bluesky',
            'editor' => 'normal',
            'isExternal' => false,
            'isWeb3' => false,
            'isChromeExtension' => false,
            'customFields' => $this->fields(),
        ]];
        if ($mastodon->origin()) {
            $providers[] = ['name' => 'Mastodon', 'identifier' => 'mastodon', 'editor' => 'normal', 'isExternal' => false, 'isWeb3' => false];
        }

        foreach (DirectChannels::identifiers() as $identifier) {
            $provider = $directChannels->find($identifier);
            if (! $provider->enabled()) {
                continue;
            }
            $fields = $provider->fields();
            $providers[] = [
                'name' => $provider->name(), 'identifier' => $identifier, 'editor' => $provider instanceof MarkdownPublisher ? 'markdown' : 'normal',
                'isExternal' => false, 'isWeb3' => false, 'isChromeExtension' => false,
                ...($fields !== [] ? ['customFields' => $fields] : []),
            ];
        }

        return response()->json(['social' => $providers, 'article' => []]);
    }

    public function index(Request $request): JsonResponse
    {
        $integrations = $this->available($request)->orderBy('created_at')->get();

        return response()->json(['integrations' => $integrations->map(fn (SocialConnection $channel) => $this->channel($channel))]);
    }

    public function publicIndex(Request $request): JsonResponse
    {
        $connections = $this->available($request)->orderBy('created_at')->get();

        return response()->json($connections->map(fn (SocialConnection $channel) => [
            'id' => $channel->id, 'name' => $channel->handle, 'identifier' => $channel->provider,
            'disabled' => $channel->disabled, 'profile' => $channel->handle, 'picture' => '/no-picture.jpg',
        ]));
    }

    public function providerFunction(Request $request, Pinterest $pinterest, Whop $whop): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'in:boards,companies,experiences'], 'id' => ['required', 'uuid'],
            'data.id' => ['required_if:name,experiences', 'nullable', 'string', 'regex:/\Abiz_[a-zA-Z0-9_-]{1,120}\z/'],
        ]);
        $provider = $data['name'] === 'boards' ? 'pinterest' : 'whop';
        $channel = $this->available($request)->where('provider', $provider)->where('disabled', false)->findOrFail($data['id']);
        try {
            $items = match ($data['name']) {
                'boards' => $pinterest->boards($channel),
                'companies' => $whop->companies($channel),
                'experiences' => $whop->experiences($channel, $data['data']['id']),
            };

            return response()->json($items)->header('Cache-Control', 'private, no-store');
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach '.($provider === 'pinterest' ? 'Pinterest' : 'Whop').'. Try again later.'], 502);
        } catch (PublishException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $channel = $this->available($request)->findOrFail($id);

        return response()->json($this->channel($channel));
    }

    public function begin(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $token = bin2hex(random_bytes(32));
        Cache::put($this->key($token), $this->identity($request), now()->addMinutes(10));

        return response()->json(['url' => $token, 'directConnect' => true])->header('Cache-Control', 'private, no-store');
    }

    public function connect(Request $request, Bluesky $bluesky): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate([
            'state' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
            'identifier' => ['required', 'string', 'max:254'],
            'password' => ['required', 'regex:/\A[a-zA-Z0-9]{4}(?:-[a-zA-Z0-9]{4}){3}\z/'],
        ], ['password.regex' => 'Enter a Bluesky app password.']);

        $key = $this->key($data['state']);
        $allowed = Cache::lock($key.':lock', 10)->get(function () use ($key, $request): bool {
            if (Cache::get($key) !== $this->identity($request)) {
                return false;
            }
            Cache::forget($key);

            return true;
        });
        abort_unless($allowed, 400, 'Invalid or expired state. Start the connection again.');

        try {
            $session = $bluesky->signIn($data['identifier'], $data['password']);
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach Bluesky. Try again later.'], 502);
        } catch (BlueskyException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $organization = $request->attributes->get('membership')->organization_id;
        $channel = SocialConnection::query()->updateOrCreate([
            'organization_id' => $organization,
            'provider' => 'bluesky',
            'account_id' => $session['did'],
        ], $bluesky->sessionAttributes($session) + [
            'handle' => $session['handle'], 'app_password' => $data['password'], 'disabled' => false, 'refresh_needed' => false,
            'credential_version' => (string) Str::uuid(),
        ]);

        return response()->json(['id' => $channel->id, 'inBetweenSteps' => false])->header('Cache-Control', 'private, no-store');
    }

    public function disconnect(Request $request, TikTok $tiktok): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $channel = $this->connections($request)->findOrFail($data['id']);
        $tiktokToken = $channel->provider === 'tiktok' ? $channel->access_token : null;
        $channel->update([
            'app_password' => null, 'access_token' => null, 'refresh_token' => null,
            'access_expires_at' => null, 'pds_endpoint' => null, 'provider_data' => null, 'disabled' => true,
            'credential_version' => (string) Str::uuid(),
        ]);

        $result = ['id' => $channel->id];
        if ($tiktokToken !== null) {
            try {
                $result['providerRevoked'] = $tiktok->revoke($tiktokToken);
            } catch (ConnectionException) {
                $result['providerRevoked'] = false;
            }
        }

        return response()->json($result);
    }

    public function beginDirect(Request $request, DirectChannels $directChannels, string $provider): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $adapter = $directChannels->find($provider);
        abort_unless($adapter?->enabled(), 404);
        $state = bin2hex(random_bytes(32));
        Cache::put($this->directKey($provider, $state), $this->identity($request), now()->addMinutes(10));

        $oauth = $adapter instanceof OAuthChannel;

        return response()->json(['url' => $oauth ? $adapter->authorizationUrl($state) : $state, 'directConnect' => ! $oauth])
            ->header('Cache-Control', 'private, no-store');
    }

    public function connectDirect(Request $request, DirectChannels $directChannels, string $provider): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $adapter = $directChannels->find($provider);
        abort_unless($adapter?->enabled(), 404);
        $data = $request->validate(['state' => ['required', 'regex:/\A[a-f0-9]{64}\z/']] + $adapter->rules());
        $key = $this->directKey($provider, $data['state']);
        $allowed = Cache::lock($key.':lock', 10)->get(function () use ($key, $request): bool {
            if (Cache::get($key) !== $this->identity($request)) {
                return false;
            }
            Cache::forget($key);

            return true;
        });
        abort_unless($allowed, 400, 'Invalid or expired state. Start the connection again.');

        try {
            $credentials = $adapter->connect($data);
            if ($adapter instanceof PageOAuth) {
                $pages = $adapter->pages($credentials['access_token']);
                if ($pages === []) {
                    return response()->json(['message' => $adapter->name().' returned no Pages with publishing permissions.'], 422);
                }
                $selection = bin2hex(random_bytes(32));
                Cache::put($this->pageKey($selection), [
                    'identity' => $this->identity($request), 'provider' => $provider,
                    'configuration' => Crypt::encrypt([$credentials, array_column($pages, null, 'id')]),
                ], now()->addMinutes(10));

                $choices = array_map(static fn (array $page) => Arr::only($page, ['id', 'pageId', 'name', 'username', 'picture', 'primary', 'address']), $pages);

                return response()->json(['id' => $selection, 'inBetweenSteps' => true, 'pages' => $choices, 'dashboardOnly' => true])
                    ->header('Cache-Control', 'private, no-store');
            }
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach '.$adapter->name().'. Try again later.'], 502);
        } catch (PublishException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $channel = $this->saveDirectConnection($request, $provider, $credentials);

        return response()->json(['id' => $channel->id, 'inBetweenSteps' => false, 'dashboardOnly' => $adapter instanceof OAuthChannel])
            ->header('Cache-Control', 'private, no-store');
    }

    public function finishPage(Request $request, DirectChannels $directChannels, string $selection): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate([
            'page' => ['required_without:id', 'nullable', 'regex:/\A[0-9]{1,30}\z/'],
            'id' => ['required_without:page', 'nullable', 'regex:/\A[a-zA-Z0-9-]{1,64}\z/'],
        ]);
        $selected = $data['page'] ?? $data['id'];
        $key = $this->pageKey($selection);
        $channel = Cache::lock($key.':lock', 10)->get(function () use ($key, $request, $selected, $directChannels): ?SocialConnection {
            $pending = Cache::get($key);
            if (! $pending || $pending['identity'] !== $this->identity($request) || ! isset($pending['provider'], $pending['configuration'])) {
                return null;
            }
            $adapter = $directChannels->find($pending['provider']);
            [$credentials, $pages] = Crypt::decrypt($pending['configuration']);
            if (! $adapter instanceof PageOAuth || ! $adapter->enabled() || ! isset($pages[$selected])) {
                return null;
            }
            $channel = $this->saveDirectConnection($request, $pending['provider'], $adapter->pageCredentials($credentials, $pages[$selected]));
            Cache::forget($key);

            return $channel;
        });
        abort_unless($channel, 422, 'Select a Page from the current authorization.');

        return response()->json(['id' => $channel->id, 'inBetweenSteps' => false, 'dashboardOnly' => true])
            ->header('Cache-Control', 'private, no-store');
    }

    private function saveDirectConnection(Request $request, string $provider, array $credentials): SocialConnection
    {
        return SocialConnection::query()->updateOrCreate([
            'organization_id' => $request->attributes->get('organization')->id,
            'provider' => $provider, 'account_id' => $credentials['account_id'],
        ], $credentials + ['disabled' => false, 'refresh_needed' => false, 'publish_blocked_until' => null, 'credential_version' => (string) Str::uuid()]);
    }

    private function pageKey(string $selection): string
    {
        return 'postiz:oauth-page-selection:'.hash('sha256', $selection);
    }

    public function beginMastodon(Request $request, Mastodon $mastodon): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $origin = $mastodon->origin();
        abort_unless($origin, 404, 'Mastodon is not configured.');
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $key = 'postiz:mastodon:'.hash('sha256', $state);
        Cache::put($key, ['identity' => $this->identity($request), 'origin' => $origin, 'verifier' => $verifier], now()->addMinutes(10));

        return response()->json(['url' => $mastodon->authorizationUrl($origin, $state, $verifier)])->header('Cache-Control', 'private, no-store');
    }

    public function connectMastodon(Request $request, Mastodon $mastodon): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['code' => ['required', 'string', 'max:1024'], 'state' => ['required', 'regex:/\A[a-f0-9]{64}\z/']]);
        $origin = $mastodon->origin();
        abort_unless($origin, 404, 'Mastodon is not configured.');
        $key = 'postiz:mastodon:'.hash('sha256', $data['state']);
        $verifier = Cache::lock($key.':lock', 10)->get(function () use ($key, $request, $origin): ?string {
            $record = Cache::get($key);
            if (! $record || $record['identity'] !== $this->identity($request) || $record['origin'] !== $origin) {
                return null;
            }
            Cache::forget($key);

            return $record['verifier'];
        });
        abort_unless($verifier, 400, 'Mastodon authorization expired. Connect the account again.');

        try {
            $account = $mastodon->connect($origin, $data['code'], $verifier);
        } catch (ConnectionException|PublishException) {
            return response()->json(['message' => 'Could not connect to Mastodon. Start the authorization again.'], 502);
        }

        $channel = SocialConnection::query()->updateOrCreate([
            'organization_id' => $request->attributes->get('organization')->id,
            'provider' => 'mastodon', 'account_id' => $account['account_id'],
        ], [
            'handle' => $account['handle'], 'access_token' => $account['access_token'], 'service_origin' => $origin,
            'disabled' => false, 'refresh_needed' => false, 'credential_version' => (string) Str::uuid(),
        ]);

        return response()->json(['id' => $channel->id, 'inBetweenSteps' => false])->header('Cache-Control', 'private, no-store');
    }

    private function connections(Request $request): Builder
    {
        return SocialConnection::query()->where('organization_id', $request->attributes->get('organization')->id);
    }

    private function available(Request $request): Builder
    {
        return $this->connections($request)->connected();
    }

    private function key(string $token): string
    {
        return 'postiz:bluesky:'.hash('sha256', $token);
    }

    private function directKey(string $provider, string $state): string
    {
        return 'postiz:direct:'.$provider.':'.hash('sha256', $state);
    }

    private function identity(Request $request): array
    {
        return [$request->user()->id, $request->attributes->get('membership')->organization_id];
    }

    private function fields(): array
    {
        return [
            ['key' => 'identifier', 'label' => 'Bluesky handle', 'validation' => '/^.+$/', 'type' => 'text'],
            [
                'key' => 'password', 'label' => 'App password',
                'validation' => '/^[a-zA-Z0-9]{4}(?:-[a-zA-Z0-9]{4}){3}$/', 'type' => 'password',
                'hint' => 'Create an app password in Bluesky settings.',
            ],
        ];
    }

    private function channel(SocialConnection $channel): array
    {
        $bluesky = $channel->provider === 'bluesky';
        $direct = app(DirectChannels::class)->find($channel->provider);

        return [
            'id' => $channel->id,
            'internalId' => $channel->account_id,
            'name' => $channel->handle,
            'originalName' => $channel->handle,
            'display' => $channel->handle,
            'identifier' => $channel->provider,
            'providerIdentifier' => $channel->provider,
            'analyticsSupported' => $bluesky,
            'picture' => '/no-picture.jpg',
            'editor' => $direct instanceof MarkdownPublisher ? 'markdown' : 'normal',
            'disabled' => $channel->disabled,
            'inBetweenSteps' => false,
            'refreshNeeded' => $channel->refresh_needed || (($direct instanceof Threads || $direct instanceof InstagramStandalone) && $channel->access_expires_at?->isPast())
                || ($direct instanceof LinkedIn && ! $channel->getRawOriginal('refresh_token') && $channel->access_expires_at?->lte(now()->addMinute())),
            'isCustomFields' => $bluesky,
            ...($bluesky ? ['customFields' => $this->fields()] : []),
            'isChromeExtension' => false,
            'fixedPublishChannel' => $direct !== null,
            'allowsAttachments' => $direct?->supportsAttachments() !== false,
            'stripLinks' => false,
            'type' => 'social',
            'time' => [],
            'additionalSettings' => '[]',
        ];
    }
}
