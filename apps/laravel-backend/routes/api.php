<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutoPostController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ClippingController;
use App\Http\Controllers\CopilotController;
use App\Http\Controllers\GmailController;
use App\Http\Controllers\GoogleWorkspaceController;
use App\Http\Controllers\DriveMediaController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OAuthAppController;
use App\Http\Controllers\OAuthServerController;
use App\Http\Controllers\PlugController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\PublicApiController;
use App\Http\Controllers\SetController;
use App\Http\Controllers\SignatureController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\ThirdPartyController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebhookController;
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
Route::get('signed-media/{post}/{media}', [MediaController::class, 'signedMedia'])
    ->whereUuid(['post', 'media'])->middleware('signed:relative')->name('signed.media');
Route::post('media-widget/upload', [MediaController::class, 'widgetUpload'])->middleware('throttle:30,1');
Route::get('media-widget/status', [MediaController::class, 'widgetStatus']);
Route::get('integrations/public/connect/{token}', [IntegrationController::class, 'getConnectLink']);
Route::post('integrations/public/connect/{token}', [IntegrationController::class, 'startConnectLink'])->middleware('throttle:30,1');
Route::post('integrations/facebook/data-deletion', [IntegrationController::class, 'facebookDataDeletion'])->middleware('throttle:30,1');
Route::post('stripe', [BillingController::class, 'webhook']);
Route::post('payment/{provider}', [BillingController::class, 'webhook']);
Route::get('public/posts/{id}', [PublicApiController::class, 'publicPostPreview']);
Route::get('public/posts/{id}/comments', [PublicApiController::class, 'publicPostComments'])->whereUuid('id');

Route::prefix('oauth')->controller(OAuthServerController::class)->group(function (): void {
    Route::post('register', 'register')->middleware('throttle:20,1');
    Route::get('authorize', 'authorize');
    Route::post('authorize/self-hosted', 'authorizeSelfHosted')->middleware('throttle:30,1');
    Route::post('token', 'token')->middleware('throttle:60,1');
    Route::match(['GET', 'POST'], 'userinfo', 'userinfo');
    Route::get('hubspot/callback', 'hubspotCallback');
});

