# Hostinger staging and migration rehearsal

Use a separate staging hostname, database, application key and social accounts. Next.js serves the dashboard and Laravel runs the API and scheduled publisher.

## Hostinger deployment

| Location | Example | Settings |
| --- | --- | --- |
| Next.js dashboard | https://staging.example.com | Set FRONTEND_URL to this origin and both NEXT_PUBLIC_BACKEND_URL and BACKEND_INTERNAL_URL to https://api.staging.example.com/api. Leave NOT_SECURED unset. Build from the monorepo with its lockfile and start the frontend workspace. |
| Laravel API | https://api.staging.example.com | Set APP_URL to this origin, FRONTEND_URL to https://staging.example.com, POSTIZ_COOKIE_DOMAIN to staging.example.com, and POSTIZ_SECURE_COOKIES to true. Set APP_ENV to staging and APP_DEBUG to false. Set the dedicated MySQL host, port, database, user and password from hPanel. |

Hostinger lists Node.js Web Apps on Business/Unlimited and Cloud plans. If the dashboard plan lacks Node.js Web Apps, deploy Next.js to a Node-capable host and point its custom staging hostname there. The dashboard uses Next.js server-side routes. The API subdomain shares the staging dashboard's cookie domain. [Hostinger Node.js Web Apps](https://www.hostinger.com/support/how-to-deploy-a-nodejs-website-in-hostinger/)

Build from the repository root with `pnpm install --frozen-lockfile` and `pnpm --filter ./apps/frontend run build`. Provide the three frontend URLs to the build environment and runtime. For platforms that supply a `PORT`, start with `pnpm --filter ./apps/frontend exec next start` so Next.js reads that port.

