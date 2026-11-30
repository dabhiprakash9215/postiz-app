import { Routes, Route, Navigate } from 'react-router-dom';
import { VariableContextComponent } from '@gitroom/react/helpers/variable.context';
import LayoutContext from '@gitroom/frontend/components/layout/layout.context';
import { env } from './env';
import { useAuthGuard } from './hooks/useAuth';
import { lazy, Suspense } from 'react';

// Layouts
import AuthLayout from './layouts/AuthLayout';
import DashboardLayout from './layouts/DashboardLayout';

// Auth pages - eagerly loaded
import LoginPage from './pages/auth/LoginPage';
import RegisterPage from './pages/auth/RegisterPage';
import ForgotPage from './pages/auth/ForgotPage';
import ForgotReturnPage from './pages/auth/ForgotReturnPage';
import ActivatePage from './pages/auth/ActivatePage';
import ActivateCodePage from './pages/auth/ActivateCodePage';
import LoginRequiredPage from './pages/auth/LoginRequiredPage';

// Dashboard pages - lazy loaded
const LaunchesPage = lazy(() => import('./pages/dashboard/LaunchesPage'));
const AnalyticsPage = lazy(() => import('./pages/dashboard/AnalyticsPage'));
const MediaPage = lazy(() => import('./pages/dashboard/MediaPage'));
const SettingsPage = lazy(() => import('./pages/dashboard/SettingsPage'));
const BillingPage = lazy(() => import('./pages/dashboard/BillingPage'));
const BillingLifetimePage = lazy(() => import('./pages/dashboard/BillingLifetimePage'));
const AgentsPage = lazy(() => import('./pages/dashboard/AgentsPage'));
const AgentDetailPage = lazy(() => import('./pages/dashboard/AgentDetailPage'));
const PlugsPage = lazy(() => import('./pages/dashboard/PlugsPage'));
const ThirdPartyPage = lazy(() => import('./pages/dashboard/ThirdPartyPage'));
const AdminErrorsPage = lazy(() => import('./pages/dashboard/AdminErrorsPage'));
const AdminStatsPage = lazy(() => import('./pages/dashboard/AdminStatsPage'));
const ErrorPage = lazy(() => import('./pages/dashboard/ErrorPage'));
const InboxPage = lazy(() => import('./pages/dashboard/InboxPage'));
const GoogleWorkspacePage = lazy(() => import('./pages/dashboard/GoogleWorkspacePage'));

// Standalone pages
const PreviewPage = lazy(() => import('./pages/preview/PreviewPage'));
const OAuthPage = lazy(() => import('./pages/oauth/OAuthPage'));
const IntegrationSocialPage = lazy(() => import('./pages/integrations/IntegrationSocialPage'));
const IntegrationConnectPage = lazy(() => import('./pages/integrations/IntegrationConnectPage'));
const GmailCallbackPage = lazy(() => import('./pages/integrations/GmailCallbackPage'));
const GoogleWorkspaceCallbackPage = lazy(() => import('./pages/integrations/GoogleWorkspaceCallbackPage'));

