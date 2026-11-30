<?php

namespace App\Services;

use App\Models\GoogleWorkspaceAccount;
use App\Models\Post;
use App\Orchestration\Workflows;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Google Calendar and Google Sheets for scheduled posts. Every root post the
 * organization schedules becomes an event on the connected calendar (with a
 * popup and email reminder before it publishes) and a row of the connected
 * spreadsheet. The orchestrator runs the sync; the API only connects accounts
 * and starts the workflows.
 */
class GoogleWorkspaceService
{
    public const CALENDAR_WORKFLOW = 'google.calendar-sync';
    public const SHEETS_WORKFLOW = 'google.sheets-sync';
    // Queues the publish reminder of one post; reminders only run while a calendar is connected.
    public const REMINDER_WORKFLOW = 'notifications.publish-reminder-start';

    /** Event ids this app manages for scheduled posts ("p" + post uuid hex); not editable by hand. */
    public const POST_EVENT_ID = '/\Ap[0-9a-f]{32}\z/';

    /** Post states shown on the calendar; drafts and deleted posts are removed. */
    public const CALENDAR_STATES = ['QUEUE', 'PUBLISHING', 'PUBLISHED', Post::INBOX_DELIVERED, 'ERROR'];

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const CALENDAR_API = 'https://www.googleapis.com/calendar/v3/calendars/';
    private const SHEETS_API = 'https://sheets.googleapis.com/v4/spreadsheets';
    private const SHEET_TITLE = 'Posts';
    private const SHEET_ROWS = 1000;
    private const SHEET_HEADER = ['Post ID', 'Status', 'Publish date (UTC)', 'Published at (UTC)', 'Channel', 'Account', 'Content', 'Release URL', 'Error'];
    private const BACKFILL_POSTS = 200;
    private const EVENT_MINUTES = 15;

    public function isConfigured(): bool
    {
        return (bool) (config('postiz.google_client_id') && config('postiz.google_client_secret'));
    }

    public function redirectUri(): string
    {
        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');

        return $frontend.'/integrations/google/callback';
    }

    public function reminderMinutes(): int
    {
        return max(1, (int) config('postiz.publish_reminder_minutes', 15));
    }

