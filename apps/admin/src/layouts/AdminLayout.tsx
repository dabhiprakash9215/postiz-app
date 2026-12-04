import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import {
  Activity,
  AlertTriangle,
  CalendarClock,
  CreditCard,
  ExternalLink,
  LayoutDashboard,
  LogOut,
  Menu,
  Moon,
  Search,
  Settings,
  Share2,
  Sun,
  Users,
  X,
} from 'lucide-react';
import { toast } from 'sonner';
import { buttonClass, fieldClass } from '@/components/ConsoleData';
import { Logo } from '@/components/Logo';
import { StatusBadge } from '@/components/StatusBadge';
import { signOut, type AdminUser } from '@/hooks/useAdminAuth';
import { getApiErrorMessage } from '@/lib/api';
import { useConsoleSettings } from '@/lib/console';
import { cn } from '@/lib/utils';
import { useAppDispatch, useAppSelector } from '@/state/hooks';
import { closeNavigation, toggleNavigation, toggleTheme } from '@/state/uiSlice';

const NAV_GROUPS = [
  {
    title: 'Telemetry',
    items: [
      { label: 'Overview', to: '/', icon: LayoutDashboard, superOnly: false },
      { label: 'Error Logs', to: '/errors', icon: AlertTriangle, superOnly: false },
      { label: 'Queue Monitor', to: '/queues', icon: Activity, superOnly: false },
    ],
  },
  {
    title: 'Management',
    items: [
      { label: 'Users & Workspaces', to: '/users', icon: Users, superOnly: true },
      { label: 'Connected Channels', to: '/channels', icon: Share2, superOnly: true },
      { label: 'Billing & Revenue', to: '/billing', icon: CreditCard, superOnly: true },
    ],
  },
  {
    title: 'System',
    items: [
      { label: 'Cron Management', to: '/cron', icon: CalendarClock, superOnly: true },
      { label: 'Console Settings', to: '/settings', icon: Settings, superOnly: true },
    ],
  },
];

function getInitials(name?: string | null, email?: string | null) {
  const source = (name || email || 'AD').trim();
  const parts = source.split(/[\s@._-]+/).filter(Boolean);
  if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase();
  return source.slice(0, 2).toUpperCase();
}

