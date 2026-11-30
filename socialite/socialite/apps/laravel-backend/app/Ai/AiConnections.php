<?php

namespace App\Ai;

use App\Models\AiConnection;
use App\Models\AiUsage;
use App\Models\User;
use App\Orchestration\Workflows;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A user's personal Gemini connections: connecting (API key or OAuth plus a
 * Google Cloud quota project), verifying with a real generation, token
 * refresh, model choice, the active connection, and usage accounting.
 *
 * Every lookup is scoped to the user, and there is no fallback to any other
 * credential: without a working connection of their own, a user cannot use Gemini.
 */
class AiConnections
{
    public const PROBLEM_EVENT = 'ai.connection-problem';

    private const OAUTH_STATE_MINUTES = 10;
    private const MODELS_CACHE_SECONDS = 600;

    public function __construct(private GeminiClient $gemini, private GeminiOAuth $oauth) {}

    /** @return \Illuminate\Support\Collection<int, AiConnection> */
    public function list(User $user)
    {
        return AiConnection::query()->where('user_id', $user->id)->where('provider', AiConnection::GEMINI)->orderBy('auth_type')->get();
    }

    public function find(User $user, string $id): AiConnection
    {
        return AiConnection::query()->where('user_id', $user->id)->where('provider', AiConnection::GEMINI)->findOrFail($id);
    }

    /**
     * The connection a request of this user runs with: the requested one or
     * the active one. Throws NOT_CONNECTED when the user has none that works.
     */
    public function resolve(User $user, ?string $connectionId = null): AiConnection
    {
        $query = AiConnection::query()->where('user_id', $user->id)->where('provider', AiConnection::GEMINI);
        $connection = $connectionId ? $query->find($connectionId) : $query->orderByDesc('is_active')->orderByDesc('last_used_at')->get()
            ->first(fn (AiConnection $candidate) => $candidate->is_active && $candidate->isUsable());
        if (! $connection || ! $connection->isUsable()) {
            throw GeminiError::of(GeminiError::NOT_CONNECTED);
        }

        return $connection;
    }

