import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet, useNavigate } from 'react-router-dom';
import {
  Activity,
  AlertTriangle,
  Bell,
  CreditCard,
  ExternalLink,
  LayoutDashboard,
  LogIn,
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
import { Logo } from '@/components/Logo';
import { StatusBadge } from '@/components/StatusBadge';
import { cn } from '@/lib/utils';

const NAV_GROUPS = [
  {
    title: 'Analytics',
    items: [
      { label: 'Overview', to: '/', icon: LayoutDashboard, end: true },
      { label: 'Connected Channels', to: '/channels', icon: Share2, end: false },
      { label: 'Billing & Revenue', to: '/billing', icon: CreditCard, end: false },
    ],
  },
  {
    title: 'Operations',
    items: [
      { label: 'Error Logs', to: '/errors', icon: AlertTriangle, end: false, badge: '5' },
      { label: 'Queue Monitor', to: '/queues', icon: Activity, end: false },
    ],
  },
  {
    title: 'Administration',
    items: [
      { label: 'Users & Workspaces', to: '/users', icon: Users, end: false },
      { label: 'Console Settings', to: '/settings', icon: Settings, end: false },
      { label: 'Auth Screen Design', to: '/login', icon: LogIn, end: false },
    ],
  },
];

export default function AdminLayout() {
  const [mobileOpen, setMobileOpen] = useState(false);
  const [darkMode, setDarkMode] = useState(false);
  const [notifOpen, setNotifOpen] = useState(false);
  const [quickQuery, setQuickQuery] = useState('');
  const navigate = useNavigate();

  useEffect(() => {
    document.documentElement.classList.toggle('dark', darkMode);
  }, [darkMode]);

  const handleQuickSearch = (e: React.FormEvent) => {
    e.preventDefault();
    if (!quickQuery.trim()) return;
    toast.info(`Filtered admin console for "${quickQuery.trim()}"`);
    navigate(`/users?q=${encodeURIComponent(quickQuery.trim())}`);
    setQuickQuery('');
  };

  const sidebarContent = (
    <div className="flex h-full flex-col justify-between bg-surface p-4">
      <div className="space-y-6">
        <div className="flex items-center justify-between px-2 pt-1">
          <Link to="/" onClick={() => setMobileOpen(false)}>
            <Logo />
          </Link>
          <button
            type="button"
            onClick={() => setMobileOpen(false)}
            className="rounded-lg p-1.5 text-muted hover:bg-canvas lg:hidden"
            aria-label="Close navigation"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        <nav className="space-y-5">
          {NAV_GROUPS.map((group) => (
            <div key={group.title}>
              <div className="mb-2 px-3 text-[11px] font-bold uppercase tracking-widest text-muted">
                {group.title}
              </div>
              <div className="flex flex-col gap-1">
                {group.items.map(({ label, to, icon: Icon, end, badge }) => (
                  <NavLink
                    key={to}
                    to={to}
                    end={end}
                    onClick={() => setMobileOpen(false)}
                    className={({ isActive }) =>
                      cn(
                        'flex items-center justify-between rounded-xl px-3 py-2.5 text-[13.5px] font-semibold transition-all',
                        isActive
                          ? 'bg-brand text-white shadow-sm shadow-brand/25'
                          : 'text-muted hover:bg-canvas hover:text-ink'
                      )
                    }
                  >
                    {({ isActive }) => (
                      <>
                        <span className="flex items-center gap-2.5">
                          <Icon className="h-4 w-4 shrink-0" />
                          <span>{label}</span>
                        </span>
                        {badge && (
                          <span
                            className={cn(
                              'rounded-full px-2 py-0.5 text-[10px] font-bold',
                              isActive
                                ? 'bg-white/20 text-white'
                                : 'bg-rose-500/10 text-rose-600'
                            )}
                          >
                            {badge}
                          </span>
                        )}
                      </>
                    )}
                  </NavLink>
                ))}
              </div>
            </div>
          ))}
        </nav>
      </div>

      {/* Bottom Profile Card */}
      <div className="space-y-3 border-t border-line pt-4">
        <div className="rounded-2xl border border-line bg-canvas p-3.5">
          <div className="flex items-center gap-2.5">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand font-bold text-white text-xs">
              PD
            </div>
            <div className="min-w-0 flex-1">
              <div className="truncate text-xs font-bold text-ink">Prakash Dabhi</div>
              <div className="truncate text-[11px] text-muted">Super Admin · UI Mode</div>
            </div>
          </div>
          <div className="mt-3 flex items-center justify-between border-t border-line pt-2.5 text-[11px]">
            <StatusBadge tone="success" dot>
              All Systems Healthy
            </StatusBadge>
          </div>
        </div>
      </div>
    </div>
  );

  return (
    <div className="min-h-screen bg-canvas text-ink lg:flex">
      {/* Desktop Sidebar */}
      <aside className="hidden w-[272px] shrink-0 border-r border-line bg-surface lg:block">
        <div className="sticky top-0 h-screen overflow-y-auto">{sidebarContent}</div>
      </aside>

      {/* Mobile Drawer */}
      {mobileOpen && (
        <div className="fixed inset-0 z-50 flex lg:hidden">
          <div
            className="fixed inset-0 bg-ink/45 backdrop-blur-xs"
            onClick={() => setMobileOpen(false)}
          />
          <div className="relative z-10 h-full w-72 overflow-y-auto border-r border-line bg-surface shadow-2xl">
            {sidebarContent}
          </div>
        </div>
      )}

      {/* Main Content Shell */}
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 flex h-16 items-center justify-between gap-4 border-b border-line bg-surface/85 px-4 backdrop-blur-md sm:px-6 lg:px-8">
          <div className="flex items-center gap-3 flex-1">
            <button
              type="button"
              onClick={() => setMobileOpen(true)}
              className="rounded-xl border border-line bg-canvas p-2 text-ink lg:hidden"
              aria-label="Open navigation"
            >
              <Menu className="h-5 w-5" />
            </button>

            <form onSubmit={handleQuickSearch} className="relative hidden max-w-md flex-1 sm:block">
              <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
              <input
                type="text"
                value={quickQuery}
                onChange={(e) => setQuickQuery(e.target.value)}
                placeholder="Search users, workspaces, or channels..."
                className="h-9 w-full rounded-full border border-line bg-canvas pl-10 pr-12 text-xs font-medium text-ink outline-none transition-colors focus:border-brand focus:bg-surface"
              />
              <kbd className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 rounded border border-line bg-surface px-1.5 py-0.5 text-[10px] font-bold text-muted">
                ⌘K
              </kbd>
            </form>
          </div>

          <div className="flex items-center gap-2.5">
            <button
              type="button"
              onClick={() => setDarkMode((prev) => !prev)}
              className="flex h-9 w-9 items-center justify-center rounded-full border border-line bg-canvas text-ink transition-colors hover:border-brand/40"
              aria-label="Toggle theme"
              title="Toggle light/dark theme"
            >
              {darkMode ? <Sun className="h-4 w-4 text-amber-400" /> : <Moon className="h-4 w-4" />}
            </button>

            <div className="relative">
              <button
                type="button"
                onClick={() => setNotifOpen((o) => !o)}
                className="relative flex h-9 w-9 items-center justify-center rounded-full border border-line bg-canvas text-ink transition-colors hover:border-brand/40"
                aria-label="Notifications"
              >
                <Bell className="h-4 w-4" />
                <span className="absolute right-1.5 top-1.5 h-2 w-2 rounded-full bg-brand" />
              </button>

              {notifOpen && (
                <div className="absolute right-0 mt-2 w-80 rounded-2xl border border-line bg-surface p-4 shadow-xl">
                  <div className="flex items-center justify-between border-b border-line pb-2.5">
                    <span className="text-xs font-bold text-ink">System Notifications</span>
                    <button
                      type="button"
                      onClick={() => setNotifOpen(false)}
                      className="text-[11px] font-semibold text-brand hover:underline"
                    >
                      Close
                    </button>
                  </div>
                  <div className="mt-2.5 space-y-2.5 text-xs">
                    <div className="rounded-xl bg-canvas p-2.5">
                      <div className="font-bold text-ink">Facebook Graph v26.0 Sync</div>
                      <p className="mt-0.5 text-muted">14 multi-page tokens refreshed automatically.</p>
                    </div>
                    <div className="rounded-xl bg-canvas p-2.5">
                      <div className="font-bold text-ink">Rate Limit Alert Resolved</div>
                      <p className="mt-0.5 text-muted">Instagram queue back to normal throughput.</p>
                    </div>
                  </div>
                </div>
              )}
            </div>

            <a
              href="http://localhost:4200"
              target="_blank"
              rel="noreferrer"
              className="hidden items-center gap-1.5 rounded-full border border-line bg-canvas px-3.5 py-1.5 text-xs font-semibold text-ink transition-colors hover:border-brand/40 hover:text-brand sm:inline-flex"
            >
              <span>Web App</span>
              <ExternalLink className="h-3.5 w-3.5" />
            </a>
          </div>
        </header>

        <main className="flex-1 p-4 sm:p-6 lg:p-8">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
