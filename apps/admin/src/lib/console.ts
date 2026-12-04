import { useQuery } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { api } from '@/lib/api';

export interface ConsoleSettings {
  appName: string;
  refreshIntervalSec: number;
  supportEmail: string | null;
  autoRetry: boolean;
  tokenAlerts: boolean;
  strictOrigin: boolean;
  revision: number;
}

export interface Page<T> {
  items: T[];
  page: number;
  pages: number;
  providers?: string[];
}

export function useConsoleQuery<T>(
  endpoint: string,
  params?: Record<string, string | number>,
  refetchInterval?: number,
) {
  return useQuery({
    queryKey: ['console', endpoint, params],
    queryFn: async ({ signal }) => (await api.get<T>('/console/' + endpoint, { params, signal })).data,
    refetchInterval,
    retry: (attempt, error) => attempt < 1 && (!isAxiosError(error) || (error.response?.status ?? 500) >= 500),
  });
}

export function useConsoleSettings() {
  return useConsoleQuery<{ settings: ConsoleSettings; meta: Record<string, string> }>('settings');
}

export function formatDate(value: string | null) {
  return value ? new Date(value).toLocaleString() : '—';
}