    /**
     * Verifies the key (model list + a real generation) before anything is
     * saved, so a failed update keeps the previous working key.
     */
    public function connectApiKey(User $user, #[\SensitiveParameter] string $apiKey, ?string $model): AiConnection
    {
        $apiKey = trim($apiKey);
        if (! preg_match('/\A[A-Za-z0-9_\-.]{20,512}\z/', $apiKey)) {
            throw new GeminiError(GeminiError::INVALID_CREDENTIALS, 'This does not look like a Gemini API key. Copy it again from Google AI Studio.');
        }
        $credentials = new GeminiCredentials(AiConnection::API_KEY, $apiKey, null, null, $user->id);
        [$model, $models] = $this->verify($credentials, $model, $user, null);

        return DB::transaction(function () use ($user, $apiKey, $model, $models): AiConnection {
            $connection = AiConnection::query()->where('user_id', $user->id)->where('provider', AiConnection::GEMINI)
                ->where('auth_type', AiConnection::API_KEY)->lockForUpdate()->first()
                ?? new AiConnection(['user_id' => $user->id, 'provider' => AiConnection::GEMINI, 'auth_type' => AiConnection::API_KEY]);
            $connection->setSecret('api_key', $apiKey);
            $connection->fill([
                'api_key_hint' => substr($apiKey, -4),
                'status' => AiConnection::CONNECTED, 'status_message' => null, 'selected_model' => $model,
                'data_consent_at' => now(), 'connected_at' => $connection->connected_at ?? now(), 'last_verified_at' => now(),
            ])->save();
            $this->activateIfNone($user, $connection);
            Cache::put($this->modelsKey($connection), $models, self::MODELS_CACHE_SECONDS);

            return $connection->refresh();
        });
    }

    /** @return string the Google authorization URL; the state is single use and bound to this user */
    public function startOAuth(User $user): string
    {
        if (! $this->oauth->isConfigured()) {
            throw new GeminiError(GeminiError::BAD_REQUEST, 'Google sign-in for Gemini is not configured on this server (GOOGLE_GEMINI_CLIENT_ID / GOOGLE_GEMINI_CLIENT_SECRET).');
        }
        $state = Str::random(48);
        $existing = AiConnection::query()->where('user_id', $user->id)->where('provider', AiConnection::GEMINI)->where('auth_type', AiConnection::OAUTH)->first();
        $authorization = $this->oauth->authorization($state, $existing?->google_email);
        Cache::put($this->stateKey($state), ['user_id' => $user->id, 'verifier' => $authorization['verifier']], now()->addMinutes(self::OAUTH_STATE_MINUTES));

        return $authorization['url'];
    }

    /**
     * Completes the OAuth callback. Google sign-in alone is not Gemini access:
     * the connection stays PERMISSION_REQUIRED until a quota project passes
     * the generation test (selectProject). A reconnect of the same account
     * with a project already chosen is verified at once.
     *
     * @return array{connection: AiConnection, projects: list<array{id: string, name: string}>}
     */
    public function finishOAuth(User $user, string $code, string $state): array
    {
        // pull(): a replayed callback finds no state.
        $pending = Cache::pull($this->stateKey($state));
        if (! is_array($pending) || ! hash_equals((string) $pending['user_id'], (string) $user->id)) {
            throw new GeminiError(GeminiError::BAD_REQUEST, 'This Google authorization is invalid, expired or was already used. Start again from AI Integrations.');
        }
        $grant = $this->oauth->exchange($code, $pending['verifier']);
        $granted = array_filter(explode(' ', $grant['scope']));
        // cloud-platform is the scope generateContent needs with a user token.
        $missing = array_diff([GeminiOAuth::GEMINI_SCOPES[0]], $granted);

        $connection = DB::transaction(function () use ($user, $grant, $granted, $missing): AiConnection {
            $connection = AiConnection::query()->where('user_id', $user->id)->where('provider', AiConnection::GEMINI)
                ->where('auth_type', AiConnection::OAUTH)->lockForUpdate()->first()
                ?? new AiConnection(['user_id' => $user->id, 'provider' => AiConnection::GEMINI, 'auth_type' => AiConnection::OAUTH]);
            $switched = $connection->exists && $connection->google_account_id !== $grant['sub'];
            if ($switched) {
                $this->revokeQuietly($connection);
            }
            $previousRefresh = $switched ? null : $connection->secret('refresh_token');
            $connection->setSecret('access_token', $grant['access_token']);
            // Google returns a refresh token only on first consent; keep the stored one otherwise.
            $connection->setSecret('refresh_token', $grant['refresh_token'] ?? $previousRefresh);
            $connection->fill([
                'google_account_id' => $grant['sub'], 'google_email' => $grant['email'],
                'token_expires_at' => now()->addSeconds($grant['expires_in']), 'scopes' => implode(' ', $granted),
                'quota_project_id' => $switched ? null : $connection->quota_project_id,
                'status' => AiConnection::PERMISSION_REQUIRED,
                'status_message' => $missing !== [] ? 'Google did not grant Gemini access. Reconnect and allow every requested permission.' : 'Choose the Google Cloud project that Gemini usage is billed to.',
                'data_consent_at' => now(), 'connected_at' => null,
            ])->save();

            return $connection;
        });
        if ($missing !== []) {
            return ['connection' => $connection, 'projects' => []];
        }
        if ($connection->quota_project_id) {
            try {
                $connection = $this->selectProject($user, $connection->id, $connection->quota_project_id, $connection->selected_model);
            } catch (GeminiError) {
                $connection->refresh();
            }
        }

        return ['connection' => $connection, 'projects' => $this->oauth->projects($grant['access_token'])];
    }

    /** @return list<array{id: string, name: string}> */
    public function projects(User $user, string $id): array
    {
        $connection = $this->find($user, $id);
        abort_unless($connection->auth_type === AiConnection::OAUTH, 422, 'Only Google account connections use a Cloud project.');

        return $this->oauth->projects($this->accessToken($connection));
    }

    /** Validates the quota project (API enabled, permission, billing) with a real generation, then connects. */
    public function selectProject(User $user, string $id, string $projectId, ?string $model): AiConnection
    {
        $connection = $this->find($user, $id);
        abort_unless($connection->auth_type === AiConnection::OAUTH, 422, 'Only Google account connections use a Cloud project.');
        abort_unless(preg_match(GeminiOAuth::PROJECT_ID, $projectId) === 1, 422, 'Enter a valid Google Cloud project ID (not the project name or number).');
        $token = $this->accessToken($connection);
        try {
            if ($this->oauth->apiEnabled($token, $projectId) === false) {
                throw new GeminiError(GeminiError::PERMISSION_REQUIRED, "The Generative Language API is not enabled on project $projectId. Enable it in the Google Cloud Console, then try again.");
            }
            $credentials = new GeminiCredentials(AiConnection::OAUTH, $token, $projectId, $connection->id, $user->id);
            [$model, $models] = $this->verify($credentials, $model, $user, $connection);
        } catch (GeminiError $error) {
            $connection->forceFill([
                'quota_project_id' => $projectId, 'status' => $error->connectionStatus() ?? AiConnection::PERMISSION_REQUIRED,
                'status_message' => $error->getMessage(),
            ])->save();
            throw $error;
        }

        $connection->forceFill([
            'quota_project_id' => $projectId, 'selected_model' => $model, 'status' => AiConnection::CONNECTED, 'status_message' => null,
            'connected_at' => $connection->connected_at ?? now(), 'last_verified_at' => now(),
        ])->save();
        $this->activateIfNone($user, $connection);
        Cache::put($this->modelsKey($connection), $models, self::MODELS_CACHE_SECONDS);

        return $connection->refresh();
    }

    /** Runs the model list and a generation test again and records the outcome. */
    public function test(User $user, string $id): AiConnection
    {
        $connection = $this->find($user, $id);
        if ($connection->auth_type === AiConnection::OAUTH && ! $connection->quota_project_id) {
            throw new GeminiError(GeminiError::PERMISSION_REQUIRED, 'Choose the Google Cloud project first.');
        }
        try {
            [$model, $models] = $this->verify($this->credentials($connection), $connection->selected_model, $user, $connection);
        } catch (GeminiError $error) {
            $this->recordFailure($connection, $error);
            throw $error;
        }
        $connection->forceFill([
            'status' => AiConnection::CONNECTED, 'status_message' => null, 'selected_model' => $model,
            'connected_at' => $connection->connected_at ?? now(), 'last_verified_at' => now(),
        ])->save();
        Cache::put($this->modelsKey($connection), $models, self::MODELS_CACHE_SECONDS);

        return $connection->refresh();
    }

    /** @return list<array> */
    public function models(AiConnection $connection, bool $fresh = false): array
    {
        if (! $fresh && is_array($cached = Cache::get($this->modelsKey($connection)))) {
            return $cached;
        }
        try {
            $models = $this->gemini->listModels($this->credentials($connection));
        } catch (GeminiError $error) {
            $this->recordFailure($connection, $error);
            throw $error;
        }
        Cache::put($this->modelsKey($connection), $models, self::MODELS_CACHE_SECONDS);

        return $models;
    }

    public function selectModel(User $user, string $id, string $model): AiConnection
    {
        $connection = $this->find($user, $id);
        $ids = array_column($this->models($connection), 'id');
        abort_unless(in_array($model, $ids, true), 422, 'This model is not available for the connection.');
        $connection->forceFill(['selected_model' => $model])->save();

        return $connection;
    }

    public function activate(User $user, string $id): AiConnection
    {
        return DB::transaction(function () use ($user, $id): AiConnection {
            $connection = AiConnection::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($id);
            abort_unless($connection->isUsable(), 422, 'Finish connecting and testing this connection before making it active.');
            AiConnection::query()->where('user_id', $user->id)->where('provider', $connection->provider)->whereKeyNot($connection->id)->update(['is_active' => false]);
            $connection->forceFill(['is_active' => true])->save();

            return $connection;
        });
    }

    /** Removes the connection (revoking an OAuth grant at Google) and activates another working one. */
    public function disconnect(User $user, string $id): void
    {
        $connection = $this->find($user, $id);
        if ($connection->auth_type === AiConnection::OAUTH) {
            $this->revokeQuietly($connection);
        }
        DB::transaction(function () use ($user, $connection): void {
            $wasActive = $connection->is_active;
            $connection->delete();
            if ($wasActive) {
                $next = AiConnection::query()->where('user_id', $user->id)->where('provider', $connection->provider)->get()
                    ->first(fn (AiConnection $candidate) => $candidate->isUsable());
                $next?->forceFill(['is_active' => true])->save();
            }
        });
        Cache::forget($this->modelsKey($connection));
    }

    /** Credentials of one request, with a fresh OAuth access token. */
    public function credentials(AiConnection $connection): GeminiCredentials
    {
        if ($connection->auth_type === AiConnection::API_KEY) {
            return new GeminiCredentials(AiConnection::API_KEY, (string) $connection->secret('api_key'), null, $connection->id, $connection->user_id);
        }

        return new GeminiCredentials(AiConnection::OAUTH, $this->accessToken($connection), $connection->quota_project_id, $connection->id, $connection->user_id);
    }

    /**
     * Runs one Gemini call with the connection, recording usage and keeping
     * the connection status in step with the result.
     *
     * @template T
     *
     * @param  callable(GeminiCredentials): T  $call
     * @return T
     */
    public function track(AiConnection $connection, string $purpose, ?string $model, callable $call, ?string $requestId = null)
    {
        $started = hrtime(true);
        $requestId ??= (string) Str::uuid();
        try {
            $result = $call($this->credentials($connection));
        } catch (GeminiError $error) {
            $this->usage($connection, $purpose, $model, $requestId, $started, [], 'failed', $error->category);
            $this->recordFailure($connection, $error);
            throw $error;
        }
        $this->usage($connection, $purpose, $model, $requestId, $started, is_array($result) ? ($result['usage'] ?? []) : [], 'success', null);
        $this->recordSuccess($connection);

        return $result;
    }

    public function recordSuccess(AiConnection $connection): void
    {
        $values = ['last_used_at' => now()];
        if ($connection->status !== AiConnection::CONNECTED) {
            $values += ['status' => AiConnection::CONNECTED, 'status_message' => null, 'last_verified_at' => now()];
        }
        $connection->forceFill($values)->save();
    }

    /** Moves the connection into the status the error implies and tells its owner once per transition. */
    public function recordFailure(AiConnection $connection, GeminiError $error): void
    {
        $status = $error->connectionStatus();
        if ($status === null || ! $connection->exists) {
            return;
        }
        $changed = $connection->status !== $status;
        $connection->forceFill(['status' => $status, 'status_message' => $error->getMessage()])->save();
        if ($changed && $connection->connected_at !== null) {
            Workflows::emit(self::PROBLEM_EVENT, ['connection_id' => $connection->id, 'user_id' => $connection->user_id, 'status' => $status]);
        }
    }

    /** @param array{input?: int, output?: int, total?: int} $tokens */
    public function usage(AiConnection $connection, string $purpose, ?string $model, string $requestId, int $started, array $tokens, string $status, ?string $category): void
    {
        try {
            AiUsage::query()->create([
                'user_id' => $connection->user_id, 'connection_id' => $connection->id, 'provider' => $connection->provider,
                'auth_type' => $connection->auth_type, 'quota_project_id' => $connection->quota_project_id, 'model' => $model,
                'request_id' => Str::limit($requestId, 64, ''), 'purpose' => $purpose,
                'input_tokens' => (int) ($tokens['input'] ?? 0), 'output_tokens' => (int) ($tokens['output'] ?? 0), 'total_tokens' => (int) ($tokens['total'] ?? 0),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'status' => $status, 'error_category' => $category,
                'created_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            // Usage accounting must never fail the user's request.
            Log::warning('AI usage could not be recorded', ['connection_id' => $connection->id, 'error' => $exception->getMessage()]);
        }
    }

    /** A generation-capable model: the requested one if available, else a stable "flash" model, else the newest. */
    public static function pickModel(array $models, ?string $requested): ?string
    {
        $ids = array_column($models, 'id');
        if ($requested !== null && in_array($requested, $ids, true)) {
            return $requested;
        }
        $stable = array_values(array_filter($ids, fn (string $id) => ! preg_match('/preview|exp|latest|lite/i', $id)));
        foreach ([$stable, $ids] as $pool) {
            foreach ($pool as $id) {
                if (str_contains($id, 'flash')) {
                    return $id;
                }
            }
        }

        return $stable[0] ?? $ids[0] ?? null;
    }

    /** @return array{0: string, 1: list<array>} the model to use and the model list */
    private function verify(GeminiCredentials $credentials, ?string $model, User $user, ?AiConnection $connection): array
    {
        $started = hrtime(true);
        $models = $this->gemini->listModels($credentials);
        $chosen = self::pickModel($models, $model);
        if ($chosen === null) {
            throw new GeminiError(GeminiError::MODEL_UNAVAILABLE, 'No Gemini text model is available to this credential.');
        }
        // A 200 from models.list does not prove inference works for the project, so generate for real.
        $result = $this->gemini->generate($credentials, $chosen, [
            'contents' => [['role' => 'user', 'parts' => [['text' => 'Reply with the single word OK.']]]],
            'generationConfig' => ['maxOutputTokens' => 256],
        ]);
        if ($connection) {
            $this->usage($connection, 'test', $chosen, (string) Str::uuid(), $started, $result['usage'], 'success', null);
        }

        return [$chosen, $models];
    }

    private function accessToken(AiConnection $connection): string
    {
        if ($connection->token_expires_at?->gt(now()->addSeconds(90))) {
            return (string) $connection->secret('access_token');
        }
        // One refresh per connection at a time; the others wait and reuse its token.
        return Cache::lock('ai:gemini:refresh:'.$connection->id, 30)->block(20, function () use ($connection): string {
            $connection->refresh();
            if ($connection->token_expires_at?->gt(now()->addSeconds(90))) {
                return (string) $connection->secret('access_token');
            }
            $refreshToken = $connection->secret('refresh_token');
            if (! $refreshToken) {
                $error = GeminiError::of(GeminiError::EXPIRED);
                $this->recordFailure($connection, $error);
                throw $error;
            }
            try {
                $tokens = $this->oauth->refresh($refreshToken);
            } catch (GeminiError $error) {
                $this->recordFailure($connection, $error);
                throw $error;
            }
            $connection->setSecret('access_token', $tokens['access_token']);
            if ($tokens['refresh_token']) {
                $connection->setSecret('refresh_token', $tokens['refresh_token']);
            }
            $connection->forceFill(['token_expires_at' => now()->addSeconds($tokens['expires_in'])])->save();

            return $tokens['access_token'];
        });
    }

    private function revokeQuietly(AiConnection $connection): void
    {
        try {
            $token = $connection->secret('refresh_token') ?? $connection->secret('access_token');
        } catch (\Throwable) {
            return;
        }
        if ($token) {
            $this->oauth->revoke($token);
        }
    }

    private function activateIfNone(User $user, AiConnection $connection): void
    {
        $active = AiConnection::query()->where('user_id', $user->id)->where('provider', $connection->provider)->where('is_active', true)
            ->whereKeyNot($connection->id)->get()->contains(fn (AiConnection $other) => $other->isUsable());
        if (! $active) {
            AiConnection::query()->where('user_id', $user->id)->where('provider', $connection->provider)->whereKeyNot($connection->id)->update(['is_active' => false]);
            $connection->forceFill(['is_active' => true])->save();
        }
    }

    private function stateKey(string $state): string
    {
        return 'ai:gemini:oauth:'.hash('sha256', $state);
    }

    private function modelsKey(AiConnection $connection): string
    {
        return 'ai:gemini:models:'.$connection->id.':'.($connection->quota_project_id ?? '-');
    }
}
