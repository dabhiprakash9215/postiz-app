<?php

namespace App\Http\Controllers;

use App\Models\GmailAccount;
use App\Models\GmailMessage;
use App\Services\GmailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

class GmailController
{
    public function __construct(private GmailService $gmail)
    {
    }

    public function connect(Request $request): JsonResponse
    {
        if (! $this->gmail->isConfigured()) {
            return response()->json([
                'message' => 'Google OAuth credentials are missing in Laravel .env (GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET).',
            ], 422);
        }

        $org = $request->attributes->get('organization');
        $user = $request->user();
        $state = bin2hex(random_bytes(24));

        Cache::put("gmail:oauth:{$state}", [
            'organization_id' => $org->id,
            'user_id' => $user->id,
        ], now()->addMinutes(10));

        return response()->json([
            'url' => $this->gmail->authUrl($state),
        ]);
    }

    public function callback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
            'state' => ['required', 'string'],
        ]);

        $identity = Cache::pull("gmail:oauth:{$data['state']}");
        $org = $request->attributes->get('organization');

        if (! $identity || $identity['organization_id'] !== $org->id) {
            return response()->json(['message' => 'Invalid or expired Gmail OAuth state.'], 400);
        }

        try {
            $result = $this->gmail->exchangeCode($data['code']);

            $account = GmailAccount::query()->firstOrNew([
                'organization_id' => $org->id,
                'email' => $result['email'],
            ]);

            $account->user_id = $identity['user_id'];
            $account->name = $result['name'];
            $account->picture = $result['picture'];
            $account->setRawTokens($result['access_token'], $result['refresh_token']);
            $account->token_expires_at = now()->addSeconds($result['expires_in']);
            $account->save();

            $synced = $this->gmail->syncMessages($account, 25);

            return response()->json([
                'account' => $this->serializeAccount($account),
                'synced' => $synced,
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function accounts(Request $request): JsonResponse
    {
        $org = $request->attributes->get('organization');
        $accounts = GmailAccount::query()
            ->where('organization_id', $org->id)
            ->withCount('messages')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (GmailAccount $account) => $this->serializeAccount($account));

        return response()->json(['accounts' => $accounts]);
    }

    public function sync(Request $request): JsonResponse
    {
        $org = $request->attributes->get('organization');
        $accountId = $request->input('account_id');

        $query = GmailAccount::query()->where('organization_id', $org->id);
        if ($accountId) {
            $query->where('id', $accountId);
        }

        $accounts = $query->get();
        if ($accounts->isEmpty()) {
            return response()->json(['message' => 'No connected Gmail account found.'], 404);
        }

        $totalSynced = 0;
        foreach ($accounts as $account) {
            try {
                $totalSynced += $this->gmail->syncMessages($account, 30);
            } catch (Throwable $e) {
                return response()->json(['message' => "Sync failed for {$account->email}: ".$e->getMessage()], 400);
            }
        }

        return response()->json([
            'synced' => $totalSynced,
        ]);
    }

    public function messages(Request $request): JsonResponse
    {
        $org = $request->attributes->get('organization');
        $query = GmailMessage::query()
            ->where('organization_id', $org->id)
            ->with('account:id,email,name')
            ->orderByDesc('received_at');

        if ($accountId = $request->query('account_id')) {
            $query->where('gmail_account_id', $accountId);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search): void {
                $q->where('subject', 'like', "%{$search}%")
                    ->orWhere('from_email', 'like', "%{$search}%")
                    ->orWhere('from_name', 'like', "%{$search}%")
                    ->orWhere('snippet', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('unread')) {
            $query->where('is_read', false);
        }

        $messages = $query->limit(50)->get()->map(fn (GmailMessage $msg) => [
            'id' => $msg->id,
            'gmail_account_id' => $msg->gmail_account_id,
            'account_email' => $msg->account?->email,
            'thread_id' => $msg->thread_id,
            'from_email' => $msg->from_email,
            'from_name' => $msg->from_name,
            'to_email' => $msg->to_email,
            'subject' => $msg->subject,
            'snippet' => $msg->snippet,
            'is_read' => $msg->is_read,
            'has_attachments' => $msg->has_attachments,
            'labels' => $msg->labels ?? [],
            'received_at' => $msg->received_at?->toISOString(),
        ]);

        return response()->json(['messages' => $messages]);
    }

    public function showMessage(Request $request, string $id): JsonResponse
    {
        $org = $request->attributes->get('organization');
        $msg = GmailMessage::query()
            ->where('organization_id', $org->id)
            ->with('account:id,email,name')
            ->findOrFail($id);

        return response()->json([
            'id' => $msg->id,
            'gmail_account_id' => $msg->gmail_account_id,
            'account_email' => $msg->account?->email,
            'thread_id' => $msg->thread_id,
            'from_email' => $msg->from_email,
            'from_name' => $msg->from_name,
            'to_email' => $msg->to_email,
            'subject' => $msg->subject,
            'snippet' => $msg->snippet,
            'body_html' => $msg->body_html,
            'body_text' => $msg->body_text,
            'is_read' => $msg->is_read,
            'has_attachments' => $msg->has_attachments,
            'labels' => $msg->labels ?? [],
            'received_at' => $msg->received_at?->toISOString(),
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'uuid'],
            'to' => ['required', 'email'],
            'subject' => ['required', 'string', 'max:500'],
            'body' => ['required', 'string'],
            'thread_id' => ['nullable', 'string'],
        ]);

        $org = $request->attributes->get('organization');
        $account = GmailAccount::query()
            ->where('organization_id', $org->id)
            ->findOrFail($data['account_id']);

        try {
            $sent = $this->gmail->sendMessage(
                $account,
                $data['to'],
                $data['subject'],
                $data['body'],
                $data['thread_id'] ?? null
            );
            $this->gmail->syncMessages($account, 10);

            return response()->json(['sent' => true, 'id' => $sent['id'] ?? null]);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    public function disconnect(Request $request, string $id): JsonResponse
    {
        $org = $request->attributes->get('organization');
        $account = GmailAccount::query()
            ->where('organization_id', $org->id)
            ->findOrFail($id);

        $account->delete();

        return response()->json(['disconnected' => true]);
    }

    private function serializeAccount(GmailAccount $account): array
    {
        return [
            'id' => $account->id,
            'email' => $account->email,
            'name' => $account->name,
            'picture' => $account->picture,
            'messages_count' => $account->messages_count ?? $account->messages()->count(),
            'last_synced_at' => $account->last_synced_at?->toISOString(),
        ];
    }
}
