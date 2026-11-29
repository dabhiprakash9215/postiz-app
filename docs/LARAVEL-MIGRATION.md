# Laravel and MySQL Migration Plan

The proposed target is a Laravel API backed by MySQL that can serve the existing Next.js frontend. Moving the API and replacing Temporal are separate engineering tasks. For a shared-hosting deployment, scheduling, retries and concurrency need a design that can run within the host's verified cron and PHP limits.

## Phase sequence

| Phase | Depends on | Deliverable |
| --- | --- | --- |
| [0. Hosting and API contract](#phase-0-hosting-and-api-contract) | Current Postiz checkout | Verified hosting limits and agreed API and feature scope |
| [1. Laravel and database foundation](#phase-1-laravel-and-database-foundation) | Phase 0 | Working Laravel app and first MySQL migrations |
| [2. Login and organizations](#phase-2-login-and-organizations) | Phase 1 | Existing frontend signs in and accesses the correct organization |
| [3. First social provider and immediate publishing](#phase-3-first-social-provider-and-immediate-publishing) | Phase 2 | Connect, upload, draft and publish now through one provider |
| [4. Scheduled publishing and retries](#phase-4-scheduled-publishing-and-retries) | Phase 3 | Scheduled posts, retries and token refresh verified on the target runtime |
| [5. Remaining features](#phase-5-remaining-features) | Phase 4 | Parity for all features agreed for launch |
| [6. Staging and data migration rehearsal](#phase-6-staging-and-data-migration-rehearsal) | Phase 4 and any Phase 5 features required for launch | Verified staging deployment, import and rollback rehearsal |
| [7. Production cutover and verification](#phase-7-production-cutover-and-verification) | Phase 6 | Live Laravel API, reconciled schedules and a verified production publish |
| [8. Post-launch monitoring and maintenance](#phase-8-post-launch-monitoring-and-maintenance) | Phase 7 | Release checks, publishing diagnostics and a maintenance procedure |

Phases 0 through 4 produce a pilot for one social provider. A pilot can skip the remaining features in Phase 5 and continue to staging once its scope is agreed.

## Phase 0 Hosting and API contract

- Check the actual Hostinger plan for PHP CLI, required extensions, Composer deployment, database engine and version, document root, cron frequency, execution time, memory and outbound HTTPS. Run a small staging check for each constraint that affects publishing. Set a scheduling delay target based on the measured cron interval and job runtime.
- Choose where the existing Next.js app will run. Verify the deployment supports its server-side requests, request proxy and dynamic routes. Decide whether frontend and API share a public origin and map the external `/api` prefix and OAuth callback URLs accordingly.
- Choose the first social provider based on the availability of test credentials and a test account. Agree which additional providers and features are required for the first live release. Decide how to handle existing sessions, passwords, encrypted social tokens and API keys, including when users must sign in again or reconnect.
- Capture baseline requests and responses from a running test instance for login, organization selection, OAuth callbacks, media uploads, drafts and publishing. Record status codes, response fields, cookies, headers and validation errors. Use synthetic fixture data. Check the current [API reference](BACKEND-REFERENCE.md), [frontend API client](../libraries/helpers/src/utils/custom.fetch.func.ts) and [Next.js request proxy](../apps/frontend/src/proxy.ts).

**Completion check.** The target host can execute PHP and connect to its database. The frontend runtime, first provider, scheduling constraints and API contract are recorded.

## Phase 1 Laravel and database foundation

- Create the Laravel app with API route groups, environment configuration, health and readiness endpoints, and structured logging. Set its public document root to `public/` and configure the frontend-to-API routing agreed in Phase 0. Keep secrets and logs outside the public web root.
- Build the first migrations for users, organizations and memberships. Define ID formats, foreign keys, indexes, unique constraints and deletion behavior. Add feature tables during their corresponding phases. Map PostgreSQL timestamp types to an explicit UTC convention with the required precision. Verify MySQL collation matches case-insensitive search and uniqueness requirements. [Prisma schema](../libraries/nestjs-libraries/src/database/prisma/schema.prisma) · [User lookup](../libraries/nestjs-libraries/src/database/prisma/users/users.repository.ts)
- Establish staging deployment and repeatable migrations. Use seed accounts and fixtures to test model relationships and restore a disposable database from backup.

**Completion check.** Laravel starts on the target staging runtime, its readiness check reaches MySQL, and migrations run successfully against a fresh database.

**Status.** The [Laravel foundation](../apps/laravel-backend/README.md) runs locally. Its migrations, health and readiness endpoints, PHPUnit tests, and a sample backup restore passed against an isolated MariaDB instance. The staging completion check remains open until the Hostinger PHP runtime and database are available for verification.

## Phase 2 Login and organizations

- Implement the sign-in, registration, activation and session-related behavior needed by the existing frontend. Preserve required cookies and headers, including `auth` and `showorg`, plus error formats and organization selection. Validate cookie attributes and credentialed requests from the actual frontend origin.
- Implement membership checks and role policies for protected routes. Derive permissions from current database records. Scope reads and writes to the authorized organization, including requests that carry a different organization identifier. [Auth controller](../apps/backend/src/api/routes/auth.controller.ts) · [Auth middleware](../apps/backend/src/services/auth/auth.middleware.ts) · [Permission rules](../apps/backend/src/services/auth/permissions)
- Test valid and rejected sign-ins, expired sessions, organization switching, revoked membership and attempts to access another organization's data.

**Completion check.** Two test users can sign in from the existing frontend, switch between their authorized organizations, and receive a denial for cross-organization access.

**Local verification.** Two test accounts signed in through the existing Next.js form with API requests routed to Laravel for the browser test. The organization selector switched to an invited workspace, and the API refused access before the invite was accepted. Database-backed tests cover logout revocation, one-time tokens and denying access after membership removal. See [Next.js preview setup](../apps/laravel-backend/README.md#connect-the-nextjs-frontend). Hostinger hosting and live email delivery are part of staging verification.

## Phase 3 First social provider and immediate publishing

- Add migrations and Laravel services for integrations, media and posts. Implement the selected provider's connection and disconnect flow and store credentials securely. Verify that the staging site can reach the provider and confirm its published receipt.
- Implement upload, media validation and storage. Retain the media identifiers and metadata the frontend expects. Check that the provider can fetch the required media URL.
- Implement draft creation and editing and a publish-now path. Record the provider's publication ID and outcome. For a retry or a timeout after submission, use provider idempotency or reconcile with the provider when supported. [Integrations controller](../apps/backend/src/api/routes/integrations.controller.ts) · [Media controller](../apps/backend/src/api/routes/media.controller.ts) · [Posts controller](../apps/backend/src/api/routes/posts.controller.ts)

**Completion check.** A test user connects one account, uploads supported media, edits a draft and publishes it through the existing frontend. The saved publication ID matches the provider response.

**Pilot provider.** Bluesky uses the existing credential form with an app password and a short-lived connection challenge bound to the signed-in user and organization. The Laravel adapter uploads images directly to the account's Bluesky-hosted server. It reuses the same record key to reconcile uncertain publication attempts. [Setup and supported content](../apps/laravel-backend/README.md#publish-to-bluesky) · [Bluesky publishing guide](https://docs.bsky.app/docs/tutorials/creating-a-post)

**Local verification.** The existing Next.js form connected a Bluesky account to Laravel in the browser. A browser test saved a draft, reopened it, edited it, and published with **Post Now**. An HTTP test covered uploading an image and publishing it with the draft. Both used simulated Bluesky responses and verified the stored receipt. A live test-account publish and Hostinger staging verification remain open.

## Phase 4 Scheduled publishing and retries

- Create a durable MySQL job table that records due time, status, attempts, lease expiry and last error. Wire a Laravel command to claim bounded batches through cron. Apply an overlap lock and claim jobs transactionally using features supported by the target database. Keep provider requests outside database transactions. [Laravel scheduling](https://laravel.com/docs/12.x/scheduling)
- Handle scheduled post edits and cancellation, token refresh, request timeouts, provider rate limits, expired job leases and exhausted retries. Use provider idempotency where available. If the outcome of a publish is uncertain, reconcile with the provider or surface it for review before retrying. Record job and post IDs for tracing, and add a check for stale cron runs or growing backlog. [Current publishing workflows](../apps/orchestrator/src/workflows/post-workflows) · [Publishing activities](../apps/orchestrator/src/activities/post.activity.ts)
- Test overlap, job interruption, cancellation, provider timeout after acceptance, credential expiry and scheduling delay on the target host. Check job recovery with more due posts than one cron run can process.

**Completion check.** The target host publishes, reschedules and cancels test posts within the agreed timing. Overlapping runs and simulated failures preserve a single publishing owner per job.

The Laravel implementation uses a MySQL-backed queue and one cron invocation of `schedule:run` per minute. Use `postiz:publish-status` to check that cron is running and to identify overdue or failed work. [Cron setup](../apps/laravel-backend/README.md#run-the-scheduler)

**Local verification.** The existing Next.js composer queued a future Bluesky post. The Artisan worker left it queued before the due time and saved the simulated provider receipt afterward. MariaDB integration tests cover rescheduling, cancellation, overlap, expired leases, token refresh, rate-limit backoff and retry exhaustion. The target Hostinger cron interval and a live Bluesky publish still need staging verification.

## Phase 5 Remaining features

- Add social providers one by one and verify OAuth, token refresh, supported media and failure behavior for each. Add the analytics, webhooks, public API, SDK, extension, billing, email and AI or video features agreed for release.
- Map each background feature to the relevant [Temporal workflow](../apps/orchestrator/src/workflows/index.ts). Measure resource-intensive features such as video processing before deciding whether to deploy them on shared hosting or dedicated compute.
- For each included feature, add API contract checks and a test against the relevant frontend or client entry point. Record any feature postponed beyond launch.

**Completion check.** All launch-scope features pass their individual checks. Postponed features have an agreed release scope.

### Laravel pilot release scope

This phase adds Mastodon with one configured instance, Bluesky engagement analytics, and an organization-key public API for the existing TypeScript SDK. Mastodon uses the same publisher and cron queue from Phase 4. The analytics route reads the provider's current counts when a user opens the dashboard. [Mastodon setup](../apps/laravel-backend/README.md#connect-mastodon) · [Analytics](../apps/laravel-backend/README.md#bluesky-analytics) · [Organization API](../apps/laravel-backend/README.md#organization-api-and-sdk)

Local verification covered both migrations on MariaDB, Mastodon OAuth and scheduled retry with simulated provider responses, and the Bluesky analytics page in Chromium. The TypeScript SDK listed integrations, uploaded media, and created, listed, and deleted a draft against the local Laravel API.

Additional platforms, delivery webhooks, OAuth apps for the public API, MCP, browser extension support, billing and AI or video processing remain outside this pilot scope. Live Mastodon authorization and publishing require an OAuth app and a test account on the staging instance.

## Phase 6 Staging and data migration rehearsal

Use the [Hostinger staging runbook](HOSTINGER-STAGING.md) for the fresh install, Prisma export, MySQL import, Temporal handoff and rollback procedures.

- Deploy with production-like frontend routing, PHP configuration, storage, cron and provider callback URLs. For a fresh installation, validate a clean migration and seed only test data. For an existing installation, rehearse a repeatable PostgreSQL export and MySQL import in dependency order.
- Preserve external IDs and relationships. Compare row counts, find orphaned records, and sample timestamps, metadata, media URLs, publication receipts and credential behavior. Test backup restoration and document the production routing change and rollback steps.
- Compare pending Temporal workflows with scheduled posts and test how to transfer each job. Confirm that in-flight publications can be identified and reconciled before the replacement scheduler takes ownership.

**Completion check.** Staging passes the end-to-end publish flow, the import reconciles, and both cutover and rollback have been rehearsed.

**Local rehearsal.** PostgreSQL 18 with the repository's Prisma schema exported synthetic workspaces, accounts, integrations, media and posts. MariaDB 10.4 passed dry-run, apply, rejection of a nonempty target, and transaction and file cleanup after a truncated snapshot. Restoring the database and private storage preserved legacy bcrypt sign-in, image bytes and stored publication receipts over HTTP. The import created zero jobs, and scheduling one held draft twice produced a single Laravel job. The Next.js production build and 21 Laravel tests passed. The actual Hostinger plan, staging publish and live Temporal reconciliation still need verification.

## Phase 7 Production cutover and verification

1. Back up the source database and media. Set a transition window, pause post changes if the final sync requires it, and stop the old worker from claiming jobs being moved. Reconcile in-flight publication attempts with provider receipts.
2. Apply the final data sync and activate the Laravel API and scheduler. Confirm the old and new runtimes have exclusive ownership of their assigned jobs. Switch the API routing and verify the final public hostname and OAuth callbacks.
3. Verify sign-in, account connection, media upload, immediate publishing and scheduled publishing. Monitor cron liveness, backlog and failed jobs against the launch criteria. If rolling back after Laravel has accepted writes or published posts, first reconcile those changes and receipts before restoring the old route or worker.

**Completion check.** Production passes the launch checks, scheduled jobs and receipts reconcile, and operators can trace a failed run and execute the rehearsed rollback.

### Production cutover checklist

Before switching traffic, record the operator, production frontend and API origins, deployed revision, previous deployment, maintenance window in UTC, rollback decision time, backup locations and staging verification results. Use the staging checks on the same hosting plan and record the measured cron interval. For a legacy installation, record the Temporal namespace and connection used for the workflow inventory. [Staging deployment and workflow handoff](HOSTINGER-STAGING.md)

1. Keep the Laravel scheduler disabled while preparing the production configuration. Confirm the database, private storage, application key, HTTPS, cookie domain, and provider callback URLs. For a fresh install, run the schema migrations on the dedicated database. For a legacy migration, suspend old dashboard and API writes, stop the source dispatcher from assigning transferred jobs, and drain or identify active publish attempts. Record the UTC cutoff. Back up PostgreSQL, legacy media, and any existing destination data and private storage. Use a consistent export taken at the cutoff. [Hostinger backups](https://www.hostinger.com/support/5981435-how-to-download-backups-at-hostinger/) · [Hostinger database exports](https://www.hostinger.com/support/4536328-how-to-export-a-database-over-ssh-in-hostinger/)
2. For a legacy migration, run the final import against a fresh, migrated destination and reconcile the report with the last workflow inventory. Keep each uncertain publication on hold until its provider outcome is known. Record each transferred post's source ID, destination ID, workflow and run ID, deadline, assigned scheduler and receipt. Queue verified transfers only after reconnecting the channel and removing old scheduler ownership.
3. Deploy the frontend with production values for `FRONTEND_URL`, `NEXT_PUBLIC_BACKEND_URL`, and `BACKEND_INTERNAL_URL`. The two backend values include the Laravel `/api` prefix. Check the active browser route and configured provider callbacks. Run the read-only preflight from the deployed Laravel directory while cron is paused. Switch routing to the new build once the checks pass and enable the Laravel cron for its assigned jobs.
4. Use a designated test workspace and provider account. Verify sign-in and sign-out, channel connection, image upload and retrieval, one immediate test publish, and one future scheduled publish. Record each local post ID and provider receipt. Confirm a cancelled test schedule produces no provider receipt. Review the dashboard and API for the agreed smoke tests before reopening normal writes.
5. Run the release check with the stale threshold measured during staging. Observe successful cron cycles, publish lag, and failed jobs for the agreed window. Match the saved receipts to the provider accounts. Use the Laravel daily logs and post IDs to trace any failed attempt before retrying.

```sh
php artisan postiz:verify-release --before-cron
php artisan postiz:verify-release --stale-minutes=10
```

The first line in the report checks the Laravel liveness and database readiness endpoints, the dashboard login page and, for separate origins, credentialed login CORS. The second command also prints the scheduler report and returns a nonzero exit code when endpoints, cron liveness, overdue backlog or failed jobs need attention. Use manual smoke tests for browser sessions, OAuth and provider receipts.

### Production rollback

- **Before the new API accepts writes or the publisher reaches a provider.** Pause Laravel cron. Restore the previous frontend routing and runtime configuration. Confirm the old dashboard points at the old API. Reassign any transferred jobs using the saved inventory before restarting the old scheduler.
- **After new writes or a possible provider publish.** Pause Laravel cron and writes, then take a consistent snapshot of MySQL and private storage. Preserve logs, publication receipts, media and both scheduler inventories. Compare mutable records, post IDs and provider receipts against the cutoff. Include deletes, since an updated-at query alone omits removed rows. Review each unknown in-flight outcome in provider history. Resume an older runtime only after recording how post-cutoff writes and receipts will be carried over and confirming that published or uncertain posts cannot be replayed. The Phase 6 importer transfers PostgreSQL to MySQL; reverse reconciliation is an operator task.

Use the read-only query below to start inspecting Laravel publish activity. Substitute the recorded UTC cutoff. Compare the output with the backups and workflow inventory so deleted rows, historical receipts and source-side activity are included.

```sql
SET @cutoff_utc = '2026-01-01 00:00:00.000';
SELECT p.id, p.organization_id, p.state, p.publish_started_at,
       p.provider_write_started_at, p.published_at, p.release_id,
       p.release_url, j.status AS job_status, j.attempts, j.leased_until
FROM posts p
LEFT JOIN scheduled_publish_jobs j ON j.post_id = p.id
WHERE p.updated_at >= @cutoff_utc
   OR j.updated_at >= @cutoff_utc
   OR p.state = 'PUBLISHING'
   OR j.status = 'running'
ORDER BY p.id;
```

**Local verification.** The release command passed against the local Laravel API and a dashboard HTTP fixture. Automated tests cover successful preflight, a dashboard redirect, failed credentialed CORS and stale cron. Hostinger staging and the live traffic switch remain pending.

## Phase 8 Post-launch monitoring and maintenance

After Phase 7, record the maintenance owner, production origins, measured cron interval, and the agreed thresholds for alerting on a missed cron run or overdue publishing. Run checks against staging before applying the same procedure to production.

| Check | What to use |
| --- | --- |
| API availability | Probe GET /api/health and GET /api/ready from outside the host. Investigate database connectivity or migrations if readiness fails. |
| Release and publishing health | Run the release check from the deployed Laravel directory. It checks the dashboard and API and reports cron heartbeat, overdue jobs, failed scheduled jobs and interrupted immediate publishes. Its exit code is nonzero when a check needs attention. |
| Incident details | Use the read-only publishing report to list failed scheduled jobs, expired leases and immediate publication failures or interruptions. To check a known post, pass its UUID. The report uses UTC and includes state, attempts, timing and whether a receipt exists. |

```sh
php artisan postiz:verify-release --stale-minutes=10
php artisan postiz:publish-status --stale-minutes=10
php artisan postiz:publish-inspect --stale-minutes=10 --limit=20
php artisan postiz:publish-inspect --post=POST_UUID
```

Set the threshold to suit the measured cron interval and acceptable publishing delay. Where an independent check runner is available, use it to detect a stale scheduler heartbeat even if hPanel cron stops running. Use hPanel cron output and Laravel logs when tracing a run. Keep reports within the operator workspace because they contain workspace and post IDs. [View cron output in hPanel](https://www.hostinger.com/support/5647075-how-to-check-the-output-of-a-cron-job-at-hostinger/)

- For a stale heartbeat, check the scheduled command, PHP CLI path and permissions, then compare its output with the last completed timestamp. For overdue jobs, review the earliest due time and next-attempt timestamps to distinguish a backlog from an active provider backoff.
- For a failed or interrupted publish, inspect the original post and its provider account. Resolve any ambiguous provider outcome before retrying through the existing flow. An expired lease may already be eligible for the Laravel worker to reclaim. Check current state before taking manual action.
- At the chosen backup interval, capture the database and private media and keep the matching application key in protected storage. Check backup age and periodically restore to a separate environment using the staging procedure. Verify sign-in, image retrieval and a stored receipt after restore. [Backup rehearsal](HOSTINGER-STAGING.md#backup-and-routing-rehearsal)
- Re-run the release check after changing PHP, database, frontend configuration or a provider's credentials. Keep the previous deployment reference and record any incident with the relevant times, post ID, confirmed outcome and action taken.

**Completion check.** Production endpoint checks and scheduler monitoring run at the agreed cadence. The maintenance owner can investigate a publish incident, verify the provider outcome and restore a backup.

**Local verification.** The CLI reported a stale local cron heartbeat and an empty incident report for the current local database. The database-backed test verified failed jobs, expired leases and interrupted immediate publishes using synthetic rows, without calling a social provider or retrying a post. Production monitoring still requires the live Phase 7 deployment.

## API and file mapping

The Laravel paths below describe proposed files. The source controllers, DTOs and frontend client define the compatibility contract. Preserve external URL prefixes, payload and response shapes, status codes, cookies and headers actually required by consumers. Laravel API responses and validation errors may need explicit formatting to match existing behavior.

| Current implementation | Proposed Laravel location and work |
| --- | --- |
| [Dashboard route registration](../apps/backend/src/api/api.module.ts) and [public v1 route](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts) | `routes/api.php` for dashboard and public routes, with route groups for distinct authentication methods. Include webhook routes and configure the public prefix to match existing URLs. |
| [Auth controller](../apps/backend/src/api/routes/auth.controller.ts), [auth middleware](../apps/backend/src/services/auth/auth.middleware.ts) and [permission rules](../apps/backend/src/services/auth/permissions) | `app/Http/Controllers/AuthController.php`, `app/Http/Middleware/` and `app/Policies/`. Preserve session behavior, activation, actor and organization checks, and membership scoping. |
| [Public authentication middleware](../apps/backend/src/services/auth/public.auth.middleware.ts) and [MCP bootstrap](../libraries/nestjs-libraries/src/chat/start.mcp.ts) | Dedicated public API middleware. Handle OAuth clients, authorization scopes and MCP endpoints separately if included in the release. |
| [Posts controller](../apps/backend/src/api/routes/posts.controller.ts), [post domain and persistence](../libraries/nestjs-libraries/src/database/prisma/posts) and [DTOs](../libraries/nestjs-libraries/src/dtos) | `app/Http/Controllers/PostController.php`, `app/Http/Requests/`, `app/Http/Resources/` and `app/Services/Posts/`. Preserve draft, scheduling, editing, deletion and response behavior. |
| [Social integrations](../libraries/nestjs-libraries/src/integrations) | `app/Services/Social/` with one adapter per provider. Implement authorization, token refresh, publishing, provider-specific attachments and error handling. |
| [Media controller](../apps/backend/src/api/routes/media.controller.ts) and [storage implementations](../libraries/nestjs-libraries/src/upload) | `app/Http/Controllers/MediaController.php` and `config/filesystems.php`. Preserve media IDs, metadata, MIME handling and public access where providers fetch media. |
| [Prisma schema](../libraries/nestjs-libraries/src/database/prisma/schema.prisma) and [repository modules](../libraries/nestjs-libraries/src/database/prisma) | `database/migrations/` and `app/Models/`. Recreate keys, tenant relationships, constraints, indexes and states using compatible MySQL types. |
| [Worker workflows and activities](../apps/orchestrator/src) | `routes/console.php`, `app/Console/Commands/` and `app/Jobs/`. Rebuild scheduled publishing, token refresh and other selected jobs with durable execution state. |
| [Frontend API client](../libraries/helpers/src/utils/custom.fetch.func.ts) and [SDK](../apps/sdk/src/index.ts) | Build API contract fixtures in `tests/Feature/`. Verify existing frontend and SDK consumers against the Laravel API on staging. |

For a VPS-free deployment with the existing stack, see the [deployment section in the project guide](PROJECT-GUIDE.md#deployment-with-a-hostinger-domain).
