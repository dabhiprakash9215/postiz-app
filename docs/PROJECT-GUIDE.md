# Postiz Project Guide

| App | Role |
| --- | --- |
| [React frontend](../apps/react-frontend) | React and Vite dashboard. React Router routes are in `src/App.tsx`. Components, hooks, and styles live directly under `src`. |
| [Laravel backend](../apps/laravel-backend/README.md) | API, MySQL schema, uploads and provider integrations. |
| [Laravel orchestrator](../apps/laravel-orchestrator/README.md) | Scheduled publishing and background jobs. It shares the API database and application key. |
| [Node SDK](../apps/sdk/README.md) | Client for the organization-key API. Its build uses the frontend's shared contracts. |

## Run locally

Install Composer dependencies and configure each Laravel app using its `.env.example`. Apply migrations from `apps/laravel-backend` and start the API on port `8000`.

```sh
cd apps/laravel-backend
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8000
```

In a separate terminal, install the JavaScript dependencies and start the dashboard.

```sh
cd apps/react-frontend
npm ci
npm run dev
```

The dashboard is at `http://localhost:4200`. Set the Laravel `FRONTEND_URL` to that origin. Vite can proxy `VITE_BACKEND_URL=/api` to Laravel, or you can set `VITE_BACKEND_URL` to the configured API origin followed by `/api`. Run `php artisan schedule:run` from `apps/laravel-orchestrator` each minute for background work.

## Build and test

Run `npm run build` from `apps/react-frontend` to produce `dist/`. To build the SDK, install the frontend dependencies first, then run `npm ci` and `npm run build` from `apps/sdk`. Run `php vendor/bin/phpunit` in either Laravel app with a dedicated migrated test database.

## Deployment with a Hostinger domain

Build the frontend with its public API and frontend URLs set, then serve `dist/` with an `index.html` fallback for client routes. Deploy Laravel with `public/` as the web root and configure cron for the orchestrator. See the [Hostinger staging runbook](HOSTINGER-STAGING.md).

The [migration plan](LARAVEL-MIGRATION.md), [legacy API reference](BACKEND-REFERENCE.md) and [parity report](BACKEND-PARITY-REPORT.md) describe the previous NestJS stack. The active API is defined in [Laravel's routes](../apps/laravel-backend/routes/api.php).
