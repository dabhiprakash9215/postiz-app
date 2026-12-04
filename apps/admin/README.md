# Socialite Admin

## Phase 1 · Authentication

Run the Laravel migrations before deploying the console. Use an existing active local Laravel account with the super-admin role. Console operators receive separate, revocable monitoring access through an invitation to an active local account. Admin sessions are separate from the main app, cookie-based, and expire after four hours.

For local development, set `ADMIN_CONSOLE_URL=http://localhost:4300` in the Laravel environment and use the same address in the browser. Start Laravel on port 8000 and run `npm ci` followed by `npm run dev` in this directory. Set `ADMIN_CONSOLE_EMAIL_VERIFICATION=true` to test email verification with your configured development mail transport.

In production, set Laravel's `APP_ENV=production` and serve the build under a dedicated HTTPS origin. Set `ADMIN_CONSOLE_URL` to that exact origin. Route `/api/console/*` to Laravel on the same origin and use the SPA entry point for navigation paths. Apply the response headers in [vite.config.ts](./vite.config.ts) at the web server or reverse proxy. Laravel requires a working mail transport for the production sign-in verification code and operator invitations. Use shared production rate-limiter storage when running multiple instances.

## Phase 2 · Monitoring and settings

The overview, error log, queue monitor, and CSV export read Laravel data. Configure the main frontend URL with `FRONTEND_URL` to display the Meta verification URLs. The refresh interval applies to the overview and queue monitor. The rate-limit control applies to scheduled publishing retries, and the strict origin control applies to browser writes in the main dashboard. Console writes always require the configured console origin.

Run the Laravel backend scheduler so it can call `postiz:admin-token-digest` hourly. The digest sends at most one summary per UTC day when enabled, a support email has been configured, and a token is due to expire within seven days.

### Cron management

Super Admins manage the registered Laravel schedules from **Cron Management**. Cadence overrides, pause/resume, manual requests and cancellation persist in the backend database. The page shows scheduler heartbeats, the next scheduled run and the execution history. Pausing clears any waiting manual request. A job already running can finish.

Use **View log** on a run to inspect its saved output, failure type and result. Completed runs capture up to 8 KiB of recognized command output. Unexpected lines are withheld to protect provider credentials and personal data. Logs start with runs recorded after the log migration. A running job publishes its output at completion.

Run the backend database migrations and keep the host's `php artisan schedule:run` entry active for the backend and any deployed orchestrator. The backend and orchestrator share the cron control tables. Backend publishing, Gmail sync and Twitch checks follow the `POSTIZ_BACKEND_SCHEDULER` deployment flag. Manual requests are picked up on the owning scheduler's next eligible tick. The host cron entry stays in server configuration.

## Phase 3 · Account and billing operations

Super admins can inspect memberships and open an audited, read-only support view for an eligible user's workspace. Support access requires the administrator's password and a reason. Channel health reflects the stored credential, refresh and expiry status. Configured Twitch channels also support a live check. Stripe invoice refresh requires the server-side `STRIPE_SECRET_KEY` and a linked Stripe customer for the selected workspace. The billing section also links to the existing Razorpay payments view.

Run `npm run lint` and `npm run build` for the frontend. Run `php vendor/bin/phpunit --filter AdminConsoleTest` against a migrated test database.

## Production preflight

Run `php artisan postiz:verify-admin-release --config-only` from the Laravel backend before routing traffic. It checks production mode, the HTTPS origin, the application key, the configured mail transport, the database schema and whether an active local super-admin account exists.

Run `php artisan postiz:verify-admin-release` from the deployed backend after enabling the reverse proxy. The command checks the login page security headers and confirms that the same-origin admin session API requires authentication. It reports whether a Stripe key is configured. Verify email delivery and Stripe access with the designated staging account before opening production access.
