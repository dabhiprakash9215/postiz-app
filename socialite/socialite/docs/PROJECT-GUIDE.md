# Postiz Project Guide

Postiz lets users connect social accounts, create posts, upload media, and schedule publication. This checkout runs a Next.js frontend, a TypeScript NestJS API, and a separate Temporal worker. PostgreSQL holds application records and Redis supports functions such as API rate limiting.

- [Repository file index](FILE-INDEX.md) links to every path tracked at the source revision.
- [Backend reference](BACKEND-REFERENCE.md) lists controller routes, Prisma models and documented environment variable names.
- [Laravel and MySQL migration plan](LARAVEL-MIGRATION.md) describes the work required for a PHP deployment.

## Architecture

```mermaid
flowchart LR
    User[Browser or API client] --> Edge[Public domain or reverse proxy]
    Edge --> UI[Next.js frontend]
    Edge --> API[NestJS backend]
    UI --> API
    API --> DB[(PostgreSQL)]
    API --> Redis[(Redis)]
    API --> Temporal[Temporal server]
    Temporal <--> Worker[NestJS orchestrator]
    Worker --> DB
    Worker --> Social[Social platform APIs]
    API --> Storage[Local media or Cloudflare R2]
    Worker --> Storage
```

In the bundled Docker setup, nginx listens on container port `5000`, published as host port `4007`. It routes `/` to Next.js on `4200`, strips the `/api/` prefix before proxying to NestJS on `3000`, and serves local files under `/uploads/`. When running the apps separately on Windows, the browser uses ports `4200` and `3000` directly. [nginx configuration](../var/docker/nginx.conf) · [Compose configuration](../docker-compose.yaml)

### Applications and shared libraries

| Path | Responsibility | Where to start |
| --- | --- | --- |
| `apps/frontend` | Next.js App Router, calendar and editor, account onboarding, media library, settings and integrations. | [Frontend scripts](../apps/frontend/package.json), [app routes](../apps/frontend/src/app), [components](../apps/frontend/src/components), [request proxy](../apps/frontend/src/proxy.ts) |
| `apps/backend` | NestJS HTTP API, request validation, authentication, organization selection, permissions, public API and webhooks. | [Bootstrap](../apps/backend/src/main.ts), [main module](../apps/backend/src/app.module.ts), [dashboard API module](../apps/backend/src/api/api.module.ts), [public API module](../apps/backend/src/public-api/public.api.module.ts) |
| `apps/orchestrator` | Temporal workflow worker and worker health endpoint. | [Worker module](../apps/orchestrator/src/app.module.ts), [workflow exports](../apps/orchestrator/src/workflows/index.ts), [activities](../apps/orchestrator/src/activities) |
| `apps/commands` | Command-line tasks for agent execution, configuration and token refresh. | [CLI entry point](../apps/commands/src/main.ts), [tasks](../apps/commands/src/tasks) |
| `apps/sdk` | TypeScript client package for API consumers. | [SDK README](../apps/sdk/README.md), [exported client](../apps/sdk/src/index.ts) |
| `apps/extension` | Browser extension build, manifest, background handlers and provider registry. | [Manifest](../apps/extension/manifest.json), [background entry](../apps/extension/src/background.ts), [provider registry](../apps/extension/src/providers/provider.registry.ts) |
| `libraries/nestjs-libraries` | Domain services, persistence, DTOs, platform providers, Temporal clients, storage, encryption, email and related features. | [Source modules](../libraries/nestjs-libraries/src), [database module](../libraries/nestjs-libraries/src/database/prisma/database.module.ts) |
| `libraries/helpers` | Cross-app configuration, fetch, subdomain, Swagger, authentication and utility helpers. | [Shared source](../libraries/helpers/src), [frontend fetch behavior](../libraries/helpers/src/utils/custom.fetch.func.ts) |
| `libraries/react-shared-libraries` | Shared form components, translations, UI helpers and toast handling. | [Shared UI source](../libraries/react-shared-libraries/src) |

### Request and publishing flows

