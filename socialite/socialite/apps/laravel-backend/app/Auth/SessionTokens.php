<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SessionTokens
{
    public function issue(User $user): ?string
    {
        return DB::transaction(function () use ($user): ?string {
            $current = User::query()->where('activated', true)->lockForUpdate()->find($user->id);
            if (! $current || $current->password !== $user->password) {
                return null;
            }

            $token = bin2hex(random_bytes(32));
            DB::table('auth_sessions')->where('user_id', $user->id)->where('expires_at', '<=', now())->delete();
            DB::table('auth_sessions')->insert([
                'token_hash' => hash('sha256', $token),
                'user_id' => $user->id,
                'expires_at' => now()->addYear(),
            ]);

            return $token;
        }, attempts: 3);
    }

    public function resolve(string $token): ?User
    {
        $session = DB::table('auth_sessions')->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())->first();

        return $session ? User::query()->where('activated', true)->find($session->user_id) : null;
    }

    public function revoke(string $token): void
    {
        DB::table('auth_sessions')->where('token_hash', hash('sha256', $token))->delete();
    }
}
