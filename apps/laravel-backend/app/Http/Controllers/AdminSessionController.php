<?php

namespace App\Http\Controllers;

use App\Admin\ConsoleAudit;
use App\Auth\AdminConsoleSessions;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AdminSessionController
{
    public function __construct(private AdminConsoleSessions $sessions, private ConsoleAudit $audit) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->identity($request->user()));
    }

    public function login(Request $request): Response
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $key = 'admin-console-login:'.hash('sha256', mb_strtolower(trim($data['email'])));
        abort_if(RateLimiter::tooManyAttempts($key, 8), 429, 'Too many sign-in attempts. Try again later.');
        RateLimiter::hit($key, 300);
        $user = $this->sessions->credentials($data['email'], $data['password']);
        abort_unless($user && ($user->is_super_admin || $this->sessions->isOperator($user)), 401, 'Invalid credentials or console access.');

        if (app()->isProduction() || config('postiz.admin_email_verification')) {
            return response()->json(['challenge' => $this->issueChallenge($user)], 202);
        }

        return $this->completeLogin($request, $user);
    }

    public function verify(Request $request): Response
    {
        $data = $request->validate(['challenge' => ['required', 'uuid'], 'code' => ['required', 'regex:/\A[0-9]{6}\z/']]);
        $response = DB::transaction(function () use ($request, $data): ?Response {
            // Lock in the same order as issuance to serialize challenges per account.
            $row = DB::table('admin_console_challenges')->find($data['challenge']);
            $user = $row ? User::query()->where('activated', true)->lockForUpdate()->find($row->user_id) : null;
            $row = $user ? DB::table('admin_console_challenges')->where('id', $data['challenge'])->lockForUpdate()->first() : null;
            if (! $row || $row->attempts >= 5 || now()->gte($row->expires_at)) {
                return null;
            }
            if (! hash_equals($row->verifier, $this->verifier($row->id, $data['code'], $user))) {
                DB::table('admin_console_challenges')->where('id', $row->id)->increment('attempts');
                return null;
            }
            DB::table('admin_console_challenges')->where('id', $row->id)->delete();

            return $this->completeLogin($request, $user);
        }, attempts: 3);
        abort_unless($response, 401, 'Invalid or expired verification code.');

        return $response;
    }

    private function completeLogin(Request $request, User $user): Response
    {
        $response = DB::transaction(function () use ($request, $user): Response {
            $response = $this->sessions->start($request, response()->json($this->identity($user)), $user);
            $this->audit->record($user->id, 'session.signed_in');

            return $response;
        });
        RateLimiter::clear('admin-console-login:'.hash('sha256', mb_strtolower(trim($user->email))));

        return $response;
    }

    private function issueChallenge(User $user): string
    {
        $mailer = (string) config('mail.default');
        abort_if(app()->isProduction() && (! config('app.key') || in_array(config("mail.mailers.$mailer.transport"), [null, 'log', 'array'], true)),
            503, 'Console email verification is unavailable.');
        $id = (string) Str::uuid();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($id, $code, $user): void {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($current->password === $user->password && $current->email === $user->email, 401, 'Please sign in again.');
            DB::table('admin_console_challenges')->where('user_id', $user->id)->delete();
            DB::table('admin_console_challenges')->insert([
                'id' => $id, 'user_id' => $user->id,
                'verifier' => $this->verifier($id, $code, $user), 'expires_at' => now()->addMinutes(10),
            ]);
        }, attempts: 3);

        try {
            Mail::raw("Your Socialite console verification code is $code. It expires in 10 minutes.",
                fn ($message) => $message->to($user->email)->subject('Socialite console verification'));
        } catch (Throwable) {
            DB::table('admin_console_challenges')->where('id', $id)->delete();
            abort(503, 'Console email verification is unavailable.');
        }

        return $id;
    }

    private function verifier(string $id, string $code, User $user): string
    {
        return hash_hmac('sha256', serialize([$id, $code, $user->id, $user->email, $user->password]), (string) config('app.key'));
    }

    public function logout(Request $request): Response
    {
        return DB::transaction(function () use ($request): Response {
            if ($user = $this->sessions->resolve($request)) {
                $this->audit->record($user->id, 'session.signed_out');
            }

            return $this->sessions->end($request, response()->noContent());
        });
    }

    public function acceptInvitation(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:72'],
            'token' => ['required', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $user = $this->sessions->credentials($data['email'], $data['password']);
        abort_unless($user, 401, 'Invalid credentials or invitation.');

        DB::transaction(function () use ($data, $user): void {
            $invite = DB::table('admin_console_invitations')->where('user_id', $user->id)
                ->whereNull('accepted_at')->where('expires_at', '>', now())->lockForUpdate()->first();
            abort_unless($invite && hash_equals($invite->token_hash, hash('sha256', $data['token']))
                && User::query()->where('is_super_admin', true)->where('activated', true)->whereKey($invite->issuer_id)->exists(),
                401, 'Invalid credentials or invitation.');
            DB::table('admin_console_invitations')->where('user_id', $user->id)->update(['accepted_at' => now()]);
            $this->audit->record($user->id, 'operator.accepted');
        }, attempts: 3);

        return response()->json(['accepted' => true]);
    }

    private function identity(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'superAdmin' => $user->is_super_admin];
    }
}
