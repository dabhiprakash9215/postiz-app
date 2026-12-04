import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from '@/lib/api';

export interface AdminUser {
  id: string;
  email: string;
  name?: string | null;
  lastName?: string | null;
  role?: string;
  admin?: boolean;
  orgId?: string;
}

export interface LoginPayload {
  email: string;
  password: string;
}

export function useAdminAuth() {
  const queryClient = useQueryClient();

  const userQuery = useQuery<AdminUser | null>({
    queryKey: ['admin', 'self'],
    queryFn: async () => {
      try {
        const res = await api.get<AdminUser>('/user/self');
        return res.data;
      } catch {
        return null;
      }
    },
    retry: false,
  });

  const loginMutation = useMutation({
    mutationFn: async (payload: LoginPayload) => {
      const res = await api.post('/auth/login', {
        ...payload,
        provider: 'LOCAL',
      });
      return res.data;
    },
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['admin', 'self'] });
    },
  });

  const logoutMutation = useMutation({
    mutationFn: async () => {
      await api.post('/user/logout');
    },
    onSuccess: () => {
      queryClient.setQueryData(['admin', 'self'], null);
      queryClient.clear();
    },
  });

  const user = userQuery.data ?? null;

  return {
    user,
    isLoading: userQuery.isLoading,
    isAuthenticated: !!user,
    isSuperAdmin: Boolean(user?.admin),
    login: loginMutation.mutateAsync,
    isLoggingIn: loginMutation.isPending,
    logout: logoutMutation.mutateAsync,
    isLoggingOut: logoutMutation.isPending,
  };
}
