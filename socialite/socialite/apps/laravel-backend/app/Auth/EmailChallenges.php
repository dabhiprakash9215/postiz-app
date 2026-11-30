<?php

namespace App\Auth;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class EmailChallenges
{
    public function send(User $user, string $purpose): void
    {
        $token = bin2hex(random_bytes(32));
        $activation = $purpose === 'activate';
        $expires = $activation ? now()->addDay() : now()->addMinutes(20);

        DB::table('auth_challenges')->upsert([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expires,
        ], ['user_id', 'purpose'], ['token_hash', 'expires_at']);

        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');
        $path = $activation ? 'activate' : 'forgot';
        $subject = $activation ? 'Activate your account' : 'Reset your password';

        Mail::raw("$subject at $frontend/auth/$path/$token", fn ($message) => $message->to($user->email)->subject($subject));
    }

    public function consume(string $token, string $purpose, Closure $action): ?User
    {
        $hash = hash('sha256', $token);
        $challenge = DB::table('auth_challenges')->where('token_hash', $hash)
            ->where('purpose', $purpose)->where('expires_at', '>', now())->first();

        if (! $challenge) {
            return null;
        }

        return DB::transaction(function () use ($challenge, $hash, $purpose, $action): ?User {
            $user = User::query()->where('provider_name', 'LOCAL')->lockForUpdate()->find($challenge->user_id);
            if (! $user || ($purpose === 'activate' && $user->activated)) {
                return null;
            }

            $removed = DB::table('auth_challenges')->where('token_hash', $hash)
                ->where('purpose', $purpose)->where('expires_at', '>', now())->delete();
            if (! $removed) {
                return null;
            }

            $action($user);

            return $user;
        }, attempts: 3);
    }
}
