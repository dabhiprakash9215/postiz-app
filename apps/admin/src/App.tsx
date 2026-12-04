import { lazy, Suspense } from 'react';
import { QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter, Navigate, NavLink, Outlet, Route, Routes } from 'react-router-dom';
import { Toaster } from 'sonner';
import { buttonClass, primaryButtonClass } from '@/components/ConsoleData';
import AdminLayout from '@/layouts/AdminLayout';
import { queryClient } from '@/lib/queryClient';
import LoginPage from '@/pages/LoginPage';
import { useAdminAuth } from '@/hooks/useAdminAuth';

const BillingPage = lazy(() => import('@/pages/BillingPage'));
const ChannelsPage = lazy(() => import('@/pages/ChannelsPage'));
const CronPage = lazy(() => import('@/pages/CronPage'));
const DashboardPage = lazy(() => import('@/pages/DashboardPage'));
const ErrorsPage = lazy(() => import('@/pages/ErrorsPage'));
const QueuesPage = lazy(() => import('@/pages/QueuesPage'));
const SettingsPage = lazy(() => import('@/pages/SettingsPage'));
const StripeBillingPage = lazy(() => import('@/pages/StripeBillingPage'));
const UsersPage = lazy(() => import('@/pages/UsersPage'));

function ProtectedAdmin() {
  const { user, isLoading, error, refresh } = useAdminAuth();

  if (isLoading) return <p role="status" className="p-8 text-muted">Checking your session…</p>;
  if (error) {
    return (
      <div className="space-y-3 p-8">
        <p role="alert">The admin service is unavailable.</p>
        <button className="font-semibold text-brand" onClick={() => void refresh()}>Try again</button>
      </div>
    );
  }
  return user ? <AdminLayout user={user} /> : <Navigate to="/login" replace />;
}

function SuperAdminOnly() {
  const { user } = useAdminAuth();
  return user?.superAdmin ? <Outlet /> : <Navigate to="/" replace />;
}

function BillingLayout() {
  return <div className="space-y-5">
    <nav aria-label="Billing sections" className="flex flex-wrap gap-2">
      <NavLink end to="/billing" className={({ isActive }) => isActive ? primaryButtonClass : buttonClass}>Subscriptions & Stripe</NavLink>
      <NavLink to="/billing/razorpay" className={({ isActive }) => isActive ? primaryButtonClass : buttonClass}>Razorpay payments</NavLink>
    </nav>
    <Outlet />
  </div>;
}

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <BrowserRouter>
        <Toaster position="top-right" richColors />
        <Suspense fallback={<p role="status" className="p-8 text-muted">Opening admin page…</p>}>
          <Routes>
            <Route path="/login" element={<LoginPage />} />
            <Route element={<ProtectedAdmin />}>
              <Route path="/" element={<DashboardPage />} />
              <Route path="/errors" element={<ErrorsPage />} />
              <Route path="/queues" element={<QueuesPage />} />
              <Route element={<SuperAdminOnly />}>
                <Route path="/cron" element={<CronPage />} />
                <Route path="/users" element={<UsersPage />} />
                <Route path="/channels" element={<ChannelsPage />} />
                <Route path="/billing" element={<BillingLayout />}>
                  <Route index element={<StripeBillingPage />} />
                  <Route path="razorpay" element={<BillingPage />} />
                </Route>
                <Route path="/settings" element={<SettingsPage />} />
              </Route>
            </Route>
            <Route path="*" element={<Navigate to="/" replace />} />
          </Routes>
        </Suspense>
      </BrowserRouter>
    </QueryClientProvider>
  );
}
