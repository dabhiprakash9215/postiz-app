# Postiz Laravel Backend

This app provides the Laravel API foundation, local account authentication and organization access. It uses Laravel 12, PHP 8.2 or newer, the `pdo_mysql` extension, Composer and a dedicated MySQL or MariaDB database. See the [migration plan](../../docs/LARAVEL-MIGRATION.md) for feature and rollout phases.

## Local setup

From `apps/laravel-backend`, install the locked PHP dependencies. Create a dedicated database and user, then configure them in `.env`.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` in `.env`. Set `FRONTEND_URL` to the exact origin if the frontend and API use different origins, or leave it empty for same-origin routing. Apply the schema and start the API.

```powershell
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8093
```

| Endpoint | Result |
| --- | --- |
| `GET /api/health` | Returns `200` if Laravel responds. |
| `GET /api/ready` | Returns `200` when the database responds and the required application tables exist. Returns `503` when either condition fails. |

Use `php artisan db:seed` to create a sample user, organization and membership in a local or testing environment. The demo user has no password. Run `composer test` against a dedicated, migrated development or test database. The tests exercise the endpoints, membership relationships, and database uniqueness constraints.

## Razorpay billing

Workspace access requires a captured ₹199 payment. Each payment unlocks 30 days of service for the workspace and its members. Workspace admins can purchase access again after it expires. Renewal is manual.

1. Set `POSTIZ_RAZORPAY_REQUIRED=true`, `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET` and `RAZORPAY_WEBHOOK_SECRET` in the Laravel environment. If you run the orchestrator separately, give it the same `POSTIZ_RAZORPAY_REQUIRED` and `RAZORPAY_KEY_ID` values so its jobs check the same payment mode.
2. Apply the migrations and seed the plan from `apps/laravel-backend`. The plan seeder can run repeatedly and works in production.

   ```sh
   composer install --no-dev --optimize-autoloader
   php artisan migrate --force
   php artisan db:seed --class=BillingPlanSeeder --force
   ```

3. Enable automatic payment capture in the Razorpay Dashboard. Set the webhook URL to `https://<api-host>/api/payment/razorpay`, use the same webhook secret as Laravel, and subscribe to `payment.authorized`, `payment.failed`, `payment.captured` and `refund.processed`.
4. Sign in as a workspace admin in the React app and open Billing. Use Razorpay test keys to verify checkout before switching to live keys. Test-mode payments do not grant access in live mode.

Workspace admins can view their selected workspace's billing history. Other members can view payments they originally created in that workspace. Payment activity and PDF receipts remain available when access expires. Console super admins can open **Razorpay payments** from **Billing & Revenue** to view activity, email delivery status and receipts for any workspace.

The admin **Orders** and **Activity logs** tabs share filters with the analytics and PDF report. Dates use IST and can refer to order creation, payment capture, full refund or activity. The report includes totals for every matching order, separated by live/test mode and currency, with up to 150 detail rows in each section. Use a narrower filter to export the remaining details.

Set the public `FRONTEND_URL` on the API for the receipt links. Configure Laravel's SMTP settings on the orchestrator and run its scheduler against the same database. Captures and full refunds queue a transactional email for the admin who created the order, with an active workspace admin as fallback. For a one-off delivery run, use `php artisan notifications:send-emails` from `apps/laravel-orchestrator`. [Laravel mail configuration](https://laravel.com/docs/12.x/mail)

If a payment is captured but the checkout window closes before confirmation, use **Refresh payment status**. The Razorpay access check is enabled by default. Self-hosted installations that use the previous billing behavior can set `POSTIZ_RAZORPAY_REQUIRED=false`.

## Connect the Next.js frontend

Set the frontend's `NEXT_PUBLIC_BACKEND_URL` and `BACKEND_INTERNAL_URL` to the Laravel API base, such as `http://localhost:8093/api`, for a Phase 2 preview. Set `FRONTEND_URL=http://localhost:4200` and `POSTIZ_SECURE_COOKIES=false` in the Laravel `.env` for that local preview. Use the same hostname in the frontend and API URLs so the Next.js request proxy sees the browser cookies. Rebuild or restart Next.js after updating its environment.