Route::prefix('public/v1')->name('public.')->middleware(['throttle:90,1,postiz-public:', AuthenticatePublicApi::class])->group(function (): void {
    Route::get('me', function (\Illuminate\Http\Request $request) {
        $organization = $request->attributes->get('organization');

        return response()->json([
            'organization' => ['id' => $organization->id, 'name' => $organization->name],
            'user' => $request->attributes->get('oauth_user_id'),
        ]);
    })->name('me');
    Route::get('is-connected', fn () => response()->json(['connected' => true]))->name('connected');
    Route::get('groups', [PublicApiController::class, 'groups'])->name('groups');
    Route::get('integrations', [IntegrationController::class, 'publicIndex'])->name('integrations');
    Route::get('social/{provider}', [IntegrationController::class, 'beginDirect'])->whereIn('provider', DirectChannels::identifiers())->name('social.begin');
    Route::post('integrations/connect', [PublicApiController::class, 'createConnectLink'])->name('integrations.connect');
    Route::delete('integrations/{id}', [PublicApiController::class, 'deleteIntegration'])->whereUuid('id')->name('integrations.delete');
    Route::get('integration-settings/{id}', [PublicApiController::class, 'integrationSettings'])->whereUuid('id')->name('integrations.settings');
    Route::post('integration-trigger/{id}', [PublicApiController::class, 'integrationTrigger'])->whereUuid('id')->name('integrations.trigger');
    Route::get('find-slot/{id?}', [PostController::class, 'findSlot'])->name('find-slot');
    Route::get('posts', [PostController::class, 'calendar'])->name('posts.index');
    Route::post('posts', [PostController::class, 'save'])->name('posts.save');
    Route::get('posts/{id}/missing', [PostController::class, 'missing'])->whereUuid('id')->name('posts.missing');
    Route::put('posts/{id}/settings', [PublicApiController::class, 'updatePostSettings'])->whereUuid('id')->name('posts.settings');
    Route::put('posts/{id}/attachments', [PublicApiController::class, 'updatePostAttachments'])->whereUuid('id')->name('posts.attachments');
    Route::put('posts/{id}/status', [PublicApiController::class, 'updatePostStatus'])->whereUuid('id')->name('posts.status');
    Route::put('posts/{id}/release-id', [PostController::class, 'updateReleaseId'])->whereUuid('id')->name('posts.release-id');
    Route::delete('posts/group/{group}', [PostController::class, 'deleteDraft'])->name('posts.delete-group');
    Route::delete('posts/{id}', [PostController::class, 'deleteById'])->whereUuid('id')->name('posts.delete');
    Route::post('upload', [MediaController::class, 'upload'])->name('upload');
    Route::post('upload-from-url', [PublicApiController::class, 'uploadFromUrl'])->name('upload-url');
    Route::get('media', [MediaController::class, 'index'])->name('media.index');
    Route::get('media/{id}/file', [MediaController::class, 'file'])->whereUuid('id')->name('media.file');
    Route::get('media/{id}/status', [MediaController::class, 'status'])->whereUuid('id')->name('media.status');
    Route::post('generate-video', [MediaController::class, 'generateVideo'])->name('video.generate');
    Route::post('video/function', [MediaController::class, 'videoFunction'])->name('video.function');
    Route::get('clipping', [ClippingController::class, 'index'])->name('clipping.index');
    Route::post('clipping', [ClippingController::class, 'start'])->name('clipping.start');
    Route::get('clipping/{id}', [ClippingController::class, 'show'])->whereUuid('id')->name('clipping.show');
    Route::get('analytics/{id}', [AnalyticsController::class, 'channel'])->whereUuid('id')->name('analytics.channel');
    Route::get('analytics/post/{id}', [AnalyticsController::class, 'post'])->whereUuid('id')->name('analytics.post');
    Route::get('notifications', [PublicApiController::class, 'notifications'])->name('notifications');
    Route::get('users', [PublicApiController::class, 'users'])->name('users');
    Route::get('debug/posts/{id}', [PublicApiController::class, 'debugPost'])->whereUuid('id')->name('debug.post');
    Route::get('debug/account', [PublicApiController::class, 'debugAccount'])->name('debug.account');
    Route::get('debug/channels', [PublicApiController::class, 'debugChannels'])->name('debug.channels');
    Route::get('debug/activity', [PublicApiController::class, 'debugActivity'])->name('debug.activity');
    Route::post('credits/reset', [PublicApiController::class, 'resetCredits'])->name('credits.reset');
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
            Route::get('delete-account-info', 'deleteAccountInfo');
            Route::post('delete-account', 'deleteAccount');
            Route::get('chatbase-token', 'chatbaseToken');
            Route::get('impersonate', 'getImpersonate');
            Route::post('impersonate', 'setImpersonate');
            Route::post('switch', 'switchUser');
            Route::post('t', 'trackEvent');
            Route::get('subscription/tiers', 'subscriptionTiers');
            Route::get('subscription', 'subscription')->middleware(SelectOrganization::class);
        });
        Route::prefix('user/approved-apps')->controller(OAuthAppController::class)->group(function (): void {
            Route::get('/', 'approvedApps');
            Route::delete('{id}', 'revokeApprovedApp')->whereUuid('id');
        });
        Route::middleware(SelectOrganization::class)->prefix('user/oauth-app')->controller(OAuthAppController::class)->group(function (): void {
            Route::get('/', 'show');
            Route::post('/', 'store');
            Route::put('/', 'update');
            Route::delete('/', 'destroy');
            Route::post('rotate-secret', 'rotateSecret');
        });
        Route::middleware(SelectOrganization::class)->prefix('settings/team')->controller(TeamController::class)->group(function (): void {
            Route::get('/', 'index');
            Route::post('/', 'invite')->middleware('throttle:20,1');
            Route::post('add', 'addExistingMember')->middleware('throttle:20,1');
            Route::delete('{userId}', 'remove')->whereUuid('userId');
        });

        Route::middleware(SelectOrganization::class)->group(function (): void {
            Route::get('analytics/{id}', [AnalyticsController::class, 'channel'])->whereUuid('id');
            Route::get('analytics/post/{id}', [AnalyticsController::class, 'post'])->whereUuid('id');
            Route::prefix('integrations')->controller(IntegrationController::class)->group(function (): void {
                Route::get('/', 'catalog');
                Route::get('list', 'index');
                Route::get('customers', 'customers');
                Route::put('customers/{id}', 'updateCustomerName')->whereUuid('id');
                Route::put('{id}/group', 'updateGroup')->whereUuid('id');
                Route::put('{id}/customer-name', 'updateOnCustomerName')->whereUuid('id');
                Route::put('{id}/custom-name', 'updateCustomName')->whereUuid('id');
                Route::post('{id}/settings', 'updateSettings')->whereUuid('id');
                Route::post('{id}/nickname', 'updateNickname')->whereUuid('id');
                Route::post('{id}/time', 'updateTime')->whereUuid('id');
                Route::post('mentions', 'mentions');
                Route::post('disable', 'disable');
                Route::post('enable', 'enable');
                Route::get('telegram/updates', 'telegramUpdates');
                Route::post('moltbook/register', 'moltbookRegister');
                Route::get('moltbook/status', 'moltbookStatus');
                Route::get('social/bluesky', 'begin')->middleware('throttle:20,1');
                Route::post('social-connect/bluesky', 'connect')->middleware('throttle:20,1');
                Route::get('social/mastodon', 'beginMastodon')->middleware('throttle:20,1,postiz-mastodon:');
                Route::post('social-connect/mastodon', 'connectMastodon')->middleware('throttle:20,1,postiz-mastodon:');
                Route::get('social/{provider}', 'beginDirect')->whereIn('provider', DirectChannels::identifiers())->middleware('throttle:20,1');
                Route::post('social-connect/{provider}', 'connectDirect')->whereIn('provider', DirectChannels::identifiers())->middleware('throttle:20,1');
                Route::post('provider/{selection}/connect', 'finishPage')->where('selection', '[a-f0-9]{64}')->middleware('throttle:20,1');
                Route::post('function', 'providerFunction')->middleware('throttle:30,1,postiz-provider-function:');
                Route::get('plug/list', [PlugController::class, 'list']);
                Route::get('{provider}/internal-plugs', [PlugController::class, 'internalPlugs'])->whereIn('provider', ['bluesky', 'mastodon', ...DirectChannels::identifiers()]);
                Route::get('{id}/plugs', [PlugController::class, 'index'])->whereUuid('id');
                Route::post('{id}/plugs', [PlugController::class, 'store'])->whereUuid('id')->middleware('throttle:30,1');
                Route::put('plugs/{id}/activate', [PlugController::class, 'activate'])->whereUuid('id')->middleware('throttle:30,1');
                Route::get('{id}', 'show')->whereUuid('id');
                Route::delete('/', 'disconnect');
            });

            Route::prefix('copilot')->controller(CopilotController::class)->group(function (): void {
                Route::get('credits', 'credits');
                Route::get('list', 'threads');
                Route::get('threads', 'threads');
                Route::get('threads/{thread}/messages', 'messages')->whereUuid('thread');
                Route::get('{thread}/list', 'messages')->whereUuid('thread');
                Route::post('chat', 'chat')->middleware('throttle:30,1');
                Route::post('agent', 'agent')->middleware('throttle:30,1');
                Route::get('connections', 'connections');
                Route::post('connections/api-key', 'connectApiKey')->middleware('throttle:10,1');
                Route::post('actions/{id}/confirm', 'confirmAction')->whereUuid('id');
                Route::post('actions/{id}/cancel', 'cancelAction')->whereUuid('id');
            });

            Route::prefix('clipping')->controller(ClippingController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::post('/', 'start')->middleware('throttle:15,1');
                Route::get('{id}', 'show')->whereUuid('id');
            });
            Route::get('clipping-widget/status', [ClippingController::class, 'widgetStatus']);

            Route::prefix('media')->controller(MediaController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::get('drive/accounts', [DriveMediaController::class, 'accounts']);
                Route::post('drive/uploads', [DriveMediaController::class, 'start'])->middleware('throttle:60,1');
                Route::post('drive/uploads/{upload}', [DriveMediaController::class, 'complete'])->whereUuid('upload')->middleware('throttle:90,1');
                Route::post('upload-server', 'dashboardUpload');
                Route::post('upload-simple', 'dashboardUpload');
                Route::post('information', 'information');
                Route::post('widget-session', 'createUploadSession');
                Route::get('video-options', 'videoOptions');
                Route::post('video/function', 'videoFunction');
                Route::get('generate-video/{type}/allowed', 'generateVideoAllowed');
                Route::post('generate-video', 'generateVideo')->middleware('throttle:10,1');
                Route::get('video/{jobId}/status', 'videoStatus');
                Route::post('generate-image', 'generateImage')->middleware('throttle:15,1');
                Route::post('generate-image-with-prompt', 'generateImageWithPrompt')->middleware('throttle:15,1');
                Route::post('save-media', 'saveMedia');
                Route::get('{id}/file', 'file')->whereUuid('id');
                Route::get('{id}/status', 'status')->whereUuid('id');
                Route::delete('{id}', 'delete')->whereUuid('id');
            });

            Route::prefix('posts')->controller(PostController::class)->group(function (): void {
                Route::get('/', 'calendar');
                Route::get('list', 'index');
                Route::get('old', 'old');
                Route::get('tags', [TagController::class, 'index']);
                Route::post('tags', [TagController::class, 'store'])->middleware('throttle:30,1');
                Route::put('tags/{id}', [TagController::class, 'update'])->whereUuid('id')->middleware('throttle:30,1');
                Route::delete('tags/{id}', [TagController::class, 'destroy'])->whereUuid('id');
                Route::post('should-shortlink', 'shouldShortlink');
                Route::post('separate-posts', 'separatePosts');
                Route::get('find-slot/{id?}', 'findSlot');
                Route::put('comments/{commentId}/resolve', 'resolveComment')->whereUuid('commentId');
                Route::get('group/{group}/debug-export', 'debugExport');
                Route::get('group/{group}', 'group');
                Route::get('{id}', 'show')->whereUuid('id');
                Route::get('{id}/missing', 'missing')->whereUuid('id');
                Route::put('{id}/release-id', 'updateReleaseId')->whereUuid('id');
                Route::post('{id}/comments', 'createComment')->whereUuid('id');
                Route::get('{id}/release-url', 'releaseUrl')->whereUuid('id');
                Route::get('{id}/statistics', 'statistics')->whereUuid('id');
                Route::put('{id}/date', 'changeDate')->whereUuid('id');
                Route::post('valid', 'validatePost');
                Route::post('/', 'save');
                Route::delete('{group}', 'deleteDraft');
            });

            Route::get('settings/shortlink', [TeamController::class, 'shortlink']);
            Route::post('settings/shortlink', [TeamController::class, 'updateShortlink']);

            Route::prefix('sets')->controller(SetController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::post('/', 'store')->middleware('throttle:30,1');
                Route::put('/', 'update')->middleware('throttle:30,1');
                Route::delete('{id}', 'destroy')->whereUuid('id');
            });

            Route::prefix('signatures')->controller(SignatureController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::get('default', 'defaultSignature');
                Route::post('/', 'store')->middleware('throttle:30,1');
                Route::put('{id}', 'update')->whereUuid('id')->middleware('throttle:30,1');
                Route::delete('{id}', 'destroy')->whereUuid('id');
            });

            Route::prefix('announcements')->controller(AnnouncementController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::post('/', 'store')->middleware('throttle:20,1');
                Route::delete('{id}', 'destroy')->whereUuid('id');
            });

            Route::prefix('third-party')->controller(ThirdPartyController::class)->group(function (): void {
                Route::get('list', 'catalog');
                Route::get('/', 'index');
                Route::post('function/{id}/{functionName}', 'callFunction')->whereUuid('id')->middleware('throttle:30,1');
                Route::post('{id}/submit', 'submit')->whereUuid('id')->middleware('throttle:15,1');
                Route::post('{id}/import', 'importMedia')->whereUuid('id')->middleware('throttle:20,1');
                Route::delete('{id}', 'destroy')->whereUuid('id');
                Route::post('{identifier}', 'store')->middleware('throttle:20,1');
            });

            Route::get('notifications', [NotificationController::class, 'count']);
            Route::get('notifications/list', [NotificationController::class, 'list']);

            Route::prefix('autopost')->controller(AutoPostController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::post('/', 'store')->middleware('throttle:30,1');
                Route::put('{id}', 'update')->whereUuid('id')->middleware('throttle:30,1');
                Route::delete('{id}', 'destroy')->whereUuid('id');
                Route::post('{id}/active', 'changeActive')->whereUuid('id')->middleware('throttle:30,1');
                Route::post('send', 'send')->middleware('throttle:20,1');
            });

            Route::prefix('webhooks')->controller(WebhookController::class)->group(function (): void {
                Route::get('/', 'index');
                Route::post('/', 'store')->middleware('throttle:30,1');
                Route::put('/', 'update')->middleware('throttle:30,1');
                Route::delete('{id}', 'destroy')->whereUuid('id');
                Route::post('send', 'send')->middleware('throttle:20,1');
            });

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

            Route::post('oauth/authorize', [OAuthServerController::class, 'approveOrDeny']);

            Route::prefix('billing')->controller(BillingController::class)->group(function (): void {
                Route::get('/', 'current');
                Route::get('check/{id}', 'check');
                Route::get('is-trial-finished', 'isTrialFinished');
                Route::post('finish-trial', 'finishTrial');
                Route::get('check-discount', 'checkDiscount');
                Route::post('apply-discount', 'applyDiscount');
                Route::post('subscribe', 'subscribe');
                Route::post('embedded', 'embedded');
                Route::post('sync', 'sync');
                Route::get('portal', 'portal');
                Route::get('invoices', 'invoices');
                Route::get('renewal', 'renewal');
                Route::post('cancel', 'cancel');
                Route::post('prorate', 'prorate');
                Route::get('charges', 'charges');
                Route::get('granted-credits', 'grantedCredits');
                Route::post('grant-credits', 'grantCredits');
                Route::post('refund-charges', 'refundCharges');
                Route::post('cancel-subscription', 'adminCancelSubscription');
                Route::get('coupon-info', 'couponInfo');
                Route::post('apply-coupon', 'applyCoupon');
                Route::post('cancel-coupon', 'cancelCoupon');
                Route::get('chatbase-refund/preview', 'chatbaseRefundPreview');
                Route::post('chatbase-refund', 'chatbaseRefund');
                Route::post('add-subscription', 'addSubscription');
            });

            Route::prefix('admin')->controller(AdminController::class)->group(function (): void {
                Route::get('errors', 'errors');
                Route::get('errors/platforms', 'platforms');
                Route::get('stats', 'stats');
            });
            Route::get('monitor/queue/{name}', [AdminController::class, 'queue']);
        });
    });
});
