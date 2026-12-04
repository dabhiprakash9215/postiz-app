<?php

namespace App\Http\Controllers;

use App\Models\GoogleWorkspaceAccount;
use App\Policies\MembershipPolicy;
use App\Services\GoogleWorkspaceService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Connects Google accounts for Google Calendar events and Google Sheets export of scheduled posts. */
class GoogleWorkspaceController
{
    private const MAX_EVENT_RANGE_DAYS = 92;

    public function __construct(private GoogleWorkspaceService $google)
    {
    }

    public function connect(Request $request): JsonResponse
    {
        $this->requireMember($request);
        if (! $this->google->isConfigured()) {
            return response()->json([
                'message' => 'Google OAuth credentials are missing in Laravel .env (GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET).',
            ], 422);
        }

        $org = $request->attributes->get('organization');
        $state = bin2hex(random_bytes(24));
        $driveOnly = $request->boolean('drive');

        Cache::put("google-workspace:oauth:{$state}", [
            'organization_id' => $org->id,
            'user_id' => $request->user()->id,
            'drive_only' => $driveOnly,
        ], now()->addMinutes(10));

        return response()->json(['url' => $this->google->authUrl($state, $driveOnly)]);
    }

    public function callback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2048'],
            'state' => ['required', 'string', 'max:128'],
        ]);
        $this->requireMember($request);

        $identity = Cache::pull("google-workspace:oauth:{$data['state']}");
        $org = $request->attributes->get('organization');

        if (! $identity || $identity['organization_id'] !== $org->id || $identity['user_id'] !== $request->user()->id) {
            return response()->json(['message' => 'Invalid or expired Google OAuth state.'], 400);
        }

        try {
            $result = $this->google->exchangeCode($data['code']);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        $granted = explode(' ', $result['scope']);
        $calendarGranted = in_array('https://www.googleapis.com/auth/calendar.events', $granted, true);
        $driveGranted = in_array(GoogleWorkspaceService::DRIVE_SCOPE, $granted, true);
        $driveOnly = (bool) ($identity['drive_only'] ?? false);
        if ($driveOnly && ! $driveGranted) {
            return response()->json(['message' => 'Allow Google Drive access to upload media.'], 422);
        }
        if (! $calendarGranted && ! $driveGranted) {
            return response()->json(['message' => 'Allow Google Calendar or Google Sheets access to connect the account.'], 422);
        }

        $account = GoogleWorkspaceAccount::query()->firstOrNew([
            'organization_id' => $org->id,
            'user_id' => $identity['user_id'],
            'email' => $result['email'],
        ]);
        $account->name = $result['name'];
        $account->picture = $result['picture'];
        $account->setRawTokens($result['access_token'], $result['refresh_token']);
        $account->token_expires_at = now()->addSeconds($result['expires_in']);
        $account->drive_granted = $driveGranted;
        if (! $driveOnly || ! $account->exists) {
            $account->calendar_enabled = ! $driveOnly && $calendarGranted;
            $account->sheets_enabled = ! $driveOnly && $driveGranted;
        }
        $account->last_error = null;
        $account->save();

        if (! $driveOnly && $account->sheets_enabled && ! $account->spreadsheet_id) {
            try {
                $this->google->createSpreadsheet($account);
            } catch (Throwable $e) {
                Log::info('Google spreadsheet could not be created', ['account_id' => $account->id, 'error' => $e->getMessage()]);
                $account->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 250)])->save();
            }
        }

        $queued = $driveOnly ? 0 : $this->google->queueFullSync($account);

        return response()->json([
            'account' => $this->serializeAccount($account),
            'queued' => $queued,
            'returnTo' => $driveOnly ? '/media' : '/google-workspace',
        ]);
    }

    public function accounts(Request $request): JsonResponse
    {
        $this->requireMember($request);
        $org = $request->attributes->get('organization');
        $accounts = GoogleWorkspaceAccount::query()
            ->where('organization_id', $org->id)
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (GoogleWorkspaceAccount $account) => $this->serializeAccount($account));

        return response()->json([
            'accounts' => $accounts,
            'reminder_minutes' => $this->google->reminderMinutes(),
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'calendar_enabled' => ['sometimes', 'boolean'],
            'sheets_enabled' => ['sometimes', 'boolean'],
        ]);

        $account = $this->ownAccount($request, $id);

        $account->fill($data)->save();
        if ($account->wasChanged(['calendar_enabled', 'sheets_enabled'])) {
            $this->google->queueFullSync($account);
        }

        return response()->json(['account' => $this->serializeAccount($account)]);
    }

    public function sync(Request $request, string $id): JsonResponse
    {
        $account = $this->ownAccount($request, $id);

        return response()->json(['queued' => $this->google->queueFullSync($account)]);
    }

    public function disconnect(Request $request, string $id): JsonResponse
    {
        $account = $this->ownAccount($request, $id);

        $this->google->revoke($account);
        $account->delete();

        return response()->json(['disconnected' => true]);
    }

    public function events(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = isset($data['from']) ? Carbon::parse($data['from']) : now()->startOfDay();
        $to = isset($data['to']) ? Carbon::parse($data['to']) : $from->copy()->addDays(30);
        abort_unless($to->gt($from), 422, 'The end of the range must be after its start.');
        abort_if($from->diffInDays($to) > self::MAX_EVENT_RANGE_DAYS, 422, 'Pick a range of at most '.self::MAX_EVENT_RANGE_DAYS.' days.');

        $account = $this->calendarAccount($request, $id);

        return $this->calendarCall(fn () => response()->json([
            'events' => $this->google->listEvents($account, $from, $to),
        ]));
    }

    public function storeEvent(Request $request, string $id): JsonResponse
    {
        $data = $request->validate($this->eventRules());
        $account = $this->calendarAccount($request, $id);

        return $this->calendarCall(fn () => response()->json([
            'event' => $this->google->createEvent($account, $data),
        ], 201));
    }

    public function updateEvent(Request $request, string $id, string $eventId): JsonResponse
    {
        $data = $request->validate($this->eventRules());
        $account = $this->calendarAccount($request, $id);
        $this->requireUserEvent($eventId);

        return $this->calendarCall(fn () => response()->json([
            'event' => $this->google->updateEvent($account, $eventId, $data),
        ]));
    }

    public function destroyEvent(Request $request, string $id, string $eventId): JsonResponse
    {
        $account = $this->calendarAccount($request, $id);
        $this->requireUserEvent($eventId);

        return $this->calendarCall(function () use ($account, $eventId): JsonResponse {
            $this->google->deleteEvent($account, $eventId);

            return response()->json(['deleted' => true]);
        });
    }

    private function eventRules(): array
    {
        return [
            'summary' => ['required', 'string', 'max:1024'],
            'description' => ['nullable', 'string', 'max:8000'],
            'location' => ['nullable', 'string', 'max:1024'],
            'all_day' => ['sometimes', 'boolean'],
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after_or_equal:start'],
            'time_zone' => ['nullable', 'timezone:all'],
            'reminder_minutes' => ['nullable', 'integer', 'min:0', 'max:40320'],
        ];
    }

    /** Every active member may use Google Calendar and Sheets with their own Google account. */
    private function requireMember(Request $request): void
    {
        abort_unless(MembershipPolicy::mayUseGoogleWorkspace($request->attributes->get('membership')), 403);
    }

    /**
     * An account the current member connected. Anyone else's account (admins included) is a
     * 404, so its existence is not revealed either.
     */
    private function ownAccount(Request $request, string $id): GoogleWorkspaceAccount
    {
        $this->requireMember($request);

        return GoogleWorkspaceAccount::query()
            ->where('organization_id', $request->attributes->get('organization')->id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);
    }

    /** The current member's account with Google Calendar turned on, or 403/404/422. */
    private function calendarAccount(Request $request, string $id): GoogleWorkspaceAccount
    {
        $account = $this->ownAccount($request, $id);
        abort_unless($account->calendar_enabled, 422, 'Turn on Google Calendar for this account first.');

        return $account;
    }

    /** Events of scheduled posts follow the post; edit the post instead. */
    private function requireUserEvent(string $eventId): void
    {
        abort_if(preg_match(GoogleWorkspaceService::POST_EVENT_ID, $eventId) === 1, 409, 'This event belongs to a scheduled post. Edit the post instead.');
    }

    private function calendarCall(callable $call): JsonResponse
    {
        try {
            return $call();
        } catch (ConnectionException|RequestException) {
            return response()->json(['message' => 'Google Calendar is not reachable right now. Try again in a minute.'], 503);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    private function serializeAccount(GoogleWorkspaceAccount $account): array
    {
        return [
            'id' => $account->id,
            'email' => $account->email,
            'name' => $account->name,
            'picture' => $account->picture,
            'calendar_enabled' => $account->calendar_enabled,
            'sheets_enabled' => $account->sheets_enabled,
            'drive_granted' => $account->drive_granted,
            'spreadsheet_url' => $account->spreadsheet_url,
            'last_error' => $account->last_error,
            'last_synced_at' => $account->last_synced_at?->toISOString(),
        ];
    }
}