1. Create the API PHP website, dedicated database and database user in hPanel. Enable HTTPS and SSH if available. Confirm the web and CLI PHP versions separately, PHP 8.2 or newer within the Composer constraints, PDO MySQL, and outbound HTTPS to the configured providers. [Hostinger PHP configuration](https://www.hostinger.com/support/1583467-how-to-check-the-php-information-of-your-website-in-hostinger/)
2. Deploy [apps/laravel-backend](../apps/laravel-backend) with its public directory as the web root. If hPanel fixes the root to public_html, keep the app in a private sibling directory. Copy only the contents of public, including .htaccess, into public_html. If the sibling is named laravel, update the three paths in the copied index.php to ../laravel/storage/framework/maintenance.php, ../laravel/vendor/autoload.php and ../laravel/bootstrap/app.php. Verify that /.env, /vendor/ and /storage/ are inaccessible over HTTPS.
3. Run the following in the private app directory. Generate an application key only when initializing a new environment. Back it up with the environment configuration and allow the PHP process to write to storage and bootstrap/cache.

~~~sh
composer install --no-dev --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
php artisan key:generate
php artisan migrate --force
php artisan config:cache
php artisan route:cache
~~~

4. Check GET /api/health and GET /api/ready on the Laravel hostname. Sign in through the dashboard to verify CORS and cookies. Upload an image and check authenticated retrieval.
5. Add a Custom hPanel cron job using the absolute paths of the verified PHP binary and private Artisan file. Select the shortest interval supported by the plan, and record the actual interval and publish lag in UTC. Keep cron paused while reconciling imported workflows. Use php artisan postiz:publish-status to verify heartbeat and backlog after activation. [Hostinger cron setup](https://www.hostinger.com/support/1583465-how-to-set-up-a-cron-job-at-hostinger/)

~~~sh
/absolute/path/to/php /absolute/private/path/artisan schedule:run
~~~

6. Connect a staging Bluesky account. For Mastodon, register https://staging.example.com/integrations/social/mastodon as the callback. Publish a test image immediately and schedule a second test post. Confirm each provider receipt and the cron heartbeat. Cancel a third scheduled test and check that it produced no provider receipt. [Provider setup](../apps/laravel-backend/README.md#publish-to-bluesky)

## Fresh installations

Migrate an empty database and create a test workspace through the dashboard. The legacy export and workflow comparison apply to installations with existing data or jobs.

## Legacy installations

Run the export against a PostgreSQL backup or read-only source connection with the expected Prisma schema. The SQL produces one repeatable-read snapshot. Store it privately. It includes bcrypt hashes and media paths. Social credentials, API keys and session tokens stay in the source.

~~~sh
umask 077
psql -X -qAt -v ON_ERROR_STOP=1 --dbname=postiz_source \
  --file=apps/laravel-backend/operations/export-prisma.sql > /private/snapshot.jsonl
sha256sum /private/snapshot.jsonl
~~~

Retrieve each image from the verified source storage or object-store backup and give the copied file a name exactly matching its source media ID. The importer reads this private directory and accepts supported JPEG and PNG files.

Run the following in the private Laravel app directory. Use a dedicated, migrated, empty database with customer traffic and cron paused. A dry run checks target constraints in a transaction and rolls back. Applying requires the exact configured database name.

~~~sh
php artisan postiz:import-prisma /private/snapshot.jsonl \
  --database=staging_database --media-dir=/private/media > /private/dry-run.jsonl
php artisan postiz:import-prisma /private/snapshot.jsonl \
  --database=staging_database --media-dir=/private/media --apply > /private/applied.jsonl
~~~

Check the exit status and final report line. Reconcile source and inserted counts, skipped rows and review items. Spot-check membership roles, timestamps, Unicode content, attachments and receipts.

If the legacy installation uses the standard Mastodon integration, add --mastodon-origin with the verified legacy provider origin to both commands. It must match the enabled Laravel origin. Review any custom-instance channel separately.

| Source records | Import behavior |
| --- | --- |
| Organizations, users and memberships | Keeps UUIDs, roles, disabled memberships and deletion markers. Local bcrypt hashes remain usable. Review external-login accounts and password reset flags before switching routing. Require fresh sign-in and issue new organization API keys. |
| Bluesky and Mastodon channels | Keeps the provider account ID and imports connections disabled. Reconnect the same provider account. Legacy CUIDs map deterministically to UUIDs and the report lists the mapping. |
| Media and posts | Copies supported images with alt text and preserves supported attachments and receipts. Multi-channel groups split into one group per supported post. Review threads, unsupported providers, missing images, repeat posts and approval flows. The source scheduled time remains available when the actual publication time is unknown. |
| Pending posts | Eligible queued posts become drafts and their UTC schedule appears in the report. A queued item with a stored receipt becomes a published row for reconciliation. The import creates zero scheduler jobs. |

### Temporal workflow transfer

Compare the active PostgreSQL queue with open workflows and histories in the existing Temporal namespace. Start from the workflow IDs printed in the import report and look up older or successor workflows via the Temporal post ID search attribute. For each old post ID, record the destination ID, workflow state, in-flight activity or receipt, and final disposition.

Use the already authorized Temporal CLI profile for the old namespace. Compare its running executions with the export, then inspect all runs for an individual post where needed. [Temporal workflow commands](https://docs.temporal.io/cli/command-reference/workflow)

```sh
temporal workflow list --query 'ExecutionStatus="Running" AND postId IS NOT NULL' --output json
temporal workflow list --query 'postId="source-post-id"' --output json
temporal workflow show --workflow-id post_source-post-id --run-id source-run-id
```

| Observed state | Disposition |
| --- | --- |
| Waiting and publication has not started | Pause the source dispatcher, drain active publish activities and stop the matching workflow. Reconnect the destination channel, schedule the held draft explicitly and verify exactly one destination job. |
| Publishing in flight or outcome uncertain | Hold it. Check the activity history and provider before assigning the job to either scheduler. |
| Provider receipt confirmed | Retain the post as published with the verified receipt. Reconcile any disagreement between the two databases before activation. |
| Unsupported post or missing workflow | Review individually and retain the original in the legacy archive. |

Recheck the old namespace immediately before enabling Laravel cron. Record the cutoff timestamp and assign every remaining job to one scheduler.

## Backup and routing rehearsal

1. Pause staging writes. Back up MySQL consistently and copy private Laravel storage and the application key. Preserve the old backend URLs, frontend deployment and worker settings.
2. Restore the dump and the corresponding media into separate database and storage directories. Verify readiness, sign-in, image retrieval, counts and publication receipts with the restored scheduler paused.
3. Rehearse changing both Next.js backend URLs and deploying the new build. Confirm sign-in and calendar requests on the intended API. Revert both URLs and redeploy the previous build while the schedulers are paused. Resume the designated scheduler after confirming traffic and job ownership.
4. If Laravel accepted writes or reached a provider after the backup, reconcile those changes and receipts before resuming legacy publishing.

For a local rehearsal, generate PostgreSQL DDL from the repository's Prisma schema using pnpm exec prisma migrate diff --from-empty --to-schema-datamodel libraries/nestjs-libraries/src/database/prisma/schema.prisma --script. Apply the DDL to a disposable PostgreSQL database, then load [the synthetic fixture](../apps/laravel-backend/operations/rehearsal-fixture.sql). To test file transfer, supply a small valid PNG with the filename 00000000-0000-4000-8000-000000000010 in the source media directory. Then run the export and import above.
