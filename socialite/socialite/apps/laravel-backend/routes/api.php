<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\GmailController;
use App\Http\Controllers\GoogleWorkspaceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\AuthenticateDashboard;
use App\Http\Middleware\AuthenticatePublicApi;
use App\Http\Middleware\CheckRequestOrigin;
use App\Http\Middleware\SelectOrganization;
use App\Social\DirectChannels;
use App\Social\InstagramMedia;
use Illuminate\Support\Facades\Route;

Route::get('health', [HealthController::class, 'health']);
Route::get('ready', [HealthController::class, 'ready']);
Route::get('instagram-media/{post}/{media}', [InstagramMedia::class, 'show'])
    ->whereUuid(['post', 'media'])->middleware('signed:relative')->name('instagram.media');

Route::prefix('public/v1')->name('public.')->middleware(['throttle:90,1,postiz-public:', AuthenticatePublicApi::class])->group(function (): void {
    Route::get('me', function (\Illuminate\Http\Request $request) {
        $organization = $request->attributes->get('organization');

        return response()->json(['organization' => ['id' => $organization->id, 'name' => $organization->name], 'user' => null]);
    })->name('me');
    Route::get('is-connected', fn () => response()->json(['connected' => true]))->name('connected');
    Route::get('integrations', [IntegrationController::class, 'publicIndex'])->name('integrations');
    Route::get('posts', [PostController::class, 'calendar'])->name('posts.index');
    Route::post('posts', [PostController::class, 'save'])->name('posts.save');
    Route::delete('posts/group/{group}', [PostController::class, 'deleteDraft'])->name('posts.delete-group');
    Route::delete('posts/{id}', [PostController::class, 'deleteById'])->whereUuid('id')->name('posts.delete');
    Route::post('upload', [MediaController::class, 'upload'])->name('upload');
    Route::get('media', [MediaController::class, 'index'])->name('media.index');
    Route::get('media/{id}/file', [MediaController::class, 'file'])->whereUuid('id')->name('media.file');
    Route::get('media/{id}/status', [MediaController::class, 'status'])->whereUuid('id')->name('media.status');
});