    public function authUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET must be configured.');
        }

        $query = http_build_query([
            'client_id' => config('postiz.google_client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            // calendar.events: manage events only (no calendar settings).
            // drive.file: only the spreadsheets this app creates, not the user's Drive.
            'scope' => implode(' ', [
                'https://www.googleapis.com/auth/userinfo.email',
                'https://www.googleapis.com/auth/userinfo.profile',
                'https://www.googleapis.com/auth/calendar.events',
                'https://www.googleapis.com/auth/drive.file',
            ]),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'include_granted_scopes' => 'true',
            'state' => $state,
        ]);

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.$query;
    }

    public function exchangeCode(string $code): array
    {
        $tokenResponse = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => config('postiz.google_client_id'),
            'client_secret' => config('postiz.google_client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);

        if (! $tokenResponse->successful()) {
            throw new RuntimeException('Google OAuth token exchange failed: '.$tokenResponse->json('error_description', $tokenResponse->json('error', 'unknown error')));
        }

        $tokens = $tokenResponse->json();
        $accessToken = $tokens['access_token'] ?? null;
        if (! $accessToken) {
            throw new RuntimeException('Google OAuth response did not contain an access token.');
        }

        $profileResponse = Http::withToken($accessToken)->timeout(15)->get('https://www.googleapis.com/oauth2/v2/userinfo');
        if (! $profileResponse->successful() || ! $profileResponse->json('email')) {
            throw new RuntimeException('Failed to fetch the Google user profile.');
        }

        $profile = $profileResponse->json();

        return [
            'access_token' => $accessToken,
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'expires_in' => (int) ($tokens['expires_in'] ?? 3600),
            'scope' => (string) ($tokens['scope'] ?? ''),
            'email' => $profile['email'],
            'name' => $profile['name'] ?? $profile['email'],
            'picture' => $profile['picture'] ?? null,
        ];
    }

    public function validAccessToken(GoogleWorkspaceAccount $account): string
    {
        $accessToken = $account->getDecryptedAccessToken();
        if ($account->token_expires_at && $account->token_expires_at->gt(now()->addSeconds(60))) {
            return $accessToken;
        }

        $refreshToken = $account->getDecryptedRefreshToken();
        if (! $refreshToken) {
            return $accessToken;
        }

        $response = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'client_id' => config('postiz.google_client_id'),
            'client_secret' => config('postiz.google_client_secret'),
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Google access was revoked or expired. Reconnect the Google account.');
        }

        $data = $response->json();
        $newAccessToken = $data['access_token'] ?? null;
        if (! $newAccessToken) {
            throw new RuntimeException('Google refresh response missing access_token.');
        }

        $account->setRawTokens($newAccessToken, $data['refresh_token'] ?? null);
        $account->token_expires_at = now()->addSeconds((int) ($data['expires_in'] ?? 3600));
        $account->save();

        return $newAccessToken;
    }

    /** Best-effort revoke on disconnect, so the grant does not outlive the account row. */
    public function revoke(GoogleWorkspaceAccount $account): void
    {
        try {
            $token = $account->getDecryptedRefreshToken() ?? $account->getDecryptedAccessToken();
            Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $token]);
        } catch (\Throwable) {
            // The account is removed either way.
        }
    }

    /**
     * Creates or replaces the post's event. The event id is derived from the
     * post id, so a retried step updates the same event instead of adding one.
     */
    public function upsertCalendarEvent(GoogleWorkspaceAccount $account, Post $post): void
    {
        $token = $this->validAccessToken($account);
        $eventId = $this->eventId($post->id);
        $body = $this->eventBody($post) + ['id' => $eventId];
        $events = self::CALENDAR_API.rawurlencode($account->calendar_id ?: 'primary').'/events';

        $response = Http::withToken($token)->timeout(20)->put($events.'/'.$eventId, $body);
        if ($response->status() === 404) {
            $response = Http::withToken($token)->timeout(20)->post($events, $body);
        }

        if (! $response->successful()) {
            $this->fail($response, 'Google Calendar rejected the event');
        }
    }

    public function deleteCalendarEvent(GoogleWorkspaceAccount $account, string $postId): void
    {
        $token = $this->validAccessToken($account);
        $url = self::CALENDAR_API.rawurlencode($account->calendar_id ?: 'primary').'/events/'.$this->eventId($postId);

        $response = Http::withToken($token)->timeout(20)->delete($url);
        // 404/410: never created or already deleted.
        if (! $response->successful() && ! in_array($response->status(), [404, 410], true)) {
            $this->fail($response, 'Google Calendar could not delete the event');
        }
    }

    public function createSpreadsheet(GoogleWorkspaceAccount $account): void
    {
        $token = $this->validAccessToken($account);
        $response = Http::withToken($token)->timeout(20)->post(self::SHEETS_API, [
            'properties' => ['title' => 'Postiz - Scheduled posts'],
            'sheets' => [['properties' => ['title' => self::SHEET_TITLE, 'gridProperties' => ['frozenRowCount' => 1]]]],
        ]);

        if (! $response->successful() || ! $response->json('spreadsheetId')) {
            $this->fail($response, 'Google Sheets could not create the spreadsheet');
        }

        $account->spreadsheet_id = $response->json('spreadsheetId');
        $account->spreadsheet_url = $response->json('spreadsheetUrl');
        $account->save();
    }

    /**
     * Rewrites the spreadsheet with the organization's latest posts. A
     * spreadsheet the user deleted is created again.
     */
    public function syncSheet(GoogleWorkspaceAccount $account, bool $recreated = false): int
    {
        if (! $account->spreadsheet_id) {
            $this->createSpreadsheet($account);
            $recreated = true;
        }

        $token = $this->validAccessToken($account);
        $base = self::SHEETS_API.'/'.rawurlencode($account->spreadsheet_id).'/values/';
        $clear = Http::withToken($token)->timeout(20)->post($base.rawurlencode(self::SHEET_TITLE).':clear');
        $missing = in_array($clear->json('error.status'), ['NOT_FOUND', 'PERMISSION_DENIED', 'INVALID_ARGUMENT'], true);
        if (! $recreated && in_array($clear->status(), [400, 403, 404], true) && $missing) {
            // The spreadsheet (or its "Posts" tab) was deleted or is no longer shared with the app.
            $this->createSpreadsheet($account);

            return $this->syncSheet($account, true);
        }
        if (! $clear->successful()) {
            $this->fail($clear, 'Google Sheets could not clear the sheet');
        }

        $rows = $this->sheetRows($account);
        // RAW keeps post text that starts with "=" as text, never a formula.
        $write = Http::withToken($token)->timeout(30)
            ->put($base.rawurlencode(self::SHEET_TITLE.'!A1').'?valueInputOption=RAW', [
                'range' => self::SHEET_TITLE.'!A1',
                'majorDimension' => 'ROWS',
                'values' => [self::SHEET_HEADER, ...$rows],
            ]);

        if (! $write->successful()) {
            $this->fail($write, 'Google Sheets could not write the posts');
        }

        $account->forceFill(['last_synced_at' => now(), 'last_error' => null])->save();

        return count($rows);
    }

    /**
     * Starts a full sync of one account: one calendar job per upcoming post
     * and a sheet rewrite. Used after connecting and by "Sync now".
     */
    public function queueFullSync(GoogleWorkspaceAccount $account): int
    {
        $queued = 0;
        if ($account->calendar_enabled) {
            Post::query()->where('organization_id', $account->organization_id)->where('created_by_user_id', $account->user_id)->whereNull('parent_post_id')
                ->where('state', 'QUEUE')->where('publish_date', '>', now())
                ->orderBy('publish_date')->limit(self::BACKFILL_POSTS)->pluck('id')
                ->each(function (string $postId) use ($account, &$queued): void {
                    // Keyed per account and post, so repeated "Sync now" clicks do not pile up jobs.
                    Workflows::start(self::CALENDAR_WORKFLOW, [
                        'post_id' => $postId, 'organization_id' => $account->organization_id, 'account_id' => $account->id,
                    ], self::CALENDAR_WORKFLOW.':'.$account->id.':'.$postId);
                    // Posts scheduled before the calendar was connected get their reminder too.
                    Workflows::start(self::REMINDER_WORKFLOW, [
                        'post_id' => $postId, 'organization_id' => $account->organization_id,
                    ], self::REMINDER_WORKFLOW.':'.$postId);
                    $queued++;
                });
        }
        if ($account->sheets_enabled) {
            Workflows::wake(self::SHEETS_WORKFLOW, [
                'account_id' => $account->id, 'organization_id' => $account->organization_id,
            ], self::SHEETS_WORKFLOW.':'.$account->id, $account->organization_id);
        }

        return $queued;
    }

    /**
     * The account's calendar events between two dates, recurring events
     * expanded, in start order. Post events are flagged as managed.
     *
     * @return list<array<string, mixed>>
     */
    public function listEvents(GoogleWorkspaceAccount $account, Carbon $from, Carbon $to): array
    {
        $token = $this->validAccessToken($account);
        $response = Http::withToken($token)->timeout(20)->get($this->eventsUrl($account), [
            'timeMin' => $from->copy()->utc()->toRfc3339String(),
            'timeMax' => $to->copy()->utc()->toRfc3339String(),
            'singleEvents' => 'true',
            'orderBy' => 'startTime',
            'maxResults' => 250,
        ]);
        if (! $response->successful()) {
            $this->fail($response, 'Google Calendar could not list the events');
        }

        return collect($response->json('items', []))
            ->filter(fn ($event) => is_array($event) && ($event['status'] ?? '') !== 'cancelled')
            ->map(fn (array $event) => $this->serializeEvent($event))->values()->all();
    }

    /** @param array{summary: string, description?: ?string, location?: ?string, start: string, end: string, all_day?: bool, time_zone?: ?string, reminder_minutes?: ?int} $data */
    public function createEvent(GoogleWorkspaceAccount $account, array $data): array
    {
        $token = $this->validAccessToken($account);
        $response = Http::withToken($token)->timeout(20)->post($this->eventsUrl($account), $this->userEventBody($data));
        if (! $response->successful()) {
            $this->fail($response, 'Google Calendar could not create the event');
        }

        return $this->serializeEvent($response->json());
    }

    /** PATCH keeps what this form does not edit (attendees, colour, conferencing). */
    public function updateEvent(GoogleWorkspaceAccount $account, string $eventId, array $data): array
    {
        $token = $this->validAccessToken($account);
        $response = Http::withToken($token)->timeout(20)->patch($this->eventsUrl($account).'/'.rawurlencode($eventId), $this->userEventBody($data, true));
        if (! $response->successful()) {
            $this->fail($response, 'Google Calendar could not update the event');
        }

        return $this->serializeEvent($response->json());
    }

    public function deleteEvent(GoogleWorkspaceAccount $account, string $eventId): void
    {
        $token = $this->validAccessToken($account);
        $response = Http::withToken($token)->timeout(20)->delete($this->eventsUrl($account).'/'.rawurlencode($eventId));
        if (! $response->successful() && ! in_array($response->status(), [404, 410], true)) {
            $this->fail($response, 'Google Calendar could not delete the event');
        }
    }

    private function eventsUrl(GoogleWorkspaceAccount $account): string
    {
        return self::CALENDAR_API.rawurlencode($account->calendar_id ?: 'primary').'/events';
    }

    /**
     * Switching between all-day and timed sends the other field as null, which
     * a PATCH needs to clear it; an insert leaves the nulls out.
     */
    private function userEventBody(array $data, bool $patch = false): array
    {
        $timeZone = ($data['time_zone'] ?? null) ?: 'UTC';
        if ($data['all_day'] ?? false) {
            // All-day events end on the day after the last day (exclusive end date).
            $start = ['date' => Carbon::parse($data['start'])->toDateString(), 'dateTime' => null];
            $end = ['date' => Carbon::parse($data['end'])->addDay()->toDateString(), 'dateTime' => null];
        } else {
            $start = ['dateTime' => Carbon::parse($data['start'])->utc()->toRfc3339String(), 'timeZone' => $timeZone, 'date' => null];
            $end = ['dateTime' => Carbon::parse($data['end'])->utc()->toRfc3339String(), 'timeZone' => $timeZone, 'date' => null];
        }
        if (! $patch) {
            $start = array_filter($start, fn ($value) => $value !== null);
            $end = array_filter($end, fn ($value) => $value !== null);
        }
        $minutes = $data['reminder_minutes'] ?? null;

        return [
            'summary' => $data['summary'],
            'description' => (string) ($data['description'] ?? ''),
            'location' => (string) ($data['location'] ?? ''),
            'start' => $start,
            'end' => $end,
            'reminders' => $minutes === null ? ['useDefault' => true] : [
                'useDefault' => false,
                'overrides' => [['method' => 'popup', 'minutes' => $minutes], ['method' => 'email', 'minutes' => $minutes]],
            ],
        ];
    }

    private function serializeEvent(array $event): array
    {
        $allDay = isset($event['start']['date']);
        $overrides = $event['reminders']['overrides'] ?? [];
        $id = (string) ($event['id'] ?? '');

        return [
            'id' => $id,
            'summary' => (string) ($event['summary'] ?? '(No title)'),
            'description' => (string) ($event['description'] ?? ''),
            'location' => (string) ($event['location'] ?? ''),
            'all_day' => $allDay,
            'start' => $allDay ? $event['start']['date'] : ($event['start']['dateTime'] ?? null),
            // Shown as the last day of an all-day event, not Google's exclusive end date.
            'end' => $allDay ? Carbon::parse($event['end']['date'])->subDay()->toDateString() : ($event['end']['dateTime'] ?? null),
            'reminder_minutes' => ($event['reminders']['useDefault'] ?? true) ? null : ($overrides[0]['minutes'] ?? null),
            'html_link' => $event['htmlLink'] ?? null,
            'managed' => preg_match(self::POST_EVENT_ID, $id) === 1 || isset($event['extendedProperties']['private']['postizPostId']),
        ];
    }

    /** Google event ids are base32hex (0-9, a-v): "p" plus the uuid's hex digits. */
    public function eventId(string $postId): string
    {
        return 'p'.str_replace('-', '', strtolower($postId));
    }

    private function eventBody(Post $post): array
    {
        $connection = $post->connection;
        $provider = $connection ? ucfirst($connection->provider) : 'Social';
        $label = match ($post->state) {
            'PUBLISHED', Post::INBOX_DELIVERED => 'Published',
            'ERROR' => 'Failed',
            'PUBLISHING' => 'Publishing',
            default => 'Scheduled',
        };
        $frontend = rtrim((string) (config('postiz.frontend_url') ?: config('app.url')), '/');
        $description = Str::limit((string) $post->content, 4000);
        if ($post->release_url) {
            $description .= "\n\nPublished at: ".$post->release_url;
        }
        if ($post->state === 'ERROR' && $post->last_error) {
            $description .= "\n\nError: ".$post->last_error;
        }
        $description .= "\n\nOpen in Postiz: ".$frontend.'/launches';
        $minutes = $this->reminderMinutes();

        return [
            'summary' => "[$label] $provider post".($connection ? ' - '.$connection->handle : ''),
            'description' => $description,
            'start' => ['dateTime' => $post->publish_date->copy()->utc()->toRfc3339String(), 'timeZone' => 'UTC'],
            'end' => ['dateTime' => $post->publish_date->copy()->utc()->addMinutes(self::EVENT_MINUTES)->toRfc3339String(), 'timeZone' => 'UTC'],
            'status' => 'confirmed',
            'transparency' => 'transparent',
            'reminders' => [
                'useDefault' => false,
                'overrides' => [
                    ['method' => 'popup', 'minutes' => $minutes],
                    ['method' => 'email', 'minutes' => $minutes],
                ],
            ],
            'extendedProperties' => ['private' => ['postizPostId' => $post->id]],
            'source' => ['title' => 'Postiz', 'url' => $frontend.'/launches'],
        ];
    }

    /** @return list<list<string>> */
    private function sheetRows(GoogleWorkspaceAccount $account): array
    {
        return Post::query()->with('connection')->where('organization_id', $account->organization_id)
            ->where('created_by_user_id', $account->user_id)->whereNull('parent_post_id')
            ->orderByDesc('publish_date')->orderByDesc('id')->limit(self::SHEET_ROWS)->get()
            ->map(fn (Post $post) => [
                $post->id,
                $post->state,
                $post->publish_date?->copy()->utc()->format('Y-m-d H:i'),
                $post->published_at?->copy()->utc()->format('Y-m-d H:i') ?? '',
                $post->connection ? ucfirst($post->connection->provider) : '',
                $post->connection?->handle ?? '',
                Str::limit((string) $post->content, 5000),
                (string) ($post->release_url ?? ''),
                (string) ($post->last_error ?? ''),
            ])->all();
    }

    /**
     * Rate limits and Google outages throw the client's RequestException, which
     * the workflows retry; any other rejection is permanent until the user acts.
     */
    private function fail(Response $response, string $message): never
    {
        if ($response->status() === 429 || $response->serverError()) {
            $response->throw();
        }

        throw new RuntimeException($message.': '.$this->apiError($response->json()));
    }

    private function apiError(mixed $json): string
    {
        $message = is_array($json) ? (data_get($json, 'error.message') ?? data_get($json, 'error')) : null;

        return is_string($message) && $message !== '' ? Str::limit($message, 200) : 'unknown error';
    }
}
