# Postiz Laravel Orchestrator

This app runs the background work of the Laravel API (`apps/laravel-backend`). It replaces the NestJS Temporal worker (`apps/orchestrator`) with one cron entry and a MySQL job table, so it can run on shared hosting such as Hostinger.

Both apps share one database and one `APP_KEY`. The API owns the schema, the models and the provider adapters. The orchestrator loads them from `../laravel-backend/app` through its Composer autoload, so both apps must be deployed side by side, or with `POSTIZ_BACKEND_PATH` pointing at the API.

## How it works

| Temporal concept | Laravel replacement |
| --- | --- |
| Workflow and durable `sleep()` | A row in `orchestrator_jobs`. Each step returns `Step::next($state, $at)` to wait or `Step::complete()` to finish. |
| Activity retries | `attempts`, `retryDelay()` and `maxAttempts()` on the workflow. |
| Worker crash or heartbeat timeout | A lease (`leased_until`). A later cron run reclaims an expired lease and counts it as an attempt. |
| Workflow id with `USE_EXISTING` | `unique_key`, through `Workflows::start()`, `startOnce()` and `wake()`. |
| Starting a workflow after a post publishes | The API writes an event row (`Workflows::emit`) in the same transaction as the state change. The orchestrator fans it out to the subscribers in `config/events/*.php`. |

Scheduled posts keep their own table (`scheduled_publish_jobs`), shared with the API's publish-now path.

## Features

| Node workflow | Laravel implementation |
| --- | --- |
| `postWorkflowV112` | `orchestrator:publish` runs the backend scheduler. It handles comments and threads with their delays, pending status checks, repeat posts, the refresh-needed and disabled checks, renewing a token the provider refused and then retrying, and per-provider concurrency. A Post Now that fails with a retryable error is handed to the scheduler, like the NestJS workflow retry. Subscribers to `post.root-published` send the success notification and start the streak. Subscribers to `post.published`, which fires once after the whole chain, handle webhooks and plugs. |
| `missingPostWorkflow` | `publishing:recover-missing` (hourly) |
| `refreshTokenWorkflow` | `integrations:refresh-tokens` (every 15 minutes, for Threads and Instagram Standalone, like NestJS) |
| `autoPostWorkflow` | `plugs:autopost-sweep` (hourly) |
| `digestEmailWorkflow` | `notifications:digest` (every 5 minutes; sends once the first item is an hour old) |
| `sendEmailWorkflow` / `sendSingleEmailWorkflow` | `email_outbox` table and `notifications:send-emails` (every minute, rate limited) |
| `streakWorkflowV2` | `streak` workflow (started by `notifications.streak-start`) |
| `processMediaWorkflow` | `media.process` workflow (starts on upload when R2 and RunPod are configured) |
| `generateVideoWorkflow` | `media.generate-video` workflow |
| `clippingWorkflow` / `clippingClipWorkflow` | `media.clipping` and `media.clipping-clip` workflows, plus `media:close-abandoned-clippings` |
| `encryptTokensWorkflow` | Not needed. Laravel stores credentials with encrypted casts. |

## Setup

```powershell
cd apps/laravel-orchestrator
composer install --no-dev --optimize-autoloader
Copy-Item .env.example .env
```

Set the following in `.env`:

- `APP_KEY`: the **same value as the API**. Stored provider credentials are encrypted with it.
- `DB_*`: the API's database.
- `POSTIZ_BACKEND_PATH`: the API directory, if it is not `../laravel-backend`.
- The provider variables, copied from the API.
- `MAIL_*` and `FRONTEND_URL`, for notification emails.

Apply the schema from the API, not from this app:

```powershell
cd ../laravel-backend
php artisan migrate --force
```

Once the orchestrator cron runs, set `POSTIZ_BACKEND_SCHEDULER=false` in the API `.env` so that only one runtime runs the scheduler. If both run at once, publishing still claims each post once, but the work is duplicated.

### Cron

Add one cron entry that runs every minute. On Hostinger, add it in hPanel under Cron Jobs (times are UTC):

```cron
* * * * * /path/to/php /absolute/path/to/laravel-orchestrator/artisan schedule:run
```

The minute is shared between three budgets: publishing (20 s), workflow steps (`ORCHESTRATOR_BATCH_SECONDS`, 20 s) and email delivery (`ORCHESTRATOR_MAIL_SECONDS`, 10 s). Nothing runs in the background, so hosts that disable `proc_open` are supported. `php artisan schedule:list` shows every entry.

