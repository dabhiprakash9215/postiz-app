import { useState } from 'react';
import {
  AlertCircle,
  ArrowUpRight,
  Building2,
  CheckCircle2,
  CreditCard,
  Download,
  Share2,
  Users,
} from 'lucide-react';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';
import { PageHeader } from '@/components/PageHeader';
import { StatCard } from '@/components/StatCard';
import { StatusBadge } from '@/components/StatusBadge';
import {
  METRICS_BY_RANGE,
  MOCK_ERRORS,
  PLATFORM_BREAKDOWN,
  PUBLISHING_VELOCITY,
  SYSTEM_SERVICES,
  type TimeRange,
} from '@/data/mockAdminData';
import { cn } from '@/lib/utils';

export default function DashboardPage() {
  const [range, setRange] = useState<TimeRange>('30d');
  const [hoveredDay, setHoveredDay] = useState<string | null>(null);

  const metrics = METRICS_BY_RANGE[range];
  const maxVelocity = Math.max(...PUBLISHING_VELOCITY.map((d) => d.published + d.scheduled));

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader
        badge="Executive Dashboard"
        title="Socialite Operations Overview"
        description="Real-time view of workspaces, social channel publishing velocity, and platform reliability."
        actions={
          <>
            <div className="inline-flex rounded-full border border-line bg-surface p-1">
              {(['7d', '30d', '90d'] as const).map((item) => (
                <button
                  key={item}
                  type="button"
                  onClick={() => setRange(item)}
                  className={cn(
                    'rounded-full px-3.5 py-1 text-xs font-bold uppercase transition-colors',
                    range === item
                      ? 'bg-brand text-white shadow-xs'
                      : 'text-muted hover:text-ink'
                  )}
                >
                  {item}
                </button>
              ))}
            </div>
            <button
              type="button"
              onClick={() => toast.success(`Exported ${range} executive summary CSV`)}
              className="inline-flex items-center gap-1.5 rounded-full bg-ink px-4 py-2 text-xs font-bold text-white transition-opacity hover:opacity-90"
            >
              <Download className="h-3.5 w-3.5" />
              Export Report
            </button>
          </>
        }
      />

      {/* KPI Row */}
      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
        <StatCard
          label="Total Users"
          value={metrics.users.value}
          delta={metrics.users.delta}
          icon={Users}
          hint="Active platform accounts"
        />
        <StatCard
          label="Workspaces"
          value={metrics.workspaces.value}
          delta={metrics.workspaces.delta}
          icon={Building2}
          tone="blue"
          hint="Organizations created"
        />
        <StatCard
          label="Channels"
          value={metrics.channels.value}
          delta={metrics.channels.delta}
          icon={Share2}
          tone="brand"
          hint="Connected social pages"
        />
        <StatCard
          label="Published Posts"
          value={metrics.published.value}
          delta={metrics.published.delta}
          icon={CheckCircle2}
          tone="emerald"
          hint="Delivered on schedule"
        />
        <StatCard
          label="Failure Rate"
          value={metrics.failedRate.value}
          delta={metrics.failedRate.delta}
          icon={AlertCircle}
          tone="rose"
          hint="Down from last period"
        />
        <StatCard
          label="Monthly Revenue"
          value={metrics.mrr.value}
          delta={metrics.mrr.delta}
          icon={CreditCard}
          tone="emerald"
          hint="Active recurring billing"
        />
      </div>

      {/* Main Analytics Grid */}
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
        {/* Weekly Publishing Chart */}
        <div className="rounded-2xl border border-line bg-surface p-6 shadow-xs lg:col-span-8">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <h2 className="text-base font-bold text-ink">Publishing Velocity</h2>
              <p className="text-xs text-muted">
                Daily published vs queued posts across all workspaces
              </p>
            </div>
            <div className="flex items-center gap-4 text-xs font-semibold">
              <span className="flex items-center gap-1.5 text-ink">
                <span className="h-2.5 w-2.5 rounded-full bg-brand" />
                Published
              </span>
              <span className="flex items-center gap-1.5 text-muted">
                <span className="h-2.5 w-2.5 rounded-full bg-brand/30" />
                Scheduled
              </span>
            </div>
          </div>

          <div className="mt-8 grid h-64 grid-cols-7 items-end gap-3 sm:gap-5">
            {PUBLISHING_VELOCITY.map((day) => {
              const total = day.published + day.scheduled;
              const totalPct = Math.round((total / maxVelocity) * 100);
              const pubPct = Math.round((day.published / total) * 100);
              const active = hoveredDay === day.label;

              return (
                <div
                  key={day.label}
                  onMouseEnter={() => setHoveredDay(day.label)}
                  onMouseLeave={() => setHoveredDay(null)}
                  className="group relative flex h-full flex-col items-center justify-end gap-2.5"
                >
                  {active && (
                    <div className="absolute -top-11 z-10 whitespace-nowrap rounded-xl border border-line bg-ink px-2.5 py-1 text-[11px] font-semibold text-white shadow-lg">
                      {day.published.toLocaleString()} pub &middot; {day.scheduled} queue
                    </div>
                  )}

                  <div className="flex h-full w-full max-w-[44px] items-end rounded-xl bg-canvas p-1">
                    <div
                      className="flex w-full flex-col justify-end overflow-hidden rounded-lg bg-brand/25 transition-all duration-300 group-hover:bg-brand/35"
                      style={{ height: `${Math.max(18, totalPct)}%` }}
                    >
                      <div
                        className="w-full rounded-t-md bg-brand transition-all duration-300"
                        style={{ height: `${pubPct}%` }}
                      />
                    </div>
                  </div>
                  <span className="text-xs font-bold text-muted group-hover:text-ink">
                    {day.label}
                  </span>
                </div>
              );
            })}
          </div>
        </div>

        {/* Platform Breakdown */}
        <div className="rounded-2xl border border-line bg-surface p-6 shadow-xs lg:col-span-4">
          <div className="flex items-center justify-between">
            <div>
              <h2 className="text-base font-bold text-ink">Channel Share</h2>
              <p className="text-xs text-muted">Active connected integrations</p>
            </div>
            <Link
              to="/channels"
              className="inline-flex items-center gap-1 text-xs font-bold text-brand hover:underline"
            >
              View all <ArrowUpRight className="h-3.5 w-3.5" />
            </Link>
          </div>

          <div className="mt-5 space-y-4">
            {PLATFORM_BREAKDOWN.map((item) => (
              <div key={item.name} className="space-y-1.5">
                <div className="flex items-center justify-between text-xs">
                  <span className="font-bold text-ink">{item.name}</span>
                  <span className="font-semibold text-muted">
                    {item.count.toLocaleString()}{' '}
                    <span className="text-emerald-600">({item.growth})</span>
                  </span>
                </div>
                <div className="h-2.5 w-full overflow-hidden rounded-full bg-canvas">
                  <div
                    className="h-full rounded-full transition-all"
                    style={{ width: `${item.share * 2.2}%`, backgroundColor: item.color }}
                  />
                </div>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Bottom Grid: Recent Errors & Infrastructure Health */}
      <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
        <div className="rounded-2xl border border-line bg-surface p-6 shadow-xs lg:col-span-7">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="text-base font-bold text-ink">Recent Provider Alerts</h2>
              <p className="text-xs text-muted">Latest token or rate-limit notices</p>
            </div>
            <Link
              to="/errors"
              className="text-xs font-bold text-brand hover:underline"
            >
              Open Error Console &rarr;
            </Link>
          </div>

          <div className="space-y-2.5">
            {MOCK_ERRORS.slice(0, 3).map((err) => (
              <div
                key={err.id}
                className="flex flex-col justify-between gap-2 rounded-xl border border-line bg-canvas p-3.5 sm:flex-row sm:items-center"
              >
                <div className="min-w-0">
                  <div className="flex items-center gap-2">
                    <span className="text-xs font-bold text-ink">{err.platform}</span>
                    <span className="text-xs text-muted">&middot; {err.handle}</span>
                    <StatusBadge
                      tone={err.severity === 'Critical' ? 'danger' : 'warning'}
                    >
                      {err.severity}
                    </StatusBadge>
                  </div>
                  <p className="mt-1 truncate text-xs text-muted">{err.message}</p>
                </div>
                <span className="shrink-0 text-[11px] font-semibold text-muted">
                  {err.occurredAt}
                </span>
              </div>
            ))}
          </div>
        </div>

        <div className="rounded-2xl border border-line bg-surface p-6 shadow-xs lg:col-span-5">
          <div className="mb-4 flex items-center justify-between">
            <div>
              <h2 className="text-base font-bold text-ink">System Infrastructure</h2>
              <p className="text-xs text-muted">Live pipeline &amp; worker status</p>
            </div>
            <StatusBadge tone="success" dot>
              Operational
            </StatusBadge>
          </div>

          <div className="space-y-3">
            {SYSTEM_SERVICES.map((svc) => (
              <div
                key={svc.name}
                className="flex items-center justify-between rounded-xl border border-line bg-canvas px-4 py-3"
              >
                <div>
                  <div className="text-xs font-bold text-ink">{svc.name}</div>
                  <div className="text-[11px] text-muted">Latency: {svc.latency}</div>
                </div>
                <div className="text-right">
                  <div className="text-xs font-bold text-emerald-600">{svc.uptime}</div>
                  <div className="text-[10px] font-semibold uppercase text-muted">Uptime</div>
                </div>
              </div>
            ))}
          </div>
        </div>
      </div>
    </div>
  );
}
