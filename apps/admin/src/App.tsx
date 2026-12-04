import { QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { Toaster } from 'sonner';
import AdminLayout from '@/layouts/AdminLayout';
import { queryClient } from '@/lib/queryClient';
import BillingPage from '@/pages/BillingPage';
import ChannelsPage from '@/pages/ChannelsPage';
import DashboardPage from '@/pages/DashboardPage';
import ErrorsPage from '@/pages/ErrorsPage';
import LoginPage from '@/pages/LoginPage';
import QueuesPage from '@/pages/QueuesPage';
import SettingsPage from '@/pages/SettingsPage';
import UsersPage from '@/pages/UsersPage';

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <BrowserRouter>
        <Toaster position="top-right" richColors />
        <Routes>
          <Route path="/login" element={<LoginPage />} />
          <Route element={<AdminLayout />}>
            <Route path="/" element={<DashboardPage />} />
            <Route path="/users" element={<UsersPage />} />
            <Route path="/channels" element={<ChannelsPage />} />
            <Route path="/billing" element={<BillingPage />} />
            <Route path="/errors" element={<ErrorsPage />} />
            <Route path="/queues" element={<QueuesPage />} />
            <Route path="/settings" element={<SettingsPage />} />
          </Route>
          <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
      </BrowserRouter>
    </QueryClientProvider>
  );
}