export default function AdminLayout({ user }: { user: AdminUser }) {
  const dispatch = useAppDispatch();
  const dark = useAppSelector((state) => state.ui.theme === 'dark');
  const menuOpen = useAppSelector((state) => state.ui.navigationOpen);
  const [search, setSearch] = useState('');
  const [signingOut, setSigningOut] = useState(false);
  const settings = useConsoleSettings();
  const navigate = useNavigate();
  const { pathname } = useLocation();

  useEffect(() => {
    document.documentElement.classList.toggle('dark', dark);
  }, [dark]);

  useEffect(() => {
    dispatch(closeNavigation());
  }, [dispatch, pathname]);

  async function logout() {
    setSigningOut(true);
    try {
      await signOut();
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Could not sign out'));
      setSigningOut(false);
    }
  }

  const appName = settings.data?.settings.appName;
  const initials = getInitials(user.name, user.email);

  return (
    <div className="min-h-screen bg-canvas text-ink lg:flex">
      {/* Sidebar */}
      <aside
        id="admin-navigation"
        className={cn(
          'border-line bg-surface lg:block lg:w-[272px] lg:shrink-0 lg:border-r',
          menuOpen ? 'fixed inset-y-0 left-0 z-50 w-72 border-r shadow-2xl lg:static lg:shadow-none' : 'hidden'
        )}
      >
        <div className="flex h-full flex-col justify-between px-4 py-5 lg:sticky lg:top-0 lg:h-screen lg:overflow-y-auto">
          <div className="space-y-7">
            <div className="flex items-center justify-between px-2">
              <Link to="/" className="min-w-0" onClick={() => dispatch(closeNavigation())}>
                {appName && appName !== 'Socialite Admin' ? (
                  <div className="flex items-center gap-2.5">
                    <Logo collapsed />
                    <span className="truncate text-[17px] font-extrabold tracking-tight text-ink">
                      {appName}
                    </span>
                  </div>
                ) : (
                  <Logo />
                )}
              </Link>
              <button
                type="button"
                onClick={() => dispatch(closeNavigation())}
                aria-label="Close navigation"
                className="rounded-lg p-1.5 text-muted hover:bg-canvas lg:hidden"
              >
                <X size={18} />
              </button>
            </div>

            <nav aria-label="Admin navigation" className="space-y-6">
              {NAV_GROUPS.map((group) => {
                const visibleItems = group.items.filter(
                  (item) => !item.superOnly || user.superAdmin
                );
                if (!visibleItems.length) return null;

                return (
                  <div key={group.title}>
                    <div className="mb-2 px-3 text-[10.5px] font-bold uppercase tracking-[0.1em] text-muted/80">
                      {group.title}
                    </div>
                    <div className="space-y-1">
                      {visibleItems.map(({ to, label, icon: Icon }) => (
                        <NavLink
                          key={to}
                          to={to}
                          end={to === '/'}
                          onClick={() => dispatch(closeNavigation())}
                          className={({ isActive }) =>
                            cn(
                              'flex items-center gap-3 rounded-xl px-3 py-2.5 text-[13.5px] font-semibold transition-all',
                              isActive
                                ? 'bg-brand text-white shadow-[0_8px_18px_-6px_rgba(255,91,31,0.55)]'
                                : 'text-muted hover:bg-canvas hover:text-ink'
                            )
                          }
                        >
                          <Icon size={17} className="shrink-0" />
                          <span className="truncate">{label}</span>
                        </NavLink>
                      ))}
                    </div>
                  </div>
                );
              })}
            </nav>
          </div>

          {/* Operator Profile Card */}
          <div className="mt-6 rounded-2xl border border-line bg-canvas/80 p-3.5">
            <div className="flex items-center gap-3">
              <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand text-xs font-extrabold text-white shadow-xs">
                {initials}
              </div>
              <div className="min-w-0 flex-1">
                <p className="truncate text-xs font-bold text-ink">{user.name || user.email}</p>
                <p className="truncate text-[11px] text-muted">{user.email}</p>
              </div>
            </div>
            <div className="mt-3 flex items-center justify-between border-t border-line pt-2.5">
              <StatusBadge tone={user.superAdmin ? 'brand' : 'info'} dot>
                {user.superAdmin ? 'Super Admin' : 'Console Operator'}
              </StatusBadge>
            </div>
          </div>
        </div>
      </aside>

      {/* Mobile backdrop */}
      {menuOpen && (
        <div
          aria-hidden="true"
          className="fixed inset-0 z-40 bg-ink/45 backdrop-blur-xs lg:hidden"
          onClick={() => dispatch(closeNavigation())}
        />
      )}

      {/* Main Content */}
      <div className="min-w-0 flex-1 flex flex-col">
        <header className="sticky top-0 z-20 flex h-16 items-center justify-between gap-3 border-b border-line bg-surface/85 px-4 backdrop-blur-xl sm:px-6 lg:px-8">
          <div className="flex flex-1 items-center gap-3">
            <button
              type="button"
              className={buttonClass + ' lg:hidden'}
              aria-label="Toggle navigation"
              aria-controls="admin-navigation"
              aria-expanded={menuOpen}
              onClick={() => dispatch(toggleNavigation())}
            >
              <Menu size={17} />
            </button>

            {user.superAdmin && (
              <form
                className="hidden max-w-md flex-1 items-center gap-2 sm:flex"
                onSubmit={(event) => {
                  event.preventDefault();
                  navigate('/users?q=' + encodeURIComponent(search.trim()));
                }}
              >
                <div className="relative flex-1">
                  <Search
                    size={15}
                    className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted"
                  />
                  <input
                    className={fieldClass + ' h-9 rounded-full pl-9 pr-3 text-xs'}
                    aria-label="Search users and workspaces"
                    placeholder="Search users and workspaces…"
                    maxLength={120}
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                  />
                </div>
                <button className={buttonClass + ' h-9 px-3.5'} aria-label="Search">
                  Search
                </button>
              </form>
            )}
          </div>

          <div className="flex items-center gap-2">
            <a
              href="/"
              onClick={(e) => {
                e.preventDefault();
                window.open('http://localhost:4200', '_blank', 'noopener,noreferrer');
              }}
              className={buttonClass + ' hidden h-9 sm:inline-flex'}
            >
              <span>Web App</span>
              <ExternalLink size={13} />
            </a>

            <button
              type="button"
              className={buttonClass + ' h-9 w-9 px-0'}
              aria-label={dark ? 'Use light theme' : 'Use dark theme'}
              onClick={() => dispatch(toggleTheme())}
            >
              {dark ? <Sun size={16} className="text-amber-400" /> : <Moon size={16} />}
            </button>

            <button
              type="button"
              className={buttonClass + ' h-9 hover:border-rose-300 hover:bg-rose-50 hover:text-rose-700'}
              disabled={signingOut}
              onClick={() => void logout()}
            >
              <LogOut size={15} />
              <span>{signingOut ? 'Signing out…' : 'Sign out'}</span>
            </button>
          </div>
        </header>

        <main className="mx-auto w-full max-w-[1600px] flex-1 p-4 sm:p-6 lg:p-8">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
