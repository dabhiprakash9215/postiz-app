<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

class AdminConsoleSessions
{
    private const COOKIE = 'socialite_console';
    private const TTL_HOURS = 4;

    public function credentials(string $email, string $password): ?User
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->where('provider_name', 'LOCAL')->first();
        $fallback = '$2y$12$neS7jT7mU4z7RqQhjDDW4uKh5JYwIeRnklZu4R/k8mCrzGAsSjR6a';
        $valid = strlen($password) <= 72 && ! str_contains($password, "\0")
            && password_verify($password, $user?->password ?? $fallback);

        return $valid && $user?->password && $user->activated ? $user : null;
    }

    public function resolve(Request $request): ?User
    {
        $hash = $this->hash($request);
        $session = $hash ? DB::table('admin_console_sessions')->where('token_hash', $hash)->where('expires_at', '>', now())->first() : null;
        $user = $session ? User::query()->where('activated', true)->find($session->user_id) : null;

        return $user && hash_equals($session->identity_hash, $this->identityHash($user))
            && ($user->is_super_admin || $this->isOperator($user)) ? $user : null;
    }

    public function isOperator(User $user): bool
    {
        return DB::table('admin_console_invitations')->where('user_id', $user->id)->whereNotNull('accepted_at')->exists();
    }

    public function start(Request $request, Response $response, User $user): Response
    {
        $token = bin2hex(random_bytes(32));
        $expires = now()->addHours(self::TTL_HOURS);
        DB::transaction(function () use ($request, $user, $token, $expires): void {
            $current = User::query()->where('activated', true)->lockForUpdate()->find($user->id);
            abort_unless($current && $current->password === $user->password && ($current->is_super_admin || $this->isOperator($current)), 401);
            $this->revoke($request);
            DB::table('admin_console_sessions')->where('expires_at', '<=', now())->delete();
            DB::table('admin_console_sessions')->insert([
                'token_hash' => hash('sha256', $token),
                'user_id' => $current->id,
                'identity_hash' => $this->identityHash($current),
                'expires_at' => $expires,
            ]);
        }, attempts: 3);
        $response->headers->setCookie($this->cookie($token, $expires));

        return $response;
    }

    public function end(Request $request, Response $response): Response
    {
        $this->revoke($request);
        $response->headers->setCookie($this->cookie('', now()->subDay()));

        return $response;
    }

    private function revoke(Request $request): void
    {
        if ($hash = $this->hash($request)) {
            DB::table('admin_console_sessions')->where('token_hash', $hash)->delete();
        }
    }

    private function hash(Request $request): ?string
    {
        $token = $request->cookie(self::COOKIE);

        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) ? hash('sha256', $token) : null;
    }

    private function identityHash(User $user): string
    {
        return hash_hmac('sha256', serialize([$user->id, $user->email, $user->password, $user->is_super_admin]), (string) config('app.key'));
    }

    private function cookie(string $value, \DateTimeInterface $expires): Cookie
    {
        return Cookie::create(self::COOKIE, $value, $expires, '/api/console', secure: app()->isProduction() || (bool) config('postiz.secure_cookies'), httpOnly: true, sameSite: Cookie::SAMESITE_STRICT);
    }
}
