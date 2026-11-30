<?php

namespace App\Http\Controllers;

use App\Auth\AuthCookies;
use App\Auth\EmailChallenges;
use App\Auth\OrganizationInvites;
use App\Auth\SessionTokens;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class AuthController
{
    public function __construct(
        private AuthCookies $cookies,
        private SessionTokens $sessions,
        private EmailChallenges $challenges,
        private OrganizationInvites $invites,
    ) {}

    public function canRegister(): Response
    {
        return response()->json(['register' => $this->registrationOpen()]);
    }

    public function oauthRedirect(string $provider): Response
    {
        if (strtoupper($provider) !== 'GOOGLE') {
            return response('Unsupported OAuth provider', 400);
        }

        $clientId = config('postiz.google_client_id');
        if (! $clientId) {
            return response('GOOGLE_CLIENT_ID is not configured', 500);
        }

        $state = bin2hex(random_bytes(24));
        Cache::put("auth:google:state:{$state}", true, now()->addMinutes(10));

        $callbackUrl = rtrim((string) config('app.url'), '/').'/api/auth/oauth/GOOGLE/callback';
        $url = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $callbackUrl,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'access_type' => 'offline',
            'prompt' => 'select_account',
            'state' => $state,
        ]);

        return response($url, 200, ['Content-Type' => 'text/plain']);
    }

    public function oauthCallback(Request $request, string $provider): Response
    {
        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');

        if (strtoupper($provider) !== 'GOOGLE') {
            return redirect()->away($frontend.'/auth/login?error=unsupported_provider');
        }

        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');
        if ($code === '' || $state === '' || ! Cache::pull("auth:google:state:{$state}")) {
            return redirect()->away($frontend.'/auth/login?error=invalid_oauth_state');
        }

        $callbackUrl = rtrim((string) config('app.url'), '/').'/api/auth/oauth/GOOGLE/callback';
        $tokenResponse = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => config('postiz.google_client_id'),
            'client_secret' => config('postiz.google_client_secret'),
            'redirect_uri' => $callbackUrl,
            'grant_type' => 'authorization_code',
        ]);

        if (! $tokenResponse->successful()) {
            return redirect()->away($frontend.'/auth/login?error=oauth_token_failed');
        }

        $accessToken = $tokenResponse->json('access_token');
        $profileResponse = Http::withToken($accessToken)->timeout(15)->get('https://www.googleapis.com/oauth2/v2/userinfo');
        if (! $profileResponse->successful()) {
            return redirect()->away($frontend.'/auth/login?error=oauth_profile_failed');
        }

        $profile = $profileResponse->json();
        $email = strtolower((string) ($profile['email'] ?? ''));
        $providerId = (string) ($profile['id'] ?? '');
        if ($email === '') {
            return redirect()->away($frontend.'/auth/login?error=oauth_missing_email');
        }

        $user = User::query()
            ->where('email', $email)
            ->where('provider_name', 'GOOGLE')
            ->first();

        if (! $user) {
            $existingLocal = User::query()->where('email', $email)->first();
            if ($existingLocal) {
                $user = $existingLocal;
            } else {
                if (! $this->registrationOpen()) {
                    return redirect()->away($frontend.'/auth/login?error=registration_disabled');
                }
                $user = DB::transaction(function () use ($email, $providerId, $profile, $request): User {
                    $created = new User([
                        'email' => $email,
                        'name' => $profile['name'] ?? null,
                        'provider_name' => 'GOOGLE',
                        'provider_id' => $providerId ?: null,
                        'timezone' => 0,
                    ]);
                    $created->forceFill([
                        'activated' => true,
                        'ip' => $request->ip(),
                        'agent' => $request->userAgent(),
                    ])->save();

                    $orgName = ($profile['name'] ?? explode('@', $email)[0])."'s Workspace";
                    $organization = Organization::create(['name' => $orgName]);
                    $membership = $organization->memberships()->make(['user_id' => $created->id]);
                    $membership->forceFill(['role' => 'SUPERADMIN'])->save();

                    return $created;
                });
            }
        }

        $organization = $this->invites->accept($user, $request->cookie('org'));
        $response = redirect()->away($frontend.'/launches');

        return $this->signedIn($response, $user, $organization);
    }

    public function attribution(): Response
    {
        return response()->json(['params' => []]);
    }

    public function register(Request $request): Response
    {
        $input = Validator::make($request->all(), [
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'min:3', 'max:64'],
            'provider' => ['required', 'in:LOCAL'],
            'company' => ['required', 'string', 'min:3', 'max:128'],
        ]);
        if ($input->fails()) {
            return $this->badRequest($input->errors()->first());
        }

        $data = $input->validated();
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            return $this->badRequest('Invalid password');
        }

        $create = function () use ($data, $request): ?User {
            if (! $this->registrationOpen()) {
                return null;
            }

            return DB::transaction(function () use ($data, $request): User {
                $user = new User([
                    'email' => strtolower($data['email']),
                    'provider_name' => 'LOCAL',
                    'timezone' => 0,
                ]);
                $user->forceFill([
                    'password' => Hash::make($data['password']),
                    'activated' => ! config('postiz.auth_mail'),
                    'ip' => $request->ip(),
                    'agent' => $request->userAgent(),
                ])->save();

                $organization = Organization::create(['name' => $data['company']]);
                $membership = $organization->memberships()->make(['user_id' => $user->id]);
                $membership->forceFill(['role' => 'SUPERADMIN'])->save();

                return $user;
            });
        };

        try {
            $user = config('postiz.disable_registration')
                ? Cache::lock('postiz:first-registration', 20)->block(5, $create)
                : $create();
        } catch (UniqueConstraintViolationException) {
            return $this->badRequest('Email already exists');
        }

        if (! $user) {
            return $this->badRequest('Registration is disabled');
        }

        $organization = $this->invites->accept($user, $request->cookie('org'));
        if (! $user->activated) {
            $this->sendChallenge($user, 'activate');

            return response()->json(['activate' => true])->header('activate', 'true');
        }

        return $this->signedIn(response()->json(['register' => true])->header('onboarding', 'true'), $user, $organization);
    }

    public function login(Request $request): Response
    {
        $input = Validator::make($request->all(), [
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'min:3', 'max:72'],
            'provider' => ['required', 'in:LOCAL'],
        ]);
        if ($input->fails()) {
            return $this->badRequest($input->errors()->first());
        }

        $data = $input->validated();
        $user = $this->localUser($data['email']);
        $password = $data['password'];
        $fallback = '$2y$12$neS7jT7mU4z7RqQhjDDW4uKh5JYwIeRnklZu4R/k8mCrzGAsSjR6a';
        $valid = strlen($password) <= 72 && ! str_contains($password, "\0")
            && password_verify($password, $user?->password ?? $fallback);

        if (! $valid || ! $user?->password) {
            return $this->badRequest('Invalid user name or password');
        }

        $organization = $this->invites->accept($user, $request->cookie('org'));
        if (! $user->activated) {
            return $this->badRequest('User is not activated');
        }

        return $this->signedIn(response()->json(['login' => true])->header('reload', 'true'), $user, $organization);
    }

    public function activate(Request $request): Response
    {
        $data = $request->validate(['code' => ['required', 'string', 'size:64']]);
        $user = $this->challenges->consume($data['code'], 'activate', function (User $user): void {
            $user->forceFill(['activated' => true])->save();
        });

        return $user
            ? $this->signedIn(response()->json(['can' => true])->header('onboarding', 'true'), $user)
            : response()->json(['can' => false]);
    }

    public function resendActivation(Request $request): Response
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $user = $this->localUser($data['email']);
        if ($user?->activated) {
            return response()->json(['success' => false, 'message' => 'Account is already activated']);
        }

        $sent = config('postiz.auth_mail') && (! $user || $this->sendChallenge($user, 'activate'));

        return response()->json(['success' => $sent] + ($sent ? [] : ['message' => 'Unable to send activation email']));
    }

    public function forgot(Request $request): Response
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        $user = $this->localUser($data['email']);
        if ($user && config('postiz.auth_mail')) {
            $this->sendChallenge($user, 'reset');
        }

        return response()->json(['forgot' => true]);
    }

    public function resetPassword(Request $request): Response
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:3', 'max:64'],
            'repeatPassword' => ['required', 'same:password'],
            'token' => ['required', 'string', 'size:64'],
        ]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            return response()->json(['reset' => false]);
        }

        $user = $this->challenges->consume($data['token'], 'reset', function (User $user) use ($data): void {
            $user->forceFill(['password' => Hash::make($data['password'])])->save();
            DB::table('auth_sessions')->where('user_id', $user->id)->delete();
        });

        return response()->json(['reset' => $user !== null]);
    }

    public function logout(Request $request): Response
    {
        $token = $this->cookies->token($request);
        if ($token) {
            $this->sessions->revoke($token);
        }

        return $this->cookies->clear(response('', 200, ['logout' => 'true']), 'auth', 'showorg', 'impersonate');
    }

    private function registrationOpen(): bool
    {
        return ! config('postiz.disable_registration') || ! Organization::withTrashed()->exists();
    }

    private function localUser(string $email): ?User
    {
        return User::query()->where('provider_name', 'LOCAL')->where('email', $email)->first();
    }

    private function signedIn(Response $response, User $user, ?string $organization = null): Response
    {
        $token = $this->sessions->issue($user);
        if (! $token) {
            return $this->badRequest('Please sign in again');
        }

        $this->cookies->set($response, 'auth', $token);
        $organization ??= $user->activeMemberships()->orderBy('created_at')->orderBy('id')->value('organization_id');
        $this->cookies->clear($response, 'org', 'impersonate');

        return $organization ? $this->cookies->set($response, 'showorg', $organization) : $this->cookies->clear($response, 'showorg');
    }

    private function sendChallenge(User $user, string $purpose): bool
    {
        try {
            $this->challenges->send($user, $purpose);

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Account email could not be sent', ['purpose' => $purpose, 'type' => $exception::class]);

            return false;
        }
    }

    private function badRequest(string $message): Response
    {
        return response($message, 400, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
