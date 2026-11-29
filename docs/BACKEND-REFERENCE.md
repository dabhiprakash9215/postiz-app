# Postiz Backend Reference

See the [project guide](PROJECT-GUIDE.md) for how the API, worker and database fit together.

## HTTP controller routes

Paths are relative to the service root. The bundled nginx deployment prefixes public backend URLs with an external `/api` segment. The worker health endpoint belongs to the orchestrator. NestJS route registrations and feature flags determine availability. Use each controller and its DTOs for request shapes, authentication and response behavior.

The backend also registers Swagger at [`/docs`](../libraries/helpers/src/swagger/load.swagger.ts) and mounts MCP and discovery endpoints through [start.mcp.ts](../libraries/nestjs-libraries/src/chat/start.mcp.ts). The tables below cover decorated controller routes.

| Method | Service path | Source |
| --- | --- | --- |
| GET | `/admin/errors` | [admin.controller.ts](../apps/backend/src/api/routes/admin.controller.ts#L28) |
| GET | `/admin/errors/platforms` | [admin.controller.ts](../apps/backend/src/api/routes/admin.controller.ts#L47) |
| GET | `/admin/stats` | [admin.controller.ts](../apps/backend/src/api/routes/admin.controller.ts#L53) |
| GET | `/analytics/:integration` | [analytics.controller.ts](../apps/backend/src/api/routes/analytics.controller.ts#L16) |
| GET | `/analytics/post/:postId` | [analytics.controller.ts](../apps/backend/src/api/routes/analytics.controller.ts#L25) |
| GET | `/announcements` | [announcements.controller.ts](../apps/backend/src/api/routes/announcements.controller.ts#L21) |
| POST | `/announcements` | [announcements.controller.ts](../apps/backend/src/api/routes/announcements.controller.ts#L26) |
| DELETE | `/announcements/:id` | [announcements.controller.ts](../apps/backend/src/api/routes/announcements.controller.ts#L37) |
| GET | `/user/approved-apps` | [approved-apps.controller.ts](../apps/backend/src/api/routes/approved-apps.controller.ts#L12) |
| DELETE | `/user/approved-apps/:id` | [approved-apps.controller.ts](../apps/backend/src/api/routes/approved-apps.controller.ts#L17) |
| GET | `/auth/can-register` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L42) |
| GET | `/auth/attribution` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L50) |
| POST | `/auth/register` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L57) |
| POST | `/auth/login` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L131) |
| POST | `/auth/forgot` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L195) |
| POST | `/auth/forgot-return` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L209) |
| GET | `/auth/oauth-mobile-callback` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L217) |
| GET | `/auth/oauth/:provider` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L230) |
| POST | `/auth/activate` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L252) |
| POST | `/auth/resend-activation` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L287) |
| POST | `/auth/farcaster/signer` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L305) |
| GET | `/auth/farcaster/signer` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L317) |
| POST | `/auth/oauth/:provider/redirect` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L326) |
| POST | `/auth/oauth/:provider/exists` | [auth.controller.ts](../apps/backend/src/api/routes/auth.controller.ts#L347) |
| GET | `/autopost` | [autopost.controller.ts](../apps/backend/src/api/routes/autopost.controller.ts#L25) |
| POST | `/autopost` | [autopost.controller.ts](../apps/backend/src/api/routes/autopost.controller.ts#L30) |
| PUT | `/autopost/:id` | [autopost.controller.ts](../apps/backend/src/api/routes/autopost.controller.ts#L39) |
| DELETE | `/autopost/:id` | [autopost.controller.ts](../apps/backend/src/api/routes/autopost.controller.ts#L48) |
| POST | `/autopost/:id/active` | [autopost.controller.ts](../apps/backend/src/api/routes/autopost.controller.ts#L56) |
| POST | `/autopost/send` | [autopost.controller.ts](../apps/backend/src/api/routes/autopost.controller.ts#L65) |
| GET | `/billing/check/:id` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L56) |
| GET | `/billing/check-discount` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L67) |
| POST | `/billing/apply-discount` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L80) |
| POST | `/billing/finish-trial` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L86) |
| GET | `/billing/is-trial-finished` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L102) |
| POST | `/billing/embedded` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L110) |
| POST | `/billing/subscribe` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L132) |
| POST | `/billing/sync` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L154) |
| GET | `/billing/portal` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L175) |
| GET | `/billing/invoices` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L184) |
| GET | `/billing/renewal` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L190) |
| GET | `/billing` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L196) |
| POST | `/billing/cancel` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L201) |
| POST | `/billing/prorate` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L240) |
| GET | `/billing/charges` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L249) |
| GET | `/billing/granted-credits` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L261) |
| POST | `/billing/grant-credits` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L273) |
| POST | `/billing/refund-charges` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L291) |
| POST | `/billing/cancel-subscription` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L304) |
| GET | `/billing/coupon-info` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L316) |
| POST | `/billing/apply-coupon` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L328) |
| POST | `/billing/cancel-coupon` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L341) |
| GET | `/billing/chatbase-refund/preview` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L353) |
| POST | `/billing/chatbase-refund` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L359) |
| POST | `/billing/add-subscription` | [billing.controller.ts](../apps/backend/src/api/routes/billing.controller.ts#L379) |
| POST | `/clipping` | [clipping.controller.ts](../apps/backend/src/api/routes/clipping.controller.ts#L13) |
| GET | `/clipping` | [clipping.controller.ts](../apps/backend/src/api/routes/clipping.controller.ts#L21) |
| GET | `/clipping/:id` | [clipping.controller.ts](../apps/backend/src/api/routes/clipping.controller.ts#L29) |
| GET | `/clipping-widget/status` | [clipping.widget.controller.ts](../apps/backend/src/api/routes/clipping.widget.controller.ts#L13) |
| POST | `/copilot/chat` | [copilot.controller.ts](../apps/backend/src/api/routes/copilot.controller.ts#L48) |
| POST | `/copilot/agent` | [copilot.controller.ts](../apps/backend/src/api/routes/copilot.controller.ts#L70) |
| GET | `/copilot/credits` | [copilot.controller.ts](../apps/backend/src/api/routes/copilot.controller.ts#L116) |
| GET | `/copilot/:thread/list` | [copilot.controller.ts](../apps/backend/src/api/routes/copilot.controller.ts#L128) |
| GET | `/copilot/list` | [copilot.controller.ts](../apps/backend/src/api/routes/copilot.controller.ts#L147) |
| POST | `/enterprise/create-user` | [enterprise.controller.ts](../apps/backend/src/api/routes/enterprise.controller.ts#L34) |
| POST | `/enterprise/url` | [enterprise.controller.ts](../apps/backend/src/api/routes/enterprise.controller.ts#L63) |
| POST | `/enterprise/delete-channel` | [enterprise.controller.ts](../apps/backend/src/api/routes/enterprise.controller.ts#L118) |
| POST | `/integrations/provider/:id/connect` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L52) |
| GET | `/integrations/:identifier/internal-plugs` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L62) |
| GET | `/integrations/customers` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L67) |
| PUT | `/integrations/customers/:id` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L72) |
| PUT | `/integrations/:id/group` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L81) |
| PUT | `/integrations/:id/customer-name` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L94) |
| PUT | `/integrations/:id/custom-name` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L103) |
| GET | `/integrations/list` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L112) |
| POST | `/integrations/:id/settings` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L155) |
| POST | `/integrations/:id/nickname` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L167) |
| GET | `/integrations/:id` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L207) |
| GET | `/integrations/social/:integration` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L222) |
| POST | `/integrations/:id/time` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L293) |
| POST | `/integrations/mentions` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L302) |
| POST | `/integrations/function` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L360) |
| POST | `/integrations/disable` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L459) |
| POST | `/integrations/enable` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L467) |
| DELETE | `/integrations` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L480) |
| GET | `/integrations/plug/list` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L498) |
| GET | `/integrations/:id/plugs` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L503) |
| POST | `/integrations/:id/plugs` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L511) |
| PUT | `/integrations/plugs/:id/activate` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L520) |
| GET | `/integrations/telegram/updates` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L529) |
| POST | `/integrations/moltbook/register` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L534) |
| GET | `/integrations/moltbook/status` | [integrations.controller.ts](../apps/backend/src/api/routes/integrations.controller.ts#L549) |
| DELETE | `/media/:id` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L38) |
| POST | `/media/generate-video` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L43) |
| POST | `/media/generate-image` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L52) |
| POST | `/media/generate-image-with-prompt` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L71) |
| POST | `/media/upload-server` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L87) |
| POST | `/media/save-media` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L104) |
| POST | `/media/information` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L135) |
| POST | `/media/upload-simple` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L143) |
| POST | `/media/:endpoint` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L166) |
| GET | `/media/:id/status` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L194) |
| GET | `/media` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L202) |
| GET | `/media/video-options` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L211) |
| POST | `/media/video/function` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L216) |
| GET | `/media/generate-video/:type/allowed` | [media.controller.ts](../apps/backend/src/api/routes/media.controller.ts#L223) |
| POST | `/media-widget/upload` | [media.widget.controller.ts](../apps/backend/src/api/routes/media.widget.controller.ts#L24) |
| GET | `/media-widget/status` | [media.widget.controller.ts](../apps/backend/src/api/routes/media.widget.controller.ts#L46) |
| GET | `/monitor/queue/:name` | [monitor.controller.ts](../apps/backend/src/api/routes/monitor.controller.ts#L7) |
| GET | `/integrations` | [no.auth.integrations.controller.ts](../apps/backend/src/api/routes/no.auth.integrations.controller.ts#L43) |
| POST | `/integrations/social-connect/:integration` | [no.auth.integrations.controller.ts](../apps/backend/src/api/routes/no.auth.integrations.controller.ts#L48) |
| POST | `/integrations/public/provider/:id/connect` | [no.auth.integrations.controller.ts](../apps/backend/src/api/routes/no.auth.integrations.controller.ts#L375) |
| GET | `/integrations/public/connect/:token` | [no.auth.integrations.controller.ts](../apps/backend/src/api/routes/no.auth.integrations.controller.ts#L393) |
| POST | `/integrations/public/connect/:token` | [no.auth.integrations.controller.ts](../apps/backend/src/api/routes/no.auth.integrations.controller.ts#L401) |
| POST | `/integrations/extension-refresh` | [no.auth.integrations.controller.ts](../apps/backend/src/api/routes/no.auth.integrations.controller.ts#L431) |
| GET | `/notifications` | [notifications.controller.ts](../apps/backend/src/api/routes/notifications.controller.ts#L12) |
| GET | `/notifications/list` | [notifications.controller.ts](../apps/backend/src/api/routes/notifications.controller.ts#L23) |
| GET | `/user/oauth-app` | [oauth-app.controller.ts](../apps/backend/src/api/routes/oauth-app.controller.ts#L19) |
| POST | `/user/oauth-app` | [oauth-app.controller.ts](../apps/backend/src/api/routes/oauth-app.controller.ts#L25) |
| PUT | `/user/oauth-app` | [oauth-app.controller.ts](../apps/backend/src/api/routes/oauth-app.controller.ts#L34) |
| DELETE | `/user/oauth-app` | [oauth-app.controller.ts](../apps/backend/src/api/routes/oauth-app.controller.ts#L43) |
| POST | `/user/oauth-app/rotate-secret` | [oauth-app.controller.ts](../apps/backend/src/api/routes/oauth-app.controller.ts#L49) |
| POST | `/oauth/register` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L42) |
| GET | `/oauth/authorize` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L48) |
| POST | `/oauth/authorize/self-hosted` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L83) |
| POST | `/oauth/token` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L126) |
| GET | `/oauth/userinfo` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L170) |
| POST | `/oauth/userinfo` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L175) |
| GET | `/oauth/hubspot/callback` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L184) |
| POST | `/oauth/authorize` | [oauth.controller.ts](../apps/backend/src/api/routes/oauth.controller.ts#L206) |
| POST | `/payment/:provider` | [payment.controller.ts](../apps/backend/src/api/routes/payment.controller.ts#L17) |
| GET | `/posts/:id/statistics` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L47) |
| GET | `/posts/:id/missing` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L55) |
| GET | `/posts/:id/release-url` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L63) |
| PUT | `/posts/:id/release-id` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L71) |
| POST | `/posts/should-shortlink` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L80) |
| POST | `/posts/:id/comments` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L85) |
| PUT | `/posts/comments/:commentId/resolve` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L95) |
| GET | `/posts/tags` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L104) |
| POST | `/posts/tags` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L109) |
| PUT | `/posts/tags/:id` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L117) |
| DELETE | `/posts/tags/:id` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L126) |
| GET | `/posts` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L134) |
| GET | `/posts/find-slot` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L142) |
| GET | `/posts/find-slot/:id` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L147) |
| GET | `/posts/list` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L155) |
| GET | `/posts/old` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L163) |
| GET | `/posts/group/:group/debug-export` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L171) |
| GET | `/posts/group/:group` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L183) |
| GET | `/posts/:id` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L191) |
| POST | `/posts/valid` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L196) |
| POST | `/posts` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L204) |
| POST | `/posts/generator/draft` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L251) |
| POST | `/posts/generator` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L260) |
| DELETE | `/posts/:group` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L288) |
| PUT | `/posts/:id/date` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L296) |
| POST | `/posts/separate-posts` | [posts.controller.ts](../apps/backend/src/api/routes/posts.controller.ts#L308) |
| POST | `/public/agent` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L42) |
| GET | `/public/posts/:id` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L54) |
| GET | `/public/posts/:id/comments` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L76) |
| POST | `/public/posts/:id/comments` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L81) |
| POST | `/public/t` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L90) |
| POST | `/public/modify-subscription` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L118) |
| GET | `/public/stream` | [public.controller.ts](../apps/backend/src/api/routes/public.controller.ts#L153) |
| GET | `/` | [root.controller.ts](../apps/backend/src/api/routes/root.controller.ts#L4) |
| GET | `/sets` | [sets.controller.ts](../apps/backend/src/api/routes/sets.controller.ts#L24) |
| POST | `/sets` | [sets.controller.ts](../apps/backend/src/api/routes/sets.controller.ts#L29) |
| PUT | `/sets` | [sets.controller.ts](../apps/backend/src/api/routes/sets.controller.ts#L37) |
| DELETE | `/sets/:id` | [sets.controller.ts](../apps/backend/src/api/routes/sets.controller.ts#L45) |
| GET | `/settings/team` | [settings.controller.ts](../apps/backend/src/api/routes/settings.controller.ts#L28) |
| POST | `/settings/team` | [settings.controller.ts](../apps/backend/src/api/routes/settings.controller.ts#L37) |
| POST | `/settings/team/add` | [settings.controller.ts](../apps/backend/src/api/routes/settings.controller.ts#L50) |
| DELETE | `/settings/team/:id` | [settings.controller.ts](../apps/backend/src/api/routes/settings.controller.ts#L63) |
| GET | `/settings/shortlink` | [settings.controller.ts](../apps/backend/src/api/routes/settings.controller.ts#L75) |
| POST | `/settings/shortlink` | [settings.controller.ts](../apps/backend/src/api/routes/settings.controller.ts#L80) |
| GET | `/signatures` | [signature.controller.ts](../apps/backend/src/api/routes/signature.controller.ts#L13) |
| GET | `/signatures/default` | [signature.controller.ts](../apps/backend/src/api/routes/signature.controller.ts#L18) |
| POST | `/signatures` | [signature.controller.ts](../apps/backend/src/api/routes/signature.controller.ts#L23) |
| DELETE | `/signatures/:id` | [signature.controller.ts](../apps/backend/src/api/routes/signature.controller.ts#L31) |
| PUT | `/signatures/:id` | [signature.controller.ts](../apps/backend/src/api/routes/signature.controller.ts#L39) |
| POST | `/stripe` | [stripe.controller.ts](../apps/backend/src/api/routes/stripe.controller.ts#L15) |
| GET | `/third-party/list` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L29) |
| GET | `/third-party` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L34) |
| DELETE | `/third-party/:id` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L55) |
| POST | `/third-party/:id/submit` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L63) |
| POST | `/third-party/function/:id/:functionName` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L95) |
| POST | `/third-party/:id/import` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L125) |
| POST | `/third-party/:identifier` | [third-party.controller.ts](../apps/backend/src/api/routes/third-party.controller.ts#L171) |
| GET | `/user/chatbase-token` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L52) |
| GET | `/user/self` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L83) |
| GET | `/user/personal` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L127) |
| GET | `/user/impersonate` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L132) |
| POST | `/user/impersonate` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L144) |
| POST | `/user/switch` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L171) |
| POST | `/user/personal` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L216) |
| GET | `/user/email-notifications` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L224) |
| POST | `/user/email-notifications` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L229) |
| POST | `/user/timezone` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L237) |
| POST | `/user/api-key/rotate` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L245) |
| GET | `/user/subscription` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L251) |
| GET | `/user/subscription/tiers` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L261) |
| POST | `/user/join-org` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L267) |
| GET | `/user/organizations` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L291) |
| POST | `/user/change-org` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L303) |
| GET | `/user/delete-account-info` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L327) |
| POST | `/user/delete-account` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L332) |
| POST | `/user/logout` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L369) |
| POST | `/user/t` | [users.controller.ts](../apps/backend/src/api/routes/users.controller.ts#L414) |
| GET | `/webhooks` | [webhooks.controller.ts](../apps/backend/src/api/routes/webhooks.controller.ts#L27) |
| POST | `/webhooks` | [webhooks.controller.ts](../apps/backend/src/api/routes/webhooks.controller.ts#L32) |
| PUT | `/webhooks` | [webhooks.controller.ts](../apps/backend/src/api/routes/webhooks.controller.ts#L41) |
| DELETE | `/webhooks/:id` | [webhooks.controller.ts](../apps/backend/src/api/routes/webhooks.controller.ts#L49) |
| POST | `/webhooks/send` | [webhooks.controller.ts](../apps/backend/src/api/routes/webhooks.controller.ts#L57) |
| POST | `/public/v1/upload` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L82) |
| POST | `/public/v1/upload-from-url` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L105) |
| GET | `/public/v1/find-slot/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L126) |
| GET | `/public/v1/posts` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L135) |
| POST | `/public/v1/posts` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L148) |
| DELETE | `/public/v1/posts/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L235) |
| DELETE | `/public/v1/posts/group/:group` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L245) |
| GET | `/public/v1/is-connected` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L254) |
| GET | `/public/v1/media` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L260) |
| GET | `/public/v1/media/:id/status` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L284) |
| GET | `/public/v1/me` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L295) |
| GET | `/public/v1/groups` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L311) |
| GET | `/public/v1/integrations` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L322) |
| GET | `/public/v1/social/:integration` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L346) |
| POST | `/public/v1/integrations/connect` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L413) |
| GET | `/public/v1/users` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L435) |
| GET | `/public/v1/debug/posts/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L451) |
| GET | `/public/v1/debug/account` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L467) |
| GET | `/public/v1/debug/channels` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L480) |
| GET | `/public/v1/debug/activity` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L490) |
| POST | `/public/v1/credits/reset` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L510) |
| GET | `/public/v1/notifications` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L529) |
| POST | `/public/v1/generate-video` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L541) |
| POST | `/public/v1/video/function` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L550) |
| POST | `/public/v1/clipping` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L560) |
| GET | `/public/v1/clipping` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L569) |
| GET | `/public/v1/clipping/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L578) |
| DELETE | `/public/v1/integrations/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L584) |
| GET | `/public/v1/integration-settings/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L603) |
| GET | `/public/v1/posts/:id/missing` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L650) |
| PUT | `/public/v1/posts/:id/settings` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L659) |
| PUT | `/public/v1/posts/:id/attachments` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L674) |
| PUT | `/public/v1/posts/:id/status` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L689) |
| PUT | `/public/v1/posts/:id/release-id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L699) |
| GET | `/public/v1/analytics/:integration` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L715) |
| GET | `/public/v1/analytics/post/:postId` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L725) |
| POST | `/public/v1/integration-trigger/:id` | [public.integrations.controller.ts](../apps/backend/src/public-api/routes/v1/public.integrations.controller.ts#L735) |
| GET | `/health/status` | [health.controller.ts](../apps/orchestrator/src/health.controller.ts#L7) |

## Prisma models and enums

The PostgreSQL schema defines application data such as organizations, social accounts, posts and media. It also contains models used by the agent and AI features. Follow the source link for columns, relationships and constraints.

| Name | Kind | Source |
| --- | --- | --- |
| `Organization` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L11) |
| `Tags` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L55) |
| `TagsPosts` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L70) |
| `User` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L82) |
| `UsedCodes` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L132) |
| `UserOrganization` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L143) |
| `GitHub` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L159) |
| `Trending` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L174) |
| `TrendingLog` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L186) |
| `ItemUser` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L192) |
| `Star` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L203) |
| `Media` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L217) |
| `SocialMediaAgency` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L244) |
| `SocialMediaAgencyNiche` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L273) |
| `Credits` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L281) |
| `Clipping` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L294) |
| `ClippingClip` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L317) |
| `Subscription` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L338) |
| `Customer` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L357) |
| `Integration` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L370) |
| `Signatures` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L415) |
| `Comments` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L430) |
| `Post` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L460) |
| `Notifications` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L519) |
| `MessagesGroup` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L534) |
| `PayoutProblems` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L553) |
| `Orders` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L567) |
| `OrderItems` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L590) |
| `Messages` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L603) |
| `Plugs` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L620) |
| `ExisingPlugData` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L634) |
| `PopularPosts` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L644) |
| `IntegrationsWebhooks` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L654) |
| `Webhooks` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L666) |
| `AutoPost` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L681) |
| `Sets` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L702) |
| `ThirdParty` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L714) |
| `Errors` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L731) |
| `Mentions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L748) |
| `mastra_ai_spans` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L761) |
| `mastra_evals` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L827) |
| `mastra_messages` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L846) |
| `mastra_resources` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L860) |
| `mastra_scorers` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L870) |
| `mastra_threads` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L914) |
| `mastra_traces` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L928) |
| `mastra_workflow_snapshot` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L948) |
| `mastra_agent_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L962) |
| `mastra_agents` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L993) |
| `mastra_background_tasks` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1007) |
| `mastra_channel_config` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1038) |
| `mastra_channel_installations` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1045) |
| `mastra_dataset_items` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1062) |
| `mastra_dataset_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1093) |
| `mastra_datasets` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1104) |
| `mastra_experiment_results` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1130) |
| `mastra_experiments` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1162) |
| `mastra_favorites` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1200) |
| `mastra_knowledge_activity` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1211) |
| `mastra_knowledge_cursors` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1225) |
| `mastra_knowledge_mentions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1235) |
| `mastra_knowledge_nodes` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1244) |
| `mastra_knowledge_records` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1265) |
| `mastra_knowledge_semantic_outbox` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1286) |
| `mastra_mcp_client_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1309) |
| `mastra_mcp_clients` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1324) |
| `mastra_mcp_server_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1336) |
| `mastra_mcp_servers` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1359) |
| `mastra_notifications` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1372) |
| `mastra_observational_memory` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1421) |
| `mastra_prompt_block_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1465) |
| `mastra_prompt_blocks` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1482) |
| `mastra_schedule_triggers` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1494) |
| `mastra_schedules` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1509) |
| `mastra_scorer_definition_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1527) |
| `mastra_scorer_definitions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1547) |
| `mastra_skill_blobs` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1561) |
| `mastra_skill_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1570) |
| `mastra_skills` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1594) |
| `mastra_thread_state` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1607) |
| `mastra_tool_provider_connections` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1619) |
| `mastra_workflow_definitions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1635) |
| `mastra_workspace_versions` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1656) |
| `mastra_workspaces` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1678) |
| `OAuthApp` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1690) |
| `OAuthAuthorization` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1717) |
| `OAuthSelfHostedAuthorization` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1744) |
| `OrderStatus` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1766) |
| `From` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1773) |
| `State` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1778) |
| `SubscriptionTier` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1785) |
| `Period` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1792) |
| `Provider` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1797) |
| `Role` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1807) |
| `APPROVED_SUBMIT_FOR_ORDER` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1813) |
| `CreationMethod` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1819) |
| `ShortLinkPreference` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1828) |
| `AnnouncementColor` | Enum | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1834) |
| `Announcement` | Model | [schema.prisma](../libraries/nestjs-libraries/src/database/prisma/schema.prisma#L1840) |

## Environment variables

These names come from the checked-in environment template, including commented examples. See that template for defaults, dependencies between settings and provider-specific notes.

| Variable | Template location |
| --- | --- |
| `DATABASE_URL` | [.env.example](../.env.example#L4) |
| `REDIS_URL` | [.env.example](../.env.example#L5) |
| `JWT_SECRET` | [.env.example](../.env.example#L6) |
| `TEMPORAL_ADDRESS` | [.env.example](../.env.example#L7) |
| `TEMPORAL_NAMESPACE` | [.env.example](../.env.example#L8) |
| `TEMPORAL_TLS` | [.env.example](../.env.example#L9) |
| `TEMPORAL_API_KEY` | [.env.example](../.env.example#L10) |
| `MAIN_URL` | [.env.example](../.env.example#L13) |
| `FRONTEND_URL` | [.env.example](../.env.example#L14) |
| `NEXT_PUBLIC_BACKEND_URL` | [.env.example](../.env.example#L15) |
| `BACKEND_INTERNAL_URL` | [.env.example](../.env.example#L16) |
| `CLOUDFLARE_ACCOUNT_ID` | [.env.example](../.env.example#L21) |
| `CLOUDFLARE_ACCESS_KEY` | [.env.example](../.env.example#L22) |
| `CLOUDFLARE_SECRET_ACCESS_KEY` | [.env.example](../.env.example#L23) |
| `CLOUDFLARE_BUCKETNAME` | [.env.example](../.env.example#L24) |
| `CLOUDFLARE_BUCKET_URL` | [.env.example](../.env.example#L25) |
| `CLOUDFLARE_REGION` | [.env.example](../.env.example#L26) |
| `RUNPOD_API_KEY` | [.env.example](../.env.example#L31) |
| `RUNPOD_ENDPOINT_ID` | [.env.example](../.env.example#L32) |
| `RUNPOD_API_URL` | [.env.example](../.env.example#L36) |
| `RUNPOD_INGEST_ENDPOINT_ID` | [.env.example](../.env.example#L41) |
| `RUNPOD_CLIPPER_ENDPOINT_ID` | [.env.example](../.env.example#L42) |
| `DEEPGRAM_API_KEY` | [.env.example](../.env.example#L43) |
| `EMAIL_PROVIDER` | [.env.example](../.env.example#L50) |
| `EMAIL_FROM_ADDRESS` | [.env.example](../.env.example#L51) |
| `EMAIL_FROM_NAME` | [.env.example](../.env.example#L52) |
| `RESEND_API_KEY` | [.env.example](../.env.example#L54) |
| `EMAIL_HOST` | [.env.example](../.env.example#L57) |
| `EMAIL_PORT` | [.env.example](../.env.example#L58) |
| `EMAIL_SECURE` | [.env.example](../.env.example#L59) |
| `EMAIL_USER` | [.env.example](../.env.example#L60) |
| `EMAIL_PASS` | [.env.example](../.env.example#L61) |
| `SES_REGION` | [.env.example](../.env.example#L67) |
| `SES_ACCESS_KEY` | [.env.example](../.env.example#L68) |
| `SES_SECRET_ACCESS_KEY` | [.env.example](../.env.example#L69) |
| `ENCRYPTION_PROVIDER` | [.env.example](../.env.example#L76) |
| `ENCRYPTION_KEY` | [.env.example](../.env.example#L79) |
| `ENCRYPTION_KMS_REGION` | [.env.example](../.env.example#L85) |
| `ENCRYPTION_KMS_DATA_KEY` | [.env.example](../.env.example#L86) |
| `ENCRYPTION_KMS_ACCESS_KEY` | [.env.example](../.env.example#L87) |
| `ENCRYPTION_KMS_SECRET_ACCESS_KEY` | [.env.example](../.env.example#L88) |
| `ENCRYPTION_READ_ONLY` | [.env.example](../.env.example#L94) |
| `DISABLE_REGISTRATION` | [.env.example](../.env.example#L96) |
| `STORAGE_PROVIDER` | [.env.example](../.env.example#L99) |
| `UPLOAD_DIRECTORY` | [.env.example](../.env.example#L102) |
| `NEXT_PUBLIC_UPLOAD_STATIC_DIRECTORY` | [.env.example](../.env.example#L105) |
| `CANVA_APP_ORIGIN` | [.env.example](../.env.example#L109) |
| `APPLE_BUNDLE_ID` | [.env.example](../.env.example#L114) |
| `APPLE_SERVICE_ID` | [.env.example](../.env.example#L115) |
| `APPLE_TEAM_ID` | [.env.example](../.env.example#L116) |
| `APPLE_KEY_ID` | [.env.example](../.env.example#L117) |
| `APPLE_PRIVATE_KEY` | [.env.example](../.env.example#L118) |
| `X_URL` | [.env.example](../.env.example#L121) |
| `X_API_KEY` | [.env.example](../.env.example#L122) |
| `X_API_SECRET` | [.env.example](../.env.example#L123) |
| `LINKEDIN_CLIENT_ID` | [.env.example](../.env.example#L124) |
| `LINKEDIN_CLIENT_SECRET` | [.env.example](../.env.example#L125) |
| `REDDIT_CLIENT_ID` | [.env.example](../.env.example#L126) |
| `REDDIT_CLIENT_SECRET` | [.env.example](../.env.example#L127) |
| `GITHUB_CLIENT_ID` | [.env.example](../.env.example#L128) |
| `GITHUB_CLIENT_SECRET` | [.env.example](../.env.example#L129) |
| `APPLE_CLIENT_ID` | [.env.example](../.env.example#L131) |
| `NEYNAR_CLIENT_ID` | [.env.example](../.env.example#L136) |
| `NEYNAR_SECRET_KEY` | [.env.example](../.env.example#L137) |
| `NEYNAR_APP_FID` | [.env.example](../.env.example#L138) |
| `NEYNAR_APP_MNEMONIC` | [.env.example](../.env.example#L139) |
| `NEYNAR_SPONSOR_SIGNERS` | [.env.example](../.env.example#L140) |
| `BEEHIIVE_API_KEY` | [.env.example](../.env.example#L141) |
| `BEEHIIVE_PUBLICATION_ID` | [.env.example](../.env.example#L142) |
| `LISTMONK_DOMAIN` | [.env.example](../.env.example#L143) |
| `LISTMONK_USER` | [.env.example](../.env.example#L144) |
| `LISTMONK_API_KEY` | [.env.example](../.env.example#L145) |
| `LISTMONK_LIST_ID` | [.env.example](../.env.example#L146) |
| `THREADS_APP_ID` | [.env.example](../.env.example#L147) |
| `THREADS_APP_SECRET` | [.env.example](../.env.example#L148) |
| `FACEBOOK_APP_ID` | [.env.example](../.env.example#L149) |
| `FACEBOOK_APP_SECRET` | [.env.example](../.env.example#L150) |
| `FACEBOOK_DISABLE_INSIGHTS` | [.env.example](../.env.example#L152) |
| `INSTAGRAM_APP_ID` | [.env.example](../.env.example#L153) |
| `INSTAGRAM_APP_SECRET` | [.env.example](../.env.example#L154) |
| `YOUTUBE_CLIENT_ID` | [.env.example](../.env.example#L155) |
| `YOUTUBE_CLIENT_SECRET` | [.env.example](../.env.example#L156) |
| `GOOGLE_GMB_CLIENT_ID` | [.env.example](../.env.example#L157) |
| `GOOGLE_GMB_CLIENT_SECRET` | [.env.example](../.env.example#L158) |
| `TIKTOK_CLIENT_ID` | [.env.example](../.env.example#L159) |
| `TIKTOK_CLIENT_SECRET` | [.env.example](../.env.example#L160) |
| `TIKTOK_BUSINESS_CLIENT_ID` | [.env.example](../.env.example#L161) |
| `TIKTOK_BUSINESS_CLIENT_SECRET` | [.env.example](../.env.example#L162) |
| `PINTEREST_CLIENT_ID` | [.env.example](../.env.example#L163) |
| `PINTEREST_CLIENT_SECRET` | [.env.example](../.env.example#L164) |
| `DRIBBBLE_CLIENT_ID` | [.env.example](../.env.example#L165) |
| `DRIBBBLE_CLIENT_SECRET` | [.env.example](../.env.example#L166) |
| `TUMBLR_CLIENT_ID` | [.env.example](../.env.example#L167) |
| `TUMBLR_CLIENT_SECRET` | [.env.example](../.env.example#L168) |
| `DISCORD_CLIENT_ID` | [.env.example](../.env.example#L169) |
| `DISCORD_CLIENT_SECRET` | [.env.example](../.env.example#L170) |
| `DISCORD_BOT_TOKEN_ID` | [.env.example](../.env.example#L171) |
| `SLACK_ID` | [.env.example](../.env.example#L172) |
| `SLACK_SECRET` | [.env.example](../.env.example#L173) |
| `SLACK_SIGNING_SECRET` | [.env.example](../.env.example#L174) |
| `MASTODON_URL` | [.env.example](../.env.example#L175) |
| `MASTODON_CLIENT_ID` | [.env.example](../.env.example#L176) |
| `MASTODON_CLIENT_SECRET` | [.env.example](../.env.example#L177) |
| `EXTENSION_ID` | [.env.example](../.env.example#L180) |
| `OPENAI_API_KEY` | [.env.example](../.env.example#L183) |
| `OPENAI_OAUTH_CLIENT_ID` | [.env.example](../.env.example#L186) |
| `HUBSPOT_OAUTH_CLIENT_ID` | [.env.example](../.env.example#L191) |
| `HUBSPOT_APP_CLIENT_ID` | [.env.example](../.env.example#L196) |
| `HUBSPOT_APP_CLIENT_SECRET` | [.env.example](../.env.example#L197) |
| `DCR_VERIFIED_DOMAINS` | [.env.example](../.env.example#L206) |
| `MCP_SELF_HOSTED_RELAY` | [.env.example](../.env.example#L211) |
| `EVOLINK_API_KEY` | [.env.example](../.env.example#L212) |
| `NEXT_PUBLIC_DISCORD_SUPPORT` | [.env.example](../.env.example#L213) |
| `NEXT_PUBLIC_POLOTNO` | [.env.example](../.env.example#L214) |
| `NOT_SECURED` | [.env.example](../.env.example#L216) |
| `API_LIMIT` | [.env.example](../.env.example#L217) |
| `DISABLE_SSRF_PROTECTION` | [.env.example](../.env.example#L224) |
| `FEE_AMOUNT` | [.env.example](../.env.example#L227) |
| `STRIPE_PUBLISHABLE_KEY` | [.env.example](../.env.example#L228) |
| `STRIPE_SECRET_KEY` | [.env.example](../.env.example#L229) |
| `STRIPE_SIGNING_KEY` | [.env.example](../.env.example#L230) |
| `STRIPE_SIGNING_KEY_CONNECT` | [.env.example](../.env.example#L231) |
| `REVENUECAT_SECRET_KEY` | [.env.example](../.env.example#L234) |
| `REVENUECAT_WEBHOOK_SECRET` | [.env.example](../.env.example#L235) |
| `IN_APP_PURCHASE_REJECT_SANDBOX` | [.env.example](../.env.example#L236) |
| `LEADJOURNEY_POSTBACK_URL` | [.env.example](../.env.example#L244) |
| `LEADJOURNEY_POSTBACK_SECRET` | [.env.example](../.env.example#L245) |
| `NX_ADD_PLUGINS` | [.env.example](../.env.example#L248) |
| `IS_GENERAL` | [.env.example](../.env.example#L249) |
| `NEXT_PUBLIC_POSTIZ_OAUTH_DISPLAY_NAME` | [.env.example](../.env.example#L250) |
| `NEXT_PUBLIC_POSTIZ_OAUTH_LOGO_URL` | [.env.example](../.env.example#L251) |
| `POSTIZ_GENERIC_OAUTH` | [.env.example](../.env.example#L252) |
| `POSTIZ_OAUTH_URL` | [.env.example](../.env.example#L253) |
| `POSTIZ_OAUTH_AUTH_URL` | [.env.example](../.env.example#L254) |
| `POSTIZ_OAUTH_TOKEN_URL` | [.env.example](../.env.example#L255) |
| `POSTIZ_OAUTH_USERINFO_URL` | [.env.example](../.env.example#L256) |
| `POSTIZ_OAUTH_CLIENT_ID` | [.env.example](../.env.example#L257) |
| `POSTIZ_OAUTH_CLIENT_SECRET` | [.env.example](../.env.example#L258) |
| `POSTIZ_OAUTH_SCOPE` | [.env.example](../.env.example#L259) |
| `DUB_TOKEN` | [.env.example](../.env.example#L262) |
| `DUB_API_ENDPOINT` | [.env.example](../.env.example#L263) |
| `DUB_SHORT_LINK_DOMAIN` | [.env.example](../.env.example#L264) |
| `SHORT_IO_SECRET_KEY` | [.env.example](../.env.example#L266) |
| `KUTT_API_KEY` | [.env.example](../.env.example#L268) |
| `KUTT_API_ENDPOINT` | [.env.example](../.env.example#L269) |
| `KUTT_SHORT_LINK_DOMAIN` | [.env.example](../.env.example#L270) |
| `LINK_DRIP_API_KEY` | [.env.example](../.env.example#L272) |
| `LINK_DRIP_API_ENDPOINT` | [.env.example](../.env.example#L273) |
| `LINK_DRIP_SHORT_LINK_DOMAIN` | [.env.example](../.env.example#L274) |
| `RECAPTCHA_SITE_KEY` | [.env.example](../.env.example#L277) |
| `RECAPTCHA_SECRET_KEY` | [.env.example](../.env.example#L278) |
| `HIDDEN_PROVIDERS` | [.env.example](../.env.example#L281) |
| `MIGRATE_PROVIDERS` | [.env.example](../.env.example#L282) |