1. **Dashboard requests.** The frontend sends requests to the backend URL and passes the current authentication and organization context. The backend's dashboard middleware verifies the JWT, looks up the current user and organization membership, and applies permission checks. Preserve how the `auth` and `showorg` cookies or headers work when changing the backend. Integration workers and public API clients use their own entry points. [Dashboard authentication middleware](../apps/backend/src/services/auth/auth.middleware.ts) · [Public API authentication middleware](../apps/backend/src/services/auth/public.auth.middleware.ts)
2. **Social account connection.** The dashboard integrations controller handles connection requests. The integration manager resolves provider implementations, and the integration service and repository manage account records and tokens. Account login providers and social publishing providers live in different directories. [Integrations controller](../apps/backend/src/api/routes/integrations.controller.ts) · [Integration manager](../libraries/nestjs-libraries/src/integrations/integration.manager.ts) · [Login providers](../apps/backend/src/services/auth/providers)
3. **Media upload.** The media controller and upload module receive files. Storage implementations support local disk and Cloudflare R2. The media service tracks application records, and the worker can process media when the corresponding features are configured. [Media controller](../apps/backend/src/api/routes/media.controller.ts) · [Upload implementations](../libraries/nestjs-libraries/src/upload) · [Media activities](../apps/orchestrator/src/activities/media.activity.ts)
4. **Create or schedule a post.** The posts controller sends requests to `PostsService`, which uses `PostsRepository` for persistence and starts a versioned Temporal workflow for scheduled publishing. Worker activities handle provider calls and record outcomes. Use the schema and workflow together when investigating states or retries. [Posts controller](../apps/backend/src/api/routes/posts.controller.ts) · [Post service](../libraries/nestjs-libraries/src/database/prisma/posts/posts.service.ts) · [Post activity](../apps/orchestrator/src/activities/post.activity.ts)
5. **Other background work.** The exported workflows also cover token refresh, email, autopost, media and video processing, clipping, and related maintenance. A Laravel queue design must account for the workflows used by the features being migrated. [Workflow exports](../apps/orchestrator/src/workflows/index.ts)

## Configuration and local setup

The root manifest pins Node.js `22.23.4` and pnpm `10.6.1`. The Windows launcher also has a fallback path for a locally installed Node.js `20.20.2`. Use the manifest versions for a fresh workspace. Copy `.env.example` to `.env` if you do not already have one. [Workspace manifest](../package.json) · [Environment template](../.env.example) · [Windows launcher](../start-postiz.ps1)

| Variable | Purpose |
| --- | --- |
| `DATABASE_URL` | PostgreSQL connection used by Prisma. Set it for the API, worker, and any schema command. |
| `REDIS_URL` | Redis connection used by the backend and shared services. |
| `TEMPORAL_ADDRESS` | Temporal endpoint. Use `localhost:7233` for a local runner, or the private service address in deployment. Use the accompanying namespace, TLS and authentication variables when the Temporal deployment requires them. |
| `JWT_SECRET` | Secret used to sign and verify application JWTs. |
| `MAIN_URL` and `FRONTEND_URL` | Public app URL and frontend origin. Update both for the deployed hostname. |
| `NEXT_PUBLIC_BACKEND_URL` and `BACKEND_INTERNAL_URL` | Browser-facing API URL and server-side API address. With the bundled proxy, the public API URL includes `/api`. Set public Next.js variables at build time for builds that embed them. |
| `STORAGE_PROVIDER` and `UPLOAD_DIRECTORY` | Local-filesystem or Cloudflare R2 storage. Use a persistent, writable path when storing media locally. |
| `EMAIL_PROVIDER` and provider credentials | Configure live email and activation flows as needed. See the template for Resend, Amazon SES and SMTP settings. |
| `ENCRYPTION_PROVIDER` and related key variables | Protect social tokens at rest and keep the key available to every service that needs to read existing tokens. |
| Provider-specific credentials | Enable the social accounts, sign-in providers, and optional features you intend to use. Configure callback URLs per provider. |

### Local infrastructure with Docker

Run these commands at the repository root. Start with a fresh local database or a disposable copy when running the schema initialization command.

```powershell
pnpm install --frozen-lockfile
docker compose -f docker-compose.dev.yaml up -d
pnpm run prisma-db-push
pnpm run dev
```

The development Compose file starts infrastructure and admin tools. Set the local PostgreSQL username, password and database in `DATABASE_URL` to match the `postiz-postgres` service in `docker-compose.dev.yaml`. The defaults in `.env.example` and the development Compose file differ. `pnpm run dev` starts the frontend, API, worker and extension in parallel. [Development Compose](../docker-compose.dev.yaml) · [Workspace scripts](../package.json)

### Existing Windows service scripts