### Health

```powershell
php artisan orchestrator:status --stale-minutes=10
```

The report lists:

- cron liveness for workflow steps and for publishing;
- due backlog and workflows that failed in the last day;
- unknown job types;
- whether `APP_KEY` can decrypt a stored credential;
- whether the shared storage is reachable.

The exit code is nonzero when something needs attention. `GET /api/health` returns the same checks as booleans, for an external monitor.

`orchestrator:prune` runs daily. It deletes completed jobs after 30 days and failed jobs after 90 days.

## Configuration

| Variable | Default | Purpose |
| --- | --- | --- |
| `ORCHESTRATOR_BATCH_LIMIT` / `ORCHESTRATOR_BATCH_SECONDS` | 25 / 20 | Workflow steps per cron run |
| `ORCHESTRATOR_MAIL_PER_SECOND` / `ORCHESTRATOR_MAIL_MAX_ATTEMPTS` / `ORCHESTRATOR_MAIL_SECONDS` | 5 / 5 / 10 | Email delivery. `top` and `bottom` emails share the rate 3:2, like the NestJS priority and bulk queues. |
| `ORCHESTRATOR_MAIL_BACKGROUND` | false | Set to true only if the host allows `proc_open`. Delivery then runs in the background for 50 s each minute, about 250 emails a minute instead of 50. |
| `TOKEN_REFRESH_LEAD_SECONDS` / `TOKEN_REFRESH_BATCH` | 86400 / 50 | Proactive token refresh |
| `DISABLE_X_ANALYTICS` / `AUTOPOST_FEED_MAX_BYTES` | false / 5 MB | Plugs and autopost |
| `OPENAI_API_KEY` | none | Autopost text and the AI steps of video and clipping |
| `CLOUDFLARE_*`, `RUNPOD_*`, `DEEPGRAM_API_KEY`, `FAL_KEY`, `ELEVENSLABS_API_KEY`, `EVOLINK_API_KEY` | none | Media processing, video generation and clipping |
| `POSTIZ_AI_VIDEO_CREDITS` / `POSTIZ_CLIPPING_MINUTES` | unmetered | Monthly allowances per organization |
| `CACHE_STORE` | `file` | Overlap locks. Keep `file` unless the cache tables exist. |

## Limits and differences from NestJS

- **Long AI calls.** Clipping transcription (Deepgram) and clip selection (OpenAI) are single calls that can take several minutes, so those steps use a 15-minute lease. Check that the host allows CLI processes that long. If it does not, run those steps on a host that does.
- **Email delivery is at least once.** If a sender stops after the mail server accepted a message but before the row is marked sent, the message is sent again. The same holds for an in-app notification step that is interrupted after it committed.
- **Deliberate differences:**
  - Repeat posts are queued as a new copy of the post for each occurrence, so every occurrence keeps its own receipt and can never be published twice.
  - A due job for a post that is no longer scheduled is dropped. NestJS marks such a post as "Already posted", which can flag a published post as failed.
  - Laravel has no Stripe subscriptions, so the NestJS subscription check before publishing is not applied.
  - Pending posts are polled once a minute for about 30 minutes. NestJS polled every 20 seconds for the same time.
- **No create/edit API yet.** The API has no routes to create or edit webhooks, plugs, autoposts or clippings, or to start video generation. The background workflows run when those records exist. `App\Services\Videos\VideoGeneration::start()` and `App\Services\Clipping\ClippingService::start()` are ready for those routes.
- **Plug scopes.** Plugs need OAuth scopes the API does not request yet: X `like.read`, Threads insights and replies, and LinkedIn social actions. Meta comments need `threads_manage_replies`, `pages_manage_engagement` and `instagram_manage_comments`. Adding them requires Meta app review, and existing channels must reconnect.
- **Not ported:**
  - Autopost pictures (DALL-E);
  - clip thumbnails;
  - Nostr comments (its publishing path was already unusable);
  - per-channel posting times for clipping drafts, because Laravel has none.

## Tests

The orchestrator tests run against a database migrated by the API:

```powershell
cd ../laravel-backend; php artisan migrate --force
cd ../laravel-orchestrator; php vendor/bin/phpunit
```

Use a dedicated test database. The tests use transactions, but they run against whatever `DB_DATABASE` points to.
