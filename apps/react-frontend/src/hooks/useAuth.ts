import Cookies from 'js-cookie';
import { useNavigate, useLocation } from 'react-router-dom';
import { useEffect, useState } from 'react';
import { env } from '../env';

const PUBLIC_PREFIXES = [
  '/auth',
  '/p/',
  '/provider/',
  '/oauth/authorize',
  '/integrations/social/',
  '/integrations/connect/',
];

const PUBLIC_EXACT_PATHS = [
  '/',
  '/home',
  '/about',
  '/privacy',
  '/privacy-policy',
  '/terms',
  '/terms-of-service',
  '/data-deletion',
];

export type AuthStatus = 'loading' | 'authenticated' | 'unauthenticated';

export function useAuthGuard() {
  const navigate = useNavigate();
  const location = useLocation();
  const [status, setStatus] = useState<AuthStatus>('loading');
  const isPublic =
    PUBLIC_EXACT_PATHS.includes(location.pathname) ||
    PUBLIC_PREFIXES.some((p) => location.pathname.startsWith(p));

  useEffect(() => {
    let cancelled = false;

    const checkSession = async () => {
      try {
        const res = await fetch(`${env.BACKEND_URL}/user/self`, {
          credentials: 'include',
          headers: {
            Accept: 'application/json',
          },
          cache: 'no-store',
        });

        if (cancelled) return;

        if (res.ok) {
          setStatus('authenticated');
          if (location.pathname.startsWith('/auth') || location.pathname === '/') {
            navigate('/launches', { replace: true });
          }
        } else {
          setStatus('unauthenticated');
          if (!isPublic) {
            navigate('/auth/login', { replace: true });
          }
        }
      } catch {
        if (cancelled) return;
        setStatus('unauthenticated');
        if (!isPublic) {
          navigate('/auth/login', { replace: true });
        }
      }
    };

    checkSession();

    return () => {
      cancelled = true;
    };
  }, [isPublic, location.pathname, navigate]);

  return {
    status,
    isAuthenticated: status === 'authenticated',
    isPublic,
  };
}

export function getAuthToken(): string | undefined {
  return Cookies.get('auth');
}

export function getOrgId(): string | undefined {
  return Cookies.get('showorg');
}
