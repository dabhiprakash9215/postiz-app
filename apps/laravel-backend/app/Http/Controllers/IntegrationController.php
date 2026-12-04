<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Organization;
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
use App\Social\TikTokBusiness;
use App\Social\Whop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        $integrations = $this->available($request)->with('customer')->orderBy('created_at')->get();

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

    public function providerFunction(Request $request, Pinterest $pinterest, Whop $whop, TikTokBusiness $tiktokBusiness): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'in:boards,companies,experiences,musicSearch,locationSearch'], 'id' => ['required', 'uuid'],
            'data.id' => ['required_if:name,experiences', 'nullable', 'string', 'regex:/\Abiz_[a-zA-Z0-9_-]{1,120}\z/'],
            'data.genre' => ['nullable', 'string', 'max:64'],
            'data.q' => ['nullable', 'string', 'max:120'],
        ]);
        $provider = match ($data['name']) {
            'boards' => 'pinterest',
            'musicSearch', 'locationSearch' => 'tiktok-business',
            default => 'whop',
        };
        $channel = $this->available($request)->where('provider', $provider)->where('disabled', false)->findOrFail($data['id']);
        try {
            $items = match ($data['name']) {
                'boards' => $pinterest->boards($channel),
                'companies' => $whop->companies($channel),
                'experiences' => $whop->experiences($channel, $data['data']['id']),
                'musicSearch' => $tiktokBusiness->musicSearch($channel, $data['data']['genre'] ?? null),
                'locationSearch' => $tiktokBusiness->locationSearch($channel, (string) ($data['data']['q'] ?? '')),
            };

            return response()->json($items)->header('Cache-Control', 'private, no-store');
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach '.$channel->provider.'. Try again later.'], 502);
        } catch (PublishException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $channel = $this->available($request)->with('customer')->findOrFail($id);

        return response()->json($this->channel($channel));
    }

    public function customers(Request $request): JsonResponse
    {
        $organization = $request->attributes->get('organization')->id;
        $customers = Customer::query()->where('organization_id', $organization)->orderBy('name')->get();

        return response()->json($customers->map(static fn (Customer $customer) => [
            'id' => $customer->id,
            'name' => $customer->name,
        ])->values()->all());
    }

    public function updateCustomerName(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $customer = Customer::query()->where('organization_id', $organization)->findOrFail($id);
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $customer->update(['name' => trim($data['name'])]);

        return response()->json(['id' => $customer->id, 'name' => $customer->name]);
    }

    public function updateGroup(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $channel = $this->connections($request)->findOrFail($id);
        $data = $request->validate(['group' => ['nullable', 'string', 'max:120']]);
        $channel->update(['group_name' => $data['group'] ?: null]);

        return response()->json($this->channel($channel->fresh('customer')));
    }

    public function updateOnCustomerName(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $organization = $request->attributes->get('organization')->id;
        $channel = $this->connections($request)->findOrFail($id);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:255']]);
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            $channel->update(['customer_id' => null]);
        } else {
            $customer = Customer::query()->firstOrCreate([
                'organization_id' => $organization,
                'name' => $name,
            ]);
            $channel->update(['customer_id' => $customer->id]);
        }

        return response()->json($this->channel($channel->fresh('customer')));
    }

    public function updateCustomName(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $channel = $this->connections($request)->findOrFail($id);
        $data = $request->validate(['name' => ['nullable', 'string', 'max:255']]);
        $channel->update(['custom_name' => filled($data['name'] ?? null) ? trim((string) $data['name']) : null]);

        return response()->json($this->channel($channel->fresh('customer')));
    }

    public function updateNickname(Request $request, string $id): JsonResponse
    {
        return $this->updateCustomName($request, $id);
    }

    public function updateSettings(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $channel = $this->connections($request)->findOrFail($id);
        $data = $request->validate(['additionalSettings' => ['required', 'string', 'max:10000']]);
        $decoded = json_decode($data['additionalSettings'], true);
        abort_unless(is_array($decoded), 422, 'additionalSettings must be a JSON array.');
        $channel->update(['additional_settings' => $decoded]);

        return response()->json($this->channel($channel->fresh('customer')));
    }

    public function updateTime(Request $request, string $id): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $channel = $this->connections($request)->findOrFail($id);
        $data = $request->validate([
            'time' => ['required', 'array', 'max:48'],
            'time.*.time' => ['required', 'integer', 'min:0', 'max:1439'],
        ]);
        $channel->update(['posting_times' => array_values($data['time'])]);

        return response()->json($this->channel($channel->fresh('customer')));
    }

    public function disable(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $channel = $this->connections($request)->findOrFail($data['id']);
        $channel->update(['disabled' => true]);

        return response()->json(['id' => $channel->id, 'disabled' => true]);
    }

    public function enable(Request $request): JsonResponse
    {
        abort_unless(MembershipPolicy::mayManageTeam($request->attributes->get('membership')), 403);
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $channel = $this->connections($request)->findOrFail($data['id']);
        $channel->update(['disabled' => false]);

        return response()->json(['id' => $channel->id, 'disabled' => false]);
    }

    public function mentions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'query' => ['required', 'string', 'min:1', 'max:120'],
        ]);
        $channel = $this->available($request)->findOrFail($data['id']);
        $q = ltrim(trim($data['query']), '@');
        if ($q === '' || ! $channel->access_token) {
            return response()->json([]);
        }

        try {
            if ($channel->provider === 'bluesky') {
                $res = Http::acceptJson()->connectTimeout(4)->timeout(10)
                    ->get('https://public.api.bsky.app/xrpc/app.bsky.actor.searchActorsTypeahead', ['q' => $q, 'limit' => 10]);

                return response()->json(collect($res->json('actors', []))->map(static fn (array $actor) => [
                    'id' => $actor['did'] ?? $actor['handle'],
                    'label' => $actor['displayName'] ?? $actor['handle'],
                    'username' => '@'.($actor['handle'] ?? ''),
                    'image' => $actor['avatar'] ?? '',
                ])->values()->all());
            }

            if ($channel->provider === 'x') {
                $res = Http::withToken((string) $channel->access_token)->acceptJson()->connectTimeout(4)->timeout(10)
                    ->get('https://api.x.com/2/users/by/username/'.rawurlencode($q), ['user.fields' => 'profile_image_url']);
                $u = $res->json('data');

                return response()->json(is_array($u) ? [[
                    'id' => $u['id'] ?? '',
                    'label' => $u['name'] ?? $q,
                    'username' => '@'.($u['username'] ?? $q),
                    'image' => $u['profile_image_url'] ?? '',
                ]] : []);
            }
        } catch (ConnectionException) {
            return response()->json([]);
        }

        return response()->json([]);
    }

    public function telegramUpdates(Request $request): JsonResponse
    {
        $data = $request->validate([
            'word' => ['required', 'string', 'min:1', 'max:255'],
            'id' => ['nullable', 'uuid'],
        ]);
        $token = config('postiz.telegram_bot_token');
        if (! empty($data['id'])) {
            $channel = $this->connections($request)->where('provider', 'telegram')->find($data['id']);
            if ($channel?->access_token) {
                $token = $channel->access_token;
            }
        }
        abort_unless(filled($token), 422, 'Telegram bot token is not configured.');

        try {
            $res = Http::acceptJson()->connectTimeout(4)->timeout(10)
                ->get('https://api.telegram.org/bot'.$token.'/getUpdates');
        } catch (ConnectionException) {
            return response()->json(['chats' => []]);
        }

        $needle = mb_strtolower(trim($data['word']));
        $chats = collect($res->json('result', []))
            ->map(static function (array $update): ?array {
                $chat = $update['message']['chat'] ?? $update['channel_post']['chat'] ?? $update['my_chat_member']['chat'] ?? null;

                return is_array($chat) && isset($chat['id']) ? $chat : null;
            })
            ->filter()
            ->unique('id')
            ->filter(static function (array $chat) use ($needle): bool {
                $haystack = mb_strtolower(($chat['title'] ?? '').' '.($chat['username'] ?? '').' '.($chat['id'] ?? ''));

                return str_contains($haystack, $needle);
            })
            ->map(static fn (array $chat) => [
                'id' => (string) $chat['id'],
                'title' => $chat['title'] ?? $chat['username'] ?? (string) $chat['id'],
                'type' => $chat['type'] ?? 'group',
            ])
            ->values()
            ->all();

        return response()->json(['chats' => $chats]);
    }

    public function moltbookRegister(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:1000'],
        ]);
        try {
            $res = Http::acceptJson()->connectTimeout(5)->timeout(15)
                ->post('https://www.moltbook.com/api/v1/agents/register', $data);
        } catch (ConnectionException) {
            return response()->json(['error' => 'Could not reach Moltbook.'], 502);
        }
        $agent = $res->json('agent', $res->json());

        return response()->json([
            'apiKey' => $agent['api_key'] ?? null,
            'claimUrl' => $agent['claim_url'] ?? null,
            'verificationCode' => $agent['verification_code'] ?? null,
        ], $res->successful() ? 200 : 502);
    }

    public function moltbookStatus(Request $request): JsonResponse
    {
        $data = $request->validate(['apiKey' => ['required', 'string', 'max:512']]);
        try {
            $res = Http::withToken($data['apiKey'])->acceptJson()->connectTimeout(5)->timeout(15)
                ->get('https://www.moltbook.com/api/v1/agents/status');
        } catch (ConnectionException) {
            return response()->json(['claimed' => false]);
        }

        return response()->json(['claimed' => $res->json('status') === 'claimed']);
    }

    public function getConnectLink(string $token): JsonResponse
    {
        $payload = Cache::get('postiz:connect-link:'.$token);
        abort_unless(is_array($payload) && ! empty($payload['organization_id']), 404, 'Connection link expired');

        return response()->json([
            'valid' => true,
            'provider' => $payload['provider'] ?? null,
            'organizationName' => Organization::query()->find($payload['organization_id'])?->name,
        ]);
    }

    public function startConnectLink(string $token, DirectChannels $directChannels): JsonResponse
    {
        $payload = Cache::get('postiz:connect-link:'.$token);
        abort_unless(is_array($payload) && ! empty($payload['organization_id']), 404, 'This connection link expired, please ask for a new one');
        abort_unless(app(\App\Services\Billing\RazorpayBilling::class)->allows($payload['organization_id']), 402, 'This workspace needs an active Socialite plan.');
        $provider = $payload['provider'] ?? null;
        $channel = is_string($provider) ? $directChannels->find($provider) : null;
        abort_unless($channel instanceof OAuthChannel && $channel->enabled(), 400, 'Provider unavailable');

        $state = bin2hex(random_bytes(32));
        Cache::put($this->directKey($provider, $state), [
            'user_id' => $payload['user_id'] ?? null,
            'organization_id' => $payload['organization_id'],
        ], now()->addMinutes(10));

        return response()->json(['url' => $channel->authorizationUrl($state), 'state' => $state]);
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
            'page' => ['required_without_all:id,pages', 'nullable', 'regex:/\A[0-9]{1,30}\z/'],
            'id' => ['required_without_all:page,pages', 'nullable', 'regex:/\A[a-zA-Z0-9-]{1,64}\z/'],
            'pages' => ['required_without_all:page,id', 'nullable', 'array', 'min:1', 'max:50'],
            'pages.*' => ['required', 'regex:/\A[a-zA-Z0-9-]{1,64}\z/'],
        ]);
        $selectedIds = ! empty($data['pages'])
            ? array_values(array_unique($data['pages']))
            : [$data['page'] ?? $data['id']];

        $key = $this->pageKey($selection);
        $connected = Cache::lock($key.':lock', 10)->get(function () use ($key, $request, $selectedIds, $directChannels): array {
            $pending = Cache::get($key);
            if (! $pending || $pending['identity'] !== $this->identity($request) || ! isset($pending['provider'], $pending['configuration'])) {
                return [];
            }
            $adapter = $directChannels->find($pending['provider']);
            [$credentials, $pages] = Crypt::decrypt($pending['configuration']);
            if (! $adapter instanceof PageOAuth || ! $adapter->enabled()) {
                return [];
            }
            foreach ($selectedIds as $selected) {
                if (! isset($pages[$selected])) {
                    return [];
                }
            }
            $channels = DB::transaction(fn () => array_map(
                fn ($selected) => $this->saveDirectConnection($request, $pending['provider'], $adapter->pageCredentials($credentials, $pages[$selected])),
                $selectedIds,
            ));
            Cache::forget($key);

            return $channels;
        });
        abort_if($connected === [], 422, 'Select a Page from the current authorization.');

        return response()->json([
            'id' => $connected[0]->id,
            'connectedIds' => array_map(static fn (SocialConnection $channel) => $channel->id, $connected),
            'inBetweenSteps' => false,
            'dashboardOnly' => true,
        ])->header('Cache-Control', 'private, no-store');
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

    public function facebookDataDeletion(Request $request): JsonResponse
    {
        $signedRequest = (string) $request->input('signed_request', '');
        $secret = (string) config('postiz.facebook_app_secret', '');

        if ($signedRequest === '' || $secret === '' || ! str_contains($signedRequest, '.')) {
            return response()->json(['error' => 'Invalid signed_request'], 400);
        }

        [$encodedSig, $encodedPayload] = explode('.', $signedRequest, 2);
        $sig = base64_decode(strtr($encodedSig, '-_', '+/'), true);
        $rawPayload = base64_decode(strtr($encodedPayload, '-_', '+/'), true);

        if ($sig === false || $rawPayload === false) {
            return response()->json(['error' => 'Malformed signed_request'], 400);
        }

        $expectedSig = hash_hmac('sha256', $encodedPayload, $secret, true);
        if (! hash_equals($expectedSig, $sig)) {
            return response()->json(['error' => 'Invalid signature'], 403);
        }

        $data = json_decode($rawPayload, true);
        if (! is_array($data) || strtoupper((string) ($data['algorithm'] ?? '')) !== 'HMAC-SHA256' || empty($data['user_id'])) {
            return response()->json(['error' => 'Invalid payload'], 400);
        }

        $fbUserId = (string) $data['user_id'];

        SocialConnection::whereIn('provider', ['facebook', 'instagram'])
            ->where(function (Builder $query) use ($fbUserId): void {
                $query->where('account_id', $fbUserId)
                    ->orWhere('provider_data->user_id', $fbUserId);
            })
            ->delete();

        $code = 'fb_del_'.substr(hash('sha256', $fbUserId.'|'.now()->timestamp), 0, 12);
        $frontendUrl = rtrim((string) config('postiz.frontend_url', 'http://localhost:4200'), '/');

        return response()->json([
            'url' => $frontendUrl.'/data-deletion?code='.$code,
            'confirmation_code' => $code,
        ]);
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

        $analyticsProviders = [
            'bluesky', 'facebook', 'instagram', 'instagram-standalone', 'threads',
            'linkedin-page', 'pinterest', 'youtube', 'gmb', 'tiktok-business', 'tiktok', 'x',
        ];

        return [
            'id' => $channel->id,
            'internalId' => $channel->account_id,
            'name' => $channel->custom_name ?: $channel->handle,
            'originalName' => $channel->handle,
            'customName' => $channel->custom_name,
            'display' => $channel->custom_name ?: $channel->handle,
            'group' => $channel->group_name,
            'customer' => $channel->relationLoaded('customer') && $channel->customer
                ? ['id' => $channel->customer->id, 'name' => $channel->customer->name]
                : null,
            'identifier' => $channel->provider,
            'providerIdentifier' => $channel->provider,
            'analyticsSupported' => in_array($channel->provider, $analyticsProviders, true),
            'picture' => $channel->provider_data['profile_image'] ?? '/no-picture.jpg',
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
            'time' => $channel->posting_times ?? [],
            'additionalSettings' => json_encode($channel->additional_settings ?? []),
        ];
    }
}
