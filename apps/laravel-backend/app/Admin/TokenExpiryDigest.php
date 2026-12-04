<?php

namespace App\Admin;

use App\Models\SocialConnection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class TokenExpiryDigest
{
    public function send(ConsoleSettings $settings): bool
    {
        $values = $settings->values();
        if (! $values['tokenAlerts'] || ! $values['supportEmail']) {
            return false;
        }

        $now = Carbon::now('UTC');
        $day = $now->toDateString();
        $due = SocialConnection::query()->whereHas('organization')->where('disabled', false)->whereNotNull('access_token')
            ->whereBetween('access_expires_at', [$now, $now->copy()->addDays(7)])->count();
        if ($due === 0) {
            return false;
        }
        DB::table('admin_console_digests')->insertOrIgnore(['day' => $day]);
        return DB::transaction(function () use ($values, $day, $due): bool {
            $digest = DB::table('admin_console_digests')->where('day', $day)->lockForUpdate()->first();
            if ($digest->sent_at !== null) {
                return false;
            }
            Mail::raw("$due active Socialite channel authorization(s) expire within seven days. Open Connected Channels to review them.",
                fn ($message) => $message->to($values['supportEmail'])->subject('Socialite OAuth expiry digest'));
            DB::table('admin_console_digests')->where('day', $day)->update(['sent_at' => now()]);

            return true;
        });
    }
}