function AppRoutes() {
  const { status, isAuthenticated, isPublic } = useAuthGuard();

  if (status === 'loading') {
    return (
      <div className="flex items-center justify-center min-h-screen bg-newBgColor">
        <div className="w-8 h-8 border-4 border-[#FF5B1F] border-t-transparent rounded-full animate-spin" />
      </div>
    );
  }

  if (!isPublic && !isAuthenticated) {
    return null;
  }

  return (
    <Suspense
      fallback={
        <div className="flex items-center justify-center min-h-screen">
          <div className="w-8 h-8 border-4 border-[#FF5B1F] border-t-transparent rounded-full animate-spin" />
        </div>
      }
    >
      <Routes>
        {/* Auth routes */}
        <Route element={<AuthLayout />}>
          <Route path="/auth" element={<RegisterPage />} />
          <Route path="/auth/login" element={<LoginPage />} />
          <Route path="/auth/register" element={<RegisterPage />} />
          <Route path="/auth/forgot" element={<ForgotPage />} />
          <Route path="/auth/forgot/:token" element={<ForgotReturnPage />} />
          <Route path="/auth/activate" element={<ActivatePage />} />
          <Route path="/auth/activate/:code" element={<ActivateCodePage />} />
          <Route path="/auth/login-required" element={<LoginRequiredPage />} />
        </Route>

        {/* Dashboard routes */}
        <Route element={<DashboardLayout />}>
          <Route path="/launches" element={<LaunchesPage />} />
          <Route path="/analytics" element={<AnalyticsPage />} />
          <Route path="/media" element={<MediaPage />} />
          <Route path="/settings" element={<SettingsPage />} />
          <Route path="/billing" element={<BillingPage />} />
          <Route path="/billing/lifetime" element={<BillingLifetimePage />} />
          <Route path="/agents" element={<AgentsPage />} />
          <Route path="/agents/:id" element={<AgentDetailPage />} />
          <Route path="/plugs" element={<PlugsPage />} />
          <Route path="/third-party" element={<ThirdPartyPage />} />
          <Route path="/admin/errors" element={<AdminErrorsPage />} />
          <Route path="/admin/stats" element={<AdminStatsPage />} />
          <Route path="/inbox" element={<InboxPage />} />
          <Route path="/google-workspace" element={<GoogleWorkspacePage />} />
          <Route path="/err" element={<ErrorPage />} />
        </Route>

        {/* Standalone routes */}
        <Route path="/p/:id" element={<PreviewPage />} />
        <Route path="/oauth/authorize" element={<OAuthPage />} />
        <Route path="/integrations/social/:provider" element={<IntegrationSocialPage />} />
        <Route path="/integrations/connect/:token" element={<IntegrationConnectPage />} />
        <Route path="/integrations/gmail/callback" element={<GmailCallbackPage />} />
        <Route path="/integrations/google/callback" element={<GoogleWorkspaceCallbackPage />} />

        {/* Redirects */}
        <Route path="/" element={<Navigate to="/launches" replace />} />
        <Route path="*" element={<Navigate to="/launches" replace />} />
      </Routes>
    </Suspense>
  );
}

export default function App() {
  return (
    <VariableContextComponent
      storageProvider={env.STORAGE_PROVIDER as 'local' | 'cloudflare'}
      environment={env.NODE_ENV}
      backendUrl={env.BACKEND_URL}
      plontoKey={env.POLOTNO_KEY}
      stripeClient={env.STRIPE_PUBLISHABLE_KEY}
      isChatBase={!!env.CHATBASE_TOKEN}
      copilotEnabled={false}
      billingEnabled={!!env.STRIPE_PUBLISHABLE_KEY}
      discordUrl={env.DISCORD_URL}
      frontEndUrl={env.FRONTEND_URL}
      isGeneral={env.IS_GENERAL}
      genericOauth={!!env.GENERIC_OAUTH}
      oauthLogoUrl={env.OAUTH_LOGO_URL}
      oauthDisplayName={env.OAUTH_DISPLAY_NAME}
      uploadDirectory={env.UPLOAD_DIRECTORY}
      cloudflareUrl={env.CLOUDFLARE_URL}
      mainUrl={env.MAIN_URL}
      mcpUrl={env.MCP_URL}
      dub={false}
      facebookPixel={env.FACEBOOK_PIXEL}
      telegramBotName={env.TELEGRAM_BOT_NAME}
      neynarClientId={env.NEYNAR_CLIENT_ID}
      appleClientId={env.APPLE_CLIENT_ID}
      isSecured={!env.NOT_SECURED}
      disableImageCompression={false}
      disableXAnalytics={false}
      sentryDsn={env.SENTRY_DSN}
      extensionId={env.EXTENSION_ID}
      googleAdsId={env.GTM_ID}
      googleAdsTrialTracking=""
      language="en"
      recaptchaSiteKey={env.RECAPTCHA_SITE_KEY}
      mediaProcessing={false}
    >
      <LayoutContext>
        <AppRoutes />
      </LayoutContext>
    </VariableContextComponent>
  );
}