`start-services.ps1` starts PostgreSQL, Redis and Temporal using local binaries and paths expected by that script. `start-postiz.ps1` expects the workspace dependencies and `.env` to exist. It starts the infrastructure, runs Prisma `db push`, regenerates the client if necessary, and starts or checks the API, worker and frontend. `stop-services.ps1` stops the local infrastructure it manages. Read the scripts before choosing the Windows route or Docker, since both use the same local database, Redis and Temporal ports. [Start local infrastructure](../start-services.ps1) · [Start Postiz apps](../start-postiz.ps1) · [Stop local infrastructure](../stop-services.ps1)

| Local check | Address |
| --- | --- |
| Frontend | `http://localhost:4200/auth` |
| Backend registration check | `http://localhost:3000/auth/can-register` |
| Backend Swagger UI | `http://localhost:3000/docs` |
| Orchestrator health | `http://localhost:3002/health/status` |
| Temporal UI | `http://localhost:8080` with Compose or `http://localhost:8233` with the Windows service script |

`pnpm run build` builds the three application packages. `pnpm test` runs the configured Jest command. When testing a publishing change, use a sandbox or test social account. Confirm sign-in, organization isolation, media upload, one immediate publish, and one scheduled publish. Verify the provider receipt and that retries do not publish the same post twice. [Jest configuration](../jest.config.ts) · [Root commands](../package.json)

## Deployment with a Hostinger domain

Hostinger's supported Node.js plans can connect to external PostgreSQL, including Supabase. Their web and cloud plans restrict Docker and always-running background workers. A successful database connection gives the API database access, while scheduled publishing needs a deployment that can also run the worker and Temporal. [External PostgreSQL on Hostinger](https://www.hostinger.com/support/connecting-a-supabase-database-to-a-hostinger-node-js-application/) · [Hostinger Node.js limits](https://www.hostinger.com/support/hostinger-node-js-limits-for-web-and-cloud-plans/)

1. Deploy Postiz, PostgreSQL, Redis and Temporal on infrastructure with an always-on runtime. The Railway Temporal template is an example for stock Postiz. To deploy changes from this checkout, use an image built from your revision. The repository Compose file points to the upstream `latest` image, and `Dockerfile.dev` shows how this source builds the app image. [Railway template](https://railway.com/deploy/postiz--postiz-with-temporal) · [Source Docker build](../Dockerfile.dev)
2. Configure the app's public URL, browser API URL, private service addresses, media storage, secrets, and provider callbacks before verifying deployment. Keep PostgreSQL, Redis, and Temporal on private service addresses where supported.
3. Add your desired hostname, such as `postiz.example.com`, to the app service. Add the provided `CNAME` and verification `TXT` records wherever that domain's DNS is managed, such as Hostinger hPanel. Wait for domain verification and HTTPS. [Railway custom-domain setup](https://docs.railway.com/networking/domains/working-with-domains)
4. Check login, media URLs, and publication through the final public hostname. Use the app logs and Temporal UI to trace scheduled jobs.

## Build and repository configuration

| File | Purpose |
| --- | --- |
| [Package manifest](../package.json), [workspace](../pnpm-workspace.yaml) and [lockfile](../pnpm-lock.yaml) | Runtime requirements, scripts, package boundaries and pinned dependency resolution. |
| [Base TypeScript config](../tsconfig.base.json) | Shared compiler settings and workspace import aliases. |
| [Next.js config](../apps/frontend/next.config.js) | Frontend rewrites, redirects, headers and Sentry build configuration. |
| [Compose](../docker-compose.yaml), [development Compose](../docker-compose.dev.yaml) and [nginx config](../var/docker/nginx.conf) | Full container stack, local dependencies and public request routing. The full Compose also defines a separate PostgreSQL store and Elasticsearch for Temporal, plus Temporal UI and admin tools. |
| [Temporal configuration](../dynamicconfig) | Temporal dynamic configuration mounted by Compose. |
| [Railway config](../railway.toml) | Declares build dependencies. A deployment still needs service topology, networking and environment variables. |
| [CI workflows](../.github/workflows) | Build, container and extension workflows along with repository automation. |
| [Project license](../LICENSE) | AGPL-3.0 project terms. Review distribution and network-use obligations if operating a modified fork. |

The repository file index is keyed to commit `65009b8f`. Use `package.json` and the lockfile to determine runtime and dependency versions for that source revision.