Email and password registration, login, logout, profile and timezone, organization switching, and team invite and removal routes are available in Laravel. With `POSTIZ_AUTH_EMAIL=true` and a working Laravel mail transport, users can also activate accounts, reset passwords and receive team invitations. Choose the copy-link option for team invites when email delivery is disabled.

Laravel issues new session tokens. Existing Postiz users must sign in again after switching backends with their accounts migrated. Keep `POSTIZ_LEGACY_AUTH_HEADERS=false` for the standard cookie-based configuration.

## Publish to Bluesky

In the Next.js preview, set `STORAGE_PROVIDER=local`, then open the posting dashboard and choose **Add Channel → Bluesky**. Enter the Bluesky handle and an app password created for Postiz. This pilot uses Bluesky-hosted accounts and sends the credential in a POST request. Laravel encrypts the app password using `APP_KEY`. Keep that key with your deployment backups so connections remain usable after a restore. [Bluesky publishing guide](https://docs.bsky.app/docs/tutorials/creating-a-post)

Use one Bluesky channel and one post at a time. The composer supports text and up to four JPEG or PNG images, each at most 976 KiB, with optional alt text. The authenticated media route serves previews inside the organization, and Laravel uploads the stored image bytes directly to Bluesky. Keep the Laravel local storage directory on a persistent volume.

Save a **Draft** to edit later, choose **Post Now** to publish immediately, or choose **Schedule** with a future date and time. The scheduler stores dates in UTC and publishes one-time posts. You can reschedule a queued post, save it back to draft, or delete it until publishing starts. After a publish attempt, the saved content and Bluesky record key stay together so Laravel can verify an uncertain result. If automatic retries are exhausted, reopen the same post and choose **Post Now** to reconcile or retry it. [AT Protocol record keys](https://atproto.com/specs/record-key)

### Run the scheduler

For the full background feature set, use the separate [Laravel orchestrator](../laravel-orchestrator/README.md) cron and set `POSTIZ_BACKEND_SCHEDULER=false` here. That covers comments, repeat posts, notifications and emails, webhooks, plugs, autopost, token refresh, media processing and clipping. The commands below remain for a backend-only install.

After applying the migrations, confirm the registered schedule and run a worker batch locally.

```powershell
php artisan schedule:list
php artisan postiz:publish-due
php artisan postiz:publish-status
```

On Hostinger, add a Custom cron job in hPanel. Use the path to the PHP CLI and the absolute path to the Laravel `artisan` file for your site. Set it to run every minute if the plan allows that interval. Hostinger interprets cron times in UTC. Test the command over SSH and check the output on the first runs. [Hostinger cron setup](https://www.hostinger.com/support/1583465-how-to-set-up-a-cron-job-at-hostinger/) · [Laravel scheduling](https://laravel.com/docs/12.x/scheduling)

```cron
* * * * * /path/to/php /absolute/path/to/laravel-backend/artisan schedule:run
```

hPanel has separate fields for the command and timing. Put only `/path/to/php /absolute/path/to/laravel-backend/artisan schedule:run` in the command field. The cron process needs the same writable Laravel storage, cache and database as the website. A batch starts at most five jobs with a 45-second budget for starting new work. An attempt already in progress can run to its HTTP timeouts. Check the host's actual process and cron limits before relying on timed publication.

MySQL stores job ownership and retry state. Temporary failures retry after 1, 5, 15 and 30 minutes. A Bluesky rate limit can extend that wait and defers other jobs on the same connection without using up their attempts. Laravel refreshes the Bluesky session as it expires, keeps the access and refresh tokens encrypted, and falls back to a fresh sign-in when Bluesky reports an invalid or expired refresh token. `postiz:publish-status` reports the last completed cron run, overdue jobs and failures. It exits with code `1` for stale cron, overdue backlog or failed scheduled work. Its default stale threshold is 10 minutes. [Bluesky refresh session specification](https://github.com/bluesky-social/atproto/blob/main/lexicons/com/atproto/server/refreshSession.json)

## Connect Mastodon

Register an OAuth app on the public Mastodon instance you plan to support. Set its redirect URI to `<FRONTEND_URL>/integrations/social/mastodon` and grant `read:accounts`, `write:statuses` and `write:media`. Store its HTTPS origin and app credentials in `MASTODON_ORIGIN`, `MASTODON_CLIENT_ID` and `MASTODON_CLIENT_SECRET`. Refresh the Laravel config cache after changing them. Choose **Add Channel → Mastodon** to authorize. Laravel pins the integration to the configured instance and uses a single-use OAuth state and PKCE. [Mastodon OAuth documentation](https://docs.joinmastodon.org/spec/oauth/)

The pilot supports public text posts with up to four JPEG or PNG attachments. Use the same local media limit as Bluesky, and keep text within 500 characters or the instance's limit if it is lower. Use **Post Now** or **Schedule**. Laravel uses a stable Mastodon idempotency key and stops automatic retries when the existing provider request can no longer be retried safely. Check Mastodon before retrying an uncertain result after that window. Reconnect if the token is revoked. [Mastodon status publishing](https://docs.joinmastodon.org/methods/statuses/#create) · [Mastodon OAuth tokens](https://docs.joinmastodon.org/api/oauth-tokens/)

## Connect Discord, Telegram, and Slack

These integrations save a destination at connection time. Open **Add Channel** and enter a credential for the target channel. Laravel encrypts the credential using `APP_KEY`. The composer supports text and up to four JPEG or PNG attachments, for immediate or one-time scheduled publishing.

| Provider | Connection and publishing |
| --- | --- |
| Discord | Create an incoming webhook for a Discord text channel and enter its URL. Messages can contain up to 2,000 characters. [Discord webhooks](https://docs.discord.com/developers/resources/webhook) |
| Telegram | Add your bot as an administrator with posting access and enter its token plus the target group or channel ID or `@username`. Messages can contain up to 4,096 characters, and image captions up to 1,024 characters. [Telegram Bot API](https://core.telegram.org/bots/api) |
| Slack | Install a Slack app with `chat:write`, `channels:read` for public channels, `groups:read` for private channels, and `files:write` for image uploads. Invite its bot to the target channel and enter the channel ID and bot token. An image post stores the first shared file's receipt. [Slack posting](https://docs.slack.dev/reference/methods/chat.postMessage/) · [Slack file sharing](https://docs.slack.dev/reference/methods/files.completeUploadExternal/) |

Apply the Laravel migrations before using these channels. If a publication loses its provider confirmation, check the channel before creating another post. Laravel stops retries for that attempt to avoid sending a duplicate.

## Connect Dev.to and Hashnode

Open **Add Channel** and enter a Dev.to API key or a Hashnode personal access token and publication ID. Laravel verifies the connection before saving it. A Hashnode publication must be on a plan with GraphQL write access, and the account needs permission to publish directly. [Forem API](https://developers.forem.com/api/v1#tag/articles) · [Hashnode publishing API](https://github.com/Hashnode/gql-skill) · [Hashnode Pro](https://hashnode.com/changelog/2026-06-11-introducing-hashnode-pro)

Write the article, add its title, and choose **Draft**, **Post Now**, or **Schedule**. Optional fields include tags, a canonical URL, and a public HTTPS cover image URL. Hashnode also accepts a subtitle. Laravel converts dashboard formatting to Markdown. API calls to `POST /api/public/v1/posts` send Markdown in `posts[0].value[0].content` and article fields in `posts[0].settings`. For tags, send either a comma-separated string or a list of tag slugs. The dashboard stores drafts locally until publication.

## Connect WordPress and Listmonk

Set `WORDPRESS_SITE_URLS` and `LISTMONK_SITE_URLS` to the comma-separated HTTPS site URLs this deployment is allowed to use. Include the installation path for a site in a subdirectory. Refresh the config cache if your environment uses one. **Add Channel** shows a provider when at least one site is configured for it.

| Provider | Connect and publish |
| --- | --- |
| WordPress | Enter the configured site URL, WordPress username, and application password for an account with post publishing permissions. Use an article title and body, with optional category IDs, tag IDs, and an existing WordPress featured media ID. [WordPress authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/) · [WordPress posts API](https://developer.wordpress.org/rest-api/reference/posts/) |
| Listmonk | Enter the configured site URL, API username, and token with permissions to read lists and manage campaigns. Set a subject and one or more list IDs, with an optional template ID. Laravel creates the campaign and asks Listmonk to start it. Delivery progress is available in Listmonk. [Listmonk authentication](https://listmonk.app/docs/apis/apis/) · [Listmonk campaigns API](https://listmonk.app/docs/apis/campaigns/) |

You can save drafts, publish immediately, or schedule once. The public API accepts Markdown bodies and settings in `posts[0].settings`. WordPress settings are `title`, `categories`, `tags`, and `featured_media`. Listmonk settings are `title` for the email subject, `lists`, and `template`. Supply ID lists as arrays or comma-separated strings.

## Connect LinkedIn profiles and Pages

Set `LINKEDIN_CLIENT_ID`, `LINKEDIN_CLIENT_SECRET`, and `FRONTEND_URL`. Register the exact callback `<FRONTEND_URL>/integrations/social/linkedin` in the LinkedIn developer app. For a personal profile the app needs OpenID Connect profile access and `w_member_social`. [LinkedIn 3-legged OAuth](https://learn.microsoft.com/en-us/linkedin/shared/authentication/authorization-code-flow) · [LinkedIn Posts API](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/posts-api)

For company Pages, also register `<FRONTEND_URL>/integrations/social/linkedin-page` and set `LINKEDIN_PAGE_ENABLED=true` once the app has Page access with `rw_organization_admin` and `w_organization_social`. After OAuth, select an eligible Page from the list. The Laravel deployment defaults to LinkedIn API version `202611`. Set `LINKEDIN_API_VERSION` to a supported `YYYYMM` version when upgrading. [LinkedIn Page permissions](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/organizations/organization-access-control-by-role)

Both channels support drafts, immediate publishing, and one-time scheduled public posts with text and up to four JPEG or PNG images. Laravel refreshes the access token when LinkedIn provides a refresh token. For apps without that access, reconnect the channel after authorization expires. [LinkedIn Images API](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/images-api) · [LinkedIn refresh-token access](https://learn.microsoft.com/en-us/linkedin/shared/authentication/programmatic-refresh-tokens)

## Connect Facebook Pages and Threads

Configure the provider app credentials and register each callback using your `FRONTEND_URL`. The providers appear in **Add Channel** after their settings are configured.

| Provider | Setup and publishing |
| --- | --- |
| Facebook Page | Set `FACEBOOK_APP_ID` and `FACEBOOK_APP_SECRET`. Register `<FRONTEND_URL>/integrations/social/facebook` and enable `pages_show_list`, `pages_read_engagement`, and `pages_manage_posts` in the Meta app. Select a Page with publishing access after authorizing. Text and up to four JPEG or PNG images are supported. The default Graph API version is `v26.0` and can be changed with `FACEBOOK_GRAPH_VERSION`. [Facebook Pages API](https://developers.facebook.com/documentation/pages-api/getting-started) · [Page photo uploads](https://developers.facebook.com/docs/graph-api/reference/page/photos/) |
| Threads | Set `THREADS_APP_ID` and `THREADS_APP_SECRET`, and use an HTTPS `FRONTEND_URL`. Register `<FRONTEND_URL>/integrations/social/threads` and enable `threads_basic` and `threads_content_publish`. This integration publishes text up to 500 characters. Laravel renews the long-lived token when publishing close to expiry while authorization is still valid. Reconnect the channel after expiry. [Threads OAuth](https://developers.facebook.com/documentation/threads/get-started/get-access-tokens-and-permissions) · [Threads text publishing](https://www.postman.com/meta/threads/request/34203612-1087ee19-4109-400d-8089-db9ed0a3d8f1) |

Both providers support local drafts, immediate publishing, and one-time scheduling. Meta approval requirements depend on your app and which accounts will connect.

## Connect Instagram professional accounts

Set an HTTPS `FRONTEND_URL` and `INSTAGRAM_MEDIA_URL`. The media URL is the public HTTPS origin that serves this Laravel API, such as `https://api.example.com`. It must be reachable by Meta and route `/api/instagram-media/` to Laravel. Enable PHP GD for image conversion. Laravel gives Meta expiring signed URLs for the images attached to the specific post. Post images remain available through the normal authenticated media routes. [Instagram media requirements](https://developers.facebook.com/documentation/instagram-platform/content-publishing)

| Provider | Setup |
| --- | --- |
| Instagram (Facebook Business) | Enable `INSTAGRAM_FACEBOOK_ENABLED`, set `FACEBOOK_APP_ID` and `FACEBOOK_APP_SECRET`, and register `<FRONTEND_URL>/integrations/social/instagram`. Grant `pages_show_list`, `pages_read_engagement`, `instagram_basic`, and `instagram_content_publish`. Select the professional Instagram account connected to an authorized Facebook Page. Additional permissions can apply to Business Manager roles. [Instagram publishing permissions](https://developers.facebook.com/documentation/instagram-platform/content-publishing#requirements) |
| Instagram (Standalone) | Set `INSTAGRAM_APP_ID` and `INSTAGRAM_APP_SECRET` to the values from Instagram API setup in the Meta app. Register `<FRONTEND_URL>/integrations/social/instagram-standalone`. Grant `instagram_business_basic` and `instagram_business_content_publish`. `INSTAGRAM_GRAPH_VERSION` defaults to `v26.0`. [Instagram business login](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/business-login/) |

Both integrations support single-image posts and carousels of up to four JPEG or PNG files, with optional captions and image alt text. Attachments can be up to 12 megapixels each with aspect ratios from 4:5 to 1.91:1. The media route converts PNG files to JPEG for Meta. Save a draft, post immediately, or schedule once. If Meta is still processing an immediate post, retry the same saved post. Scheduled jobs recheck their existing containers before publishing.

## Connect X and Reddit

Set an HTTPS `FRONTEND_URL` and register the exact callback for each app.

| Provider | Setup |
| --- | --- |
| X | Create an OAuth 2.0 Web App with user-context write access in the X Developer Console. Set `X_OAUTH_CLIENT_ID` and `X_OAUTH_CLIENT_SECRET` and register `<FRONTEND_URL>/integrations/social/x`. The app requests `tweet.read tweet.write users.read media.write offline.access`. [X OAuth 2.0](https://docs.x.com/fundamentals/authentication/oauth-2-0/authorization-code) |
| Reddit | Set `REDDIT_CLIENT_ID`, `REDDIT_CLIENT_SECRET` and an identifying `REDDIT_USER_AGENT` for a web app with approved Data API access. Register `<FRONTEND_URL>/integrations/social/reddit`. The app requests `identity` and `submit`. [Reddit Data API access](https://support.reddithelp.com/hc/en-us/articles/16160319875092-Reddit-Data-API-Wiki) |

Both channels support drafts, immediate publishing, and one-time scheduling. X supports text and up to four JPEG or PNG attachments within the dashboard upload limits. Reddit supports a Markdown text post to a single subreddit per submission. Set the title, subreddit name and optional flair ID in the editor or under `posts[0].settings` in the API using `title`, `subreddit` and `flair_id`. The connected Reddit account must be allowed to post in the chosen subreddit.

## Connect Pinterest and Tumblr

Set an HTTPS `FRONTEND_URL` and register the exact callbacks.

| Provider | Setup |
| --- | --- |
| Pinterest | Set `PINTEREST_CLIENT_ID` and `PINTEREST_CLIENT_SECRET` and register `<FRONTEND_URL>/integrations/social/pinterest`. Enable API access for `boards:read`, `pins:write`, and `user_accounts:read`. [Pinterest authentication and authorization](https://developers.pinterest.com/docs/getting-started/set-up-authentication-and-authorization/) |
| Tumblr | Set `TUMBLR_CLIENT_ID` and `TUMBLR_CLIENT_SECRET` and register `<FRONTEND_URL>/integrations/social/tumblr`. Authorize `write` and `offline_access`, then select the blog that should receive posts. [Tumblr OAuth and API](https://github.com/tumblr/docs/blob/master/api.md#oauth2-authentication) |

Both channels support drafts, immediate publishing and one-time scheduling. Pinterest supports one to four JPEG or PNG images per Pin. Select a board and optionally enter a title, destination link and color. Tumblr supports text, up to four JPEG or PNG images, and optional title, link, source URL and tags. For the public API, use `posts[0].settings` with `board`, `title`, `link` and `dominant_color` for Pinterest or `title`, `link`, `sourceUrl` and `tags` for Tumblr.

## Connect YouTube

Enable YouTube Data API v3 in a Google Cloud project and create OAuth credentials for a web application. Set `YOUTUBE_CLIENT_ID`, `YOUTUBE_CLIENT_SECRET` and an HTTPS `FRONTEND_URL`. Register `<FRONTEND_URL>/integrations/social/youtube` as the redirect URI. In the Google consent screen, select the YouTube channel you want to connect. Laravel requests the YouTube read and upload scopes with offline access. Google may limit uploads from unaudited projects to private visibility. [YouTube authorization](https://developers.google.com/youtube/data/guides/authentication) · [Upload restrictions](https://developers.google.com/youtube/data/reference/rest/v3/videos/insert)

Run `php artisan migrate` for the resumable upload state. Each post accepts one MP4 up to 50 MiB. Set PHP `upload_max_filesize` to at least 50M and `post_max_size` and any proxy request body limit to at least 52M. Keep the normal Laravel scheduler running for one-time scheduled uploads. If an immediate upload is interrupted, retry the same saved post. Laravel probes the existing YouTube session and sends the remaining bytes or records the completed video receipt. [YouTube resumable upload protocol](https://developers.google.com/youtube/data/guides/using_resumable_upload_protocol)

Drafts and uploads support the title, description, visibility, tags, Made for Kids setting and synthetic media disclosure. Visibility defaults to private. Use `posts[0].settings` with `title`, `type`, `tags`, `selfDeclaredMadeForKids` and `made_with_ai` on the organization API. Custom thumbnails and YouTube analytics remain pending.

## Connect Lemmy and Moltbook

For Lemmy, set `LEMMY_INSTANCE_URLS` to a comma-separated list of approved HTTPS origins that support the Lemmy 0.19 API v3. Enter the instance, username or email, password and a two-factor code if enabled. Laravel stores the encrypted session token. Reconnect when the instance invalidates the session. Choose one community per Markdown post with `title`, `community` and optional `link` under `posts[0].settings` on the API. The instance must be able to resolve the community. Newer instances that only expose API v4 require a separate adapter update. [Lemmy API v3](https://join-lemmy.org/lemmy-js-client-docs/v0.19/) · [Lemmy API v4 changes](https://join-lemmy.org/docs/contributors/09-api-v4.html)

For Moltbook, connect using the API key of an existing claimed agent. Create a Markdown post with an optional `title` and `submolt` under `posts[0].settings`. The defaults use the opening text for the title and `general` for the submolt. Laravel records a published post when Moltbook confirms it. If Moltbook returns a verification challenge, Laravel reports that the post requires verification and protects the submission from automatic replay. [Moltbook API and verification](https://www.moltbook.com/skill.md)

Both integrations support drafts, immediate publishing and one-time scheduling for text posts.

## Connect Twitch and Kick

Set an HTTPS `FRONTEND_URL` and register the callback for each OAuth app.

| Provider | Setup |
| --- | --- |
| Twitch | Set `TWITCH_CLIENT_ID` and `TWITCH_CLIENT_SECRET`. Register `<FRONTEND_URL>/integrations/social/twitch` and authorize `user:write:chat` and `moderator:manage:announcements`. Run `php artisan postiz:twitch-validate` when enabling the integration. Laravel's scheduler runs this check hourly through `schedule:run`. If deployment invokes publish commands directly, schedule this command hourly as well. [Twitch token validation](https://dev.twitch.tv/docs/authentication/validate-tokens/) |
| Kick | Set `KICK_CLIENT_ID` and `KICK_SECRET`. Register `<FRONTEND_URL>/integrations/social/kick` and authorize `channel:read` and `chat:write`. [Kick OAuth](https://docs.kick.com/getting-started/generating-tokens-oauth2-flow) |

Both channels support immediate and one-time scheduled text messages up to 500 characters in the connected broadcaster's chat. Twitch also supports announcements. For the organization API, set `posts[0].settings.messageType` to `announcement` and optionally set `announcementColor` to `primary`, `blue`, `green`, `orange` or `purple`. Chat receipts link to the broadcaster's channel. Twitch confirms announcements with HTTP 204, so Laravel stores a local receipt identifier for those posts. [Twitch chat API](https://dev.twitch.tv/docs/api/reference/chat) · [Kick chat API](https://docs.kick.com/apis/chat)

## Connect VK

Set `VK_ID` to the VK ID application ID and register the exact HTTPS callback `<FRONTEND_URL>/integrations/social/vk`. The VK app must have access to personal profile information, wall publishing and photos. Laravel uses PKCE and stores the refresh token with its device ID so scheduled posts can renew authorization. [VK ID authorization SDK](https://github.com/VKCOM/vkid-web-sdk/blob/master/src/auth/auth.ts)

Post to the connected personal wall with text and up to four JPEG or PNG images. Save a draft, publish immediately, or schedule once. Laravel sends image bytes only to a recognized VK HTTPS upload host and verifies the photo owner before attaching it. VK video uploads, wall replies and community-wall publishing remain pending. [VK wall API schema](https://github.com/VKCOM/vk-api-schema/blob/master/wall/methods.json) · [VK photos API schema](https://github.com/VKCOM/vk-api-schema/blob/master/photos/methods.json)

## Connect Google Business Profile

Use a Google Cloud project approved for Business Profile API access. Enable the account management, business information and Google My Business APIs. Configure `GOOGLE_GMB_CLIENT_ID`, `GOOGLE_GMB_CLIENT_SECRET` and the HTTPS redirect `<FRONTEND_URL>/integrations/social/gmb`. Authorize `business.manage` and select a business location you manage. [Google API access requirements](https://developers.google.com/my-business/content/prereqs)

Publish standard updates, events and offers of up to 1,500 characters. Events and offers require a title and start and end dates. Optional times default to 00:00 and 23:59 in the business location's local time. Standard and event posts support call-to-action buttons. An optional public HTTPS photo URL can be entered in the composer or sent as `posts[0].settings.photoUrl` in the API. Drafts, immediate publishing and one-time scheduling are supported.

Google can hold posts for processing. The scheduled job rechecks the accepted post, and immediate posts can be checked by retrying the same saved post. Laravel marks the post published once Google confirms it is live. [Google local post API](https://developers.google.com/my-business/reference/rest/v4/accounts.locations.localPosts)

## Connect Whop

Set `WHOP_CLIENT_ID` and register the exact HTTPS redirect `<FRONTEND_URL>/integrations/social/whop`. For a confidential Whop app, configure `WHOP_CLIENT_SECRET` and enable the app's `oauth:token_exchange` permission. Authorize `openid`, `profile`, `forum:post:create`, `forum:read` and `company:basic:read`. [Whop OAuth guide](https://whop.com/blog/add-user-authentication/)

Select a company and one of its forums, then enter an optional title and Markdown body. The organization API accepts `company`, `experience` and `title` in `posts[0].settings`. Drafts, immediate publishing and one-time scheduling are supported. Laravel refreshes authorization and checks the forum's company membership before posting. Media attachments and forum replies remain pending. [Whop TypeScript SDK](https://www.npmjs.com/package/@whop/sdk)

## Connect TikTok for Inbox uploads

Enable Login Kit and the Content Posting API for your TikTok app. Configure `TIKTOK_CLIENT_ID` with the TikTok client key, set `TIKTOK_CLIENT_SECRET`, and register `<FRONTEND_URL>/integrations/social/tiktok` as the exact HTTPS callback. Grant `user.info.basic` and `video.upload`. [TikTok OAuth](https://developers.tiktok.com/docs/en/oauth-user-access-token-management) · [TikTok Content Upload](https://developers.tiktok.com/docs/en/content-posting-api-reference-upload-video)

Attach one MP4 of up to 50 MiB, consent to send it to the connected account, and upload immediately or schedule it once. For API calls, set `posts[0].settings.inboxConsent` to `true`. The video arrives in a TikTok Inbox notification, where the creator adds a caption, edits, and publishes it. Laravel reports confirmed handoff as `INBOX_DELIVERED` and skips assigning a publication timestamp. If TikTok is still processing the file, retry the same saved upload to check delivery. Direct Post, photos and TikTok Business are pending. [TikTok upload statuses](https://developers.tiktok.com/docs/en/content-posting-api-reference-get-video-status)

## Connect Farcaster

Set `NEYNAR_SECRET_KEY` to your Neynar project's API key. In the dashboard, add Farcaster using a signer UUID that the Farcaster account owner already approved under that same Neynar project key. Laravel verifies the signer and resolves its Farcaster ID server-side. Treat the signer UUID as a credential. [Neynar signer status and API-key binding](https://docs.neynar.com/reference/lookup-signer)

Compose a text cast of up to 320 UTF-8 bytes. Optionally supply one channel ID and up to two public HTTPS URL embeds. For API calls, use `posts[0].settings.channel`, `embed1` and `embed2`. Drafts, immediate publishing, and one-time scheduling are supported. Creating or approving a new signer inside the Laravel dashboard, direct media attachments and cast replies remain pending. [Neynar cast API](https://docs.neynar.com/reference/publish-cast)

## Bluesky analytics

Select a Bluesky channel on **Analytics**. The dashboard groups current likes, replies, reposts and quotes by the publication date of posts sent through this app. It reads at most the latest 100 published posts within the selected range. The post statistics panel shows the same counters for one post. The provider responses are cached for two minutes. [Bluesky API routing](https://docs.bsky.app/docs/api/app-bsky-feed-get-feed)

## Organization API and SDK

Copy the organization API key from the dashboard with an owner or admin account. Set the SDK constructor's base URL to the Laravel API root, such as `https://postiz.example.com/api`. Direct HTTP calls use `/api/public/v1` and the `Authorization` header with the organization API key. Rotating the key invalidates the previous one.

| Operation | Service path under `/api/public/v1` |
| --- | --- |
| Verify access and organization | `GET /is-connected`, `GET /me` |
| List configured channels | `GET /integrations` |
| Create a draft, immediate post or scheduled post | `POST /posts` |
| List posts in a date range | `GET /posts?startDate=...&endDate=...` |
| Delete an editable post | `DELETE /posts/{id}` or `DELETE /posts/group/{group}` |
| Upload an image and access its metadata or bytes | `POST /upload`, `GET /media`, `GET /media/{id}/status`, `GET /media/{id}/file` |

For a retry-safe create call, send a unique `Idempotency-Key` with the same request each time and omit `posts[0].group`. Laravel returns the original post state when it sees the same key. The SDK can instead send a stable `posts[0].group` to edit a saved post. Account connections, media access and drafts are scoped to the key's organization.

## Staging deployment

The [Hostinger staging runbook](../../docs/HOSTINGER-STAGING.md) includes deployment settings, the PostgreSQL import command, workflow reconciliation and backup restoration.

Run `php artisan postiz:verify-release --before-cron` to check the configured API and dashboard endpoints. After enabling cron, omit `--before-cron` to include the scheduler heartbeat, backlog and failed jobs. The [production cutover and rollback runbook](../../docs/LARAVEL-MIGRATION.md#phase-7-production-cutover-and-verification) includes the manual publishing checks.

Use `php artisan postiz:publish-inspect` to investigate failed scheduled jobs, expired leases and interrupted immediate publishes. Use `--post=POST_UUID` to look up an individual post. See the [maintenance runbook](../../docs/LARAVEL-MIGRATION.md#phase-8-post-launch-monitoring-and-maintenance) for response and backup procedures.

Use the app's `public/` directory as the web document root. Keep `.env`, `vendor/`, `storage/` and project sources outside the public document root, and give the PHP process write access to `storage/` and `bootstrap/cache/`. Set `APP_ENV=staging`, `APP_DEBUG=false`, `APP_URL` and the staging database settings. Set an application key once per environment and retain it across releases.

Use HTTPS and `POSTIZ_SECURE_COOKIES=true` for staging. Prefer serving frontend and API through one hostname. If you use separate subdomains, configure the frontend origin and their shared parent as `POSTIZ_COOKIE_DOMAIN`. Set `POSTIZ_AUTH_EMAIL=true` only after configuring and verifying mail delivery.

1. Deploy the app and run `composer install --no-dev --prefer-dist --optimize-autoloader` using the same PHP version as the web runtime.
2. Generate an application key if this environment has none, and run `php artisan migrate --force` against its dedicated database.
3. Run `php artisan config:cache` and `php artisan route:cache` after configuring the environment.
4. Check both endpoints through the staging hostname. Use `storage/logs/` for daily JSON logs, or set `LOG_CHANNEL=stderr` if the host collects process logs.

## Schema conventions

- User, organization and membership IDs are UUIDs. The MySQL membership table is named `organization_user` and references both parents. Hard deletes are restricted while memberships exist.
- Dates use UTC with millisecond precision. Users and organizations support soft deletion. Email uniqueness is scoped to the provider and is case-insensitive under the configured UTF-8 collation. Check existing PostgreSQL data for casing or collation collisions before importing it.
- `users.picture_id` holds the media reference. Add its foreign key when the media table is introduced in Phase 3.