Route::middleware(CheckRequestOrigin::class)->group(function (): void {
    Route::prefix('auth')->controller(AuthController::class)->group(function (): void {
        Route::get('can-register', 'canRegister');
        Route::get('attribution', 'attribution');
        Route::get('oauth/{provider}', 'oauthRedirect');
        Route::get('oauth/{provider}/callback', 'oauthCallback');
        Route::middleware('throttle:15,1')->group(function (): void {
            Route::post('register', 'register');
            Route::post('login', 'login');
            Route::post('activate', 'activate');
            Route::post('resend-activation', 'resendActivation');
            Route::post('forgot', 'forgot');
            Route::post('forgot-return', 'resetPassword');
        });
    });

    Route::post('user/logout', [AuthController::class, 'logout']);
    Route::middleware(AuthenticateDashboard::class)->group(function (): void {
        Route::prefix('user')->controller(UserController::class)->group(function (): void {
            Route::get('organizations', 'organizations');
            Route::post('change-org', 'changeOrganization');
            Route::post('join-org', 'joinOrganization')->middleware('throttle:20,1');
            Route::get('personal', 'personal');
            Route::post('personal', 'updatePersonal');
            Route::post('timezone', 'timezone');
            Route::get('self', 'self')->middleware(SelectOrganization::class);
            Route::post('api-key/rotate', 'rotateApiKey')->middleware([SelectOrganization::class, 'throttle:10,1,postiz-key-rotation:']);
            Route::get('email-notifications', 'emailNotifications');
            Route::post('email-notifications', 'updateEmailNotifications');
            Route::get('delete-account-info', fn () => response()->json(['hasSubscription' => false, 'hasAdditionalMembers' => false]));
            Route::get('oauth-app', fn () => response()->json(null));
        });
        Route::middleware(SelectOrganization::class)->prefix('settings/team')->controller(TeamController::class)->group(function (): void {
            Route::get('/', 'index');
            Route::post('/', 'invite')->middleware('throttle:20,1');
            Route::delete('{userId}', 'remove')->whereUuid('userId');
        });

        Route::middleware(SelectOrganization::class)->group(function (): void {
            Route::get('analytics/{id}', [AnalyticsController::class, 'channel'])->whereUuid('id');
            Route::get('analytics/post/{id}', [AnalyticsController::class, 'post'])->whereUuid('id');
            Route::prefix('integrations')->controller(IntegrationController::class)->group(function (): void {
                Route::get('/', 'catalog');
                Route::get('list', 'index');
                Route::get('social/bluesky', 'begin')->middleware('throttle:20,1');
                Route::post('social-connect/bluesky', 'connect')->middleware('throttle:20,1');
                Route::get('social/mastodon', 'beginMastodon')->middleware('throttle:20,1,postiz-mastodon:');
                Route::post('social-connect/mastodon', 'connectMastodon')->middleware('throttle:20,1,postiz-mastodon:');
                Route::get('social/{provider}', 'beginDirect')->whereIn('provider', DirectChannels::identifiers())->middleware('throttle:20,1');
                Route::post('social-connect/{provider}', 'connectDirect')->whereIn('provider', DirectChannels::identifiers())->middleware('throttle:20,1');
                Route::post('provider/{selection}/connect', 'finishPage')->where('selection', '[a-f0-9]{64}')->middleware('throttle:20,1');
                Route::post('function', 'providerFunction')->middleware('throttle:30,1,postiz-provider-function:');
                Route::get('{provider}/internal-plugs', fn () => response()->json(['internalPlugs' => []]))->whereIn('provider', ['bluesky', 'mastodon', ...DirectChannels::identifiers()]);
                Route::get('{id}', 'show')->whereUuid('id');
                Route::delete('/', 'disconnect');
            });

            Route::prefix('media')->controller(MediaController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::post('upload-server', 'upload');
                Route::post('upload-simple', 'upload');
                Route::post('information', 'information');
                Route::get('video-options', fn () => response()->json([]));
                Route::get('{id}/file', 'file')->whereUuid('id');
                Route::get('{id}/status', 'status')->whereUuid('id');
                Route::delete('{id}', 'delete')->whereUuid('id');
            });

            Route::prefix('posts')->controller(PostController::class)->group(function (): void {
                Route::get('/', 'calendar');
                Route::get('list', 'index');
                Route::get('group/{group}', 'group');
                Route::get('{id}', 'show')->whereUuid('id');
                Route::get('{id}/release-url', 'releaseUrl')->whereUuid('id');
                Route::get('{id}/statistics', 'statistics')->whereUuid('id');
                Route::put('{id}/date', 'changeDate')->whereUuid('id');
                Route::post('valid', 'validatePost');
                Route::post('/', 'save');
                Route::delete('{group}', 'deleteDraft');
                Route::get('find-slot/{id?}', fn () => response()->json(['date' => now()->addMinutes(5)->startOfMinute()->toISOString()]));
                Route::get('tags', fn () => response()->json(['tags' => []]));
                Route::post('should-shortlink', fn () => response()->json(['ask' => false]));
            });
            Route::get('settings/shortlink', fn () => response()->json(['shortlink' => 'NO']));
            Route::get('sets', fn () => response()->json([]));
            Route::get('signatures', fn () => response()->json([]));
            Route::get('signatures/default', fn () => response()->json((object) []));
            Route::get('third-party', fn () => response()->json([]));
            Route::get('third-party/list', fn () => response()->json([]));
            Route::get('announcements', fn () => response()->json([]));
            Route::get('notifications', [NotificationController::class, 'count']);
            Route::get('notifications/list', [NotificationController::class, 'list']);
            Route::get('autopost', fn () => response()->json([]));
            Route::get('webhooks', fn () => response()->json([]));

            Route::prefix('gmail')->controller(GmailController::class)->group(function (): void {
                Route::get('connect', 'connect');
                Route::post('callback', 'callback');
                Route::get('accounts', 'accounts');
                Route::post('sync', 'sync');
                Route::get('messages', 'messages');
                Route::get('messages/{id}', 'showMessage')->whereUuid('id');
                Route::post('send', 'send');
                Route::delete('accounts/{id}', 'disconnect')->whereUuid('id');
            });

            Route::prefix('google-workspace')->controller(GoogleWorkspaceController::class)->group(function (): void {
                Route::get('connect', 'connect')->middleware('throttle:20,1');
                Route::post('callback', 'callback')->middleware('throttle:20,1');
                Route::get('accounts', 'accounts');
                Route::put('accounts/{id}', 'update')->whereUuid('id');
                Route::post('accounts/{id}/sync', 'sync')->whereUuid('id')->middleware('throttle:10,1');
                Route::delete('accounts/{id}', 'disconnect')->whereUuid('id');
                Route::get('accounts/{id}/events', 'events')->whereUuid('id');
                Route::post('accounts/{id}/events', 'storeEvent')->whereUuid('id')->middleware('throttle:30,1');
                Route::put('accounts/{id}/events/{eventId}', 'updateEvent')->whereUuid('id')->where('eventId', '[A-Za-z0-9_]{1,1024}')->middleware('throttle:30,1');
                Route::delete('accounts/{id}/events/{eventId}', 'destroyEvent')->whereUuid('id')->where('eventId', '[A-Za-z0-9_]{1,1024}')->middleware('throttle:30,1');
            });
        });
    });
});
