import { useEffect } from 'react';
import { useQuery } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { api } from '@/lib/api';
import { queryClient } from '@/lib/queryClient';
import { resetBillingView } from '@/state/billingSlice';
import { store } from '@/state/store';
import { closeNavigation } from '@/state/uiSlice';

export interface AdminUser {
  id: string;
  email: string;
  name: string | null;
  superAdmin: boolean;
}

const sessionKey = ['console', 'session'] as const;

async function clearSession() {
  store.dispatch(resetBillingView());
  store.dispatch(closeNavigation());
  await queryClient.cancelQueries();
  queryClient.setQueryData(sessionKey, null);
  queryClient.removeQueries({ queryKey: ['console'], predicate: ({ queryKey }) => queryKey[1] !== 'session' });
}

export async function signIn(email: string, password: string) {
  const { data } = await api.post<AdminUser | { challenge: string }>('/console/session', { email, password });
  if ('challenge' in data) return data.challenge;
  await clearSession();
  queryClient.setQueryData(sessionKey, data);
}

export async function verifySignIn(challenge: string, code: string) {
  const { data } = await api.post<AdminUser>('/console/session/verify', { challenge, code });
  await clearSession();
  queryClient.setQueryData(sessionKey, data);
}

export async function signOut() {
  await api.delete('/console/session');
  await clearSession();
}

export function useAdminAuth() {
  const session = useQuery({
    queryKey: sessionKey,
    queryFn: async ({ signal }) => {
      try {
        const { data } = await api.get<AdminUser>('/console/session', { signal });
        return data;
      } catch (error) {
        if (isAxiosError(error) && [401, 403].includes(error.response?.status ?? 0)) return null;
        throw error;
      }
    },
    retry: false,
    staleTime: 0,
    refetchOnWindowFocus: true,
  });

  useEffect(() => {
    const expired = () => void clearSession();
    window.addEventListener('admin-session-expired', expired);
    return () => window.removeEventListener('admin-session-expired', expired);
  }, []);

  return { user: session.data ?? null, isLoading: session.isLoading, error: session.error, refresh: session.refetch };
}
