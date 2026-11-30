/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_BACKEND_URL: string;
  readonly VITE_FRONTEND_URL: string;
  readonly VITE_STORAGE_PROVIDER: string;
  readonly VITE_NOT_SECURED: string;
  readonly VITE_IS_GENERAL: string;
  readonly VITE_STRIPE_PUBLISHABLE_KEY: string;
  readonly VITE_POLOTNO: string;
  readonly VITE_DISCORD_SUPPORT: string;
  readonly VITE_UPLOAD_STATIC_DIRECTORY: string;
  readonly VITE_CLOUDFLARE_BUCKET_URL: string;
  readonly VITE_FACEBOOK_PIXEL: string;
  readonly VITE_CHATBASE_TOKEN: string;
  readonly VITE_GENERIC_OAUTH: string;
  readonly VITE_OAUTH_LOGO_URL: string;
  readonly VITE_OAUTH_DISPLAY_NAME: string;
  readonly VITE_TELEGRAM_BOT_NAME: string;
  readonly VITE_NEYNAR_CLIENT_ID: string;
  readonly VITE_APPLE_CLIENT_ID: string;
  readonly VITE_EXTENSION_ID: string;
  readonly VITE_GTM_ID: string;
  readonly VITE_SENTRY_DSN: string;
  readonly VITE_RECAPTCHA_SITE_KEY: string;
  readonly VITE_MAIN_URL: string;
  readonly VITE_MCP_URL: string;
  readonly VITE_DISABLE_REGISTRATION: string;
}

interface ImportMeta {
  readonly env: ImportMetaEnv;
}

declare namespace NodeJS {
  interface ProcessEnv {
    [key: string]: string | undefined;
  }
}
