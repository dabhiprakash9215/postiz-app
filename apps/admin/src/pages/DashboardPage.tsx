import { useState } from 'react';
import {
  Activity,
  ArrowUpRight,
  Building2,
  CircleAlert,
  Download,
  Send,
  Share2,
  Users,
} from 'lucide-react';
import { Link } from 'react-router-dom';
import { buttonClass, fieldClass, panelClass, QueryState } from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatCard } from '@/components/StatCard';
import { StatusBadge } from '@/components/StatusBadge';
import { formatDate, useConsoleQuery, useConsoleSettings } from '@/lib/console';

interface Overview {
  from: string;
  to: string;
  users: number;
  workspaces: number;
  channels: number;
  published: number;
  failed: number;
  trend: { day: string; count: number }[];
  platforms: { provider: string; count: number }[];
  alerts: { id: string; platform: string | null; at: string | null }[];
  services: { name: string; at: string | null; status: string }[];
}

function downloadSummary(data: Overview) {
  const csv = [
    ['From (UTC)', 'To (UTC)', 'Users', 'Workspaces', 'Channels', 'Published', 'Failed'],
    [data.from, data.to, data.users, data.workspaces, data.channels, data.published, data.failed],
  ]
    .map((row) => row.join(','))
    .join('\r\n');
  const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
  const link = document.createElement('a');
  link.href = url;
  link.download = 'socialite-overview-' + data.to + '.csv';
  link.click();
  window.setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export default function DashboardPage() {
  const [days, setDays] = useState(30);
  const [hoveredDay, setHoveredDay] = useState<{ day: string; count: number } | null>(null);
  const settings = useConsoleSettings();
  const query = useConsoleQuery<Overview>(
    'dashboard',
    { days },
    (settings.data?.settings.refreshIntervalSec ?? 30) * 1000
  );
  const data = query.data;

  const totals = data
    ? [
        { label: 'Users', value: data.users.toLocaleString(), icon: Users, tone: 'default' as const, hint: 'Registered accounts' },
        { label: 'Workspaces', value: data.workspaces.toLocaleString(), icon: Building2, tone: 'blue' as const, hint: 'Active organizations' },
        { label: 'Connected channels', value: data.channels.toLocaleString(), icon: Share2, tone: 'brand' as const, hint: 'Enabled social accounts' },
        { label: 'Published posts', value: data.published.toLocaleString(), icon: Send, tone: 'emerald' as const, hint: `Last ${days} days` },
        { label: 'Failed posts', value: data.failed.toLocaleString(), icon: CircleAlert, tone: 'rose' as const, hint: 'Requires review' },
      ]
    : [];

  const maxTrend = Math.max(1, ...(data?.trend.map((point) => point.count) ?? []));
  const totalPlatformChannels = Math.max(
    1,
    data?.platforms.reduce((acc, item) => acc + item.count, 0) ?? 1
  );

  return (
    <div className="space-y-6">
      <PageHeader
        badge="Telemetry"
        title="Operations Overview"
        description="Publishing performance, platform distribution, and scheduler status."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <select
              aria-label="Date range"
              className={fieldClass + ' h-9 w-auto rounded-full py-1.5 pr-8 text-xs font-bold'}
              value={days}
              onChange={(event) => setDays(Number(event.target.value))}
            >
              {[7, 30, 90].map((amount) => (
                <option key={amount} value={amount}>
                  Last {amount} days
                </option>
              ))}
            </select>
            <button
              className={buttonClass + ' h-9 whitespace-nowrap'}
              disabled={!data}
              onClick={() => data && downloadSummary(data)}
            >
              <Download size={14} /> Export CSV
            </button>
          </div>
        }
      />

      <QueryState query={query}>
        {data && (
          <>
            {/* KPI Grid */}
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
              {totals.map((item) => (
                <StatCard
                  key={item.label}
                  label={item.label}
                  value={item.value}
                  icon={item.icon}
                  tone={item.tone}
                  hint={item.hint}
                />
              ))}
            </div>

            {/* Chart & Channel Share */}
            <div className="grid gap-6 xl:grid-cols-[2fr_1fr]">
              <section className={panelClass + ' p-6'}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <h2 className="text-base font-extrabold tracking-tight text-ink">
                      Publishing Activity
                    </h2>
                    <p className="mt-0.5 text-xs text-muted">
                      {data.from} to {data.to} &middot; UTC
                    </p>
                  </div>
                  <div className="flex items-center gap-2 rounded-full border border-line bg-canvas px-3 py-1 text-xs font-semibold text-ink">
                    {hoveredDay ? (
                      <>
                        <span className="h-2 w-2 rounded-full bg-brand" />
                        <span>{hoveredDay.day}:</span>
                        <strong className="tabular-nums text-brand">
                          {hoveredDay.count.toLocaleString()}
                        </strong>
                      </>
                    ) : (
                      <>
                        <span className="h-2 w-2 rounded-full bg-brand" />
                        <span>Peak:</span>
                        <strong className="tabular-nums">{maxTrend.toLocaleString()}</strong>
                      </>
                    )}
                  </div>
                </div>

                <div className="relative mt-6">
                  {/* Subtle Horizontal Grid Guides */}
                  <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 flex flex-col justify-between"
                  >
                    <div className="border-b border-dashed border-line/70" />
                    <div className="border-b border-dashed border-line/70" />
                    <div className="border-b border-dashed border-line/70" />
                    <div className="border-b border-line" />
                  </div>

                  <div
                    role="img"
                    aria-label={data.published.toLocaleString() + ' posts published in the selected period'}
                    className="relative flex h-48 items-end gap-1 pt-2"
                  >
                    {data.trend.map(({ day, count }) => (
                      <div
                        key={day}
                        onMouseEnter={() => setHoveredDay({ day, count })}
                        onMouseLeave={() => setHoveredDay(null)}
                        className="group flex h-full min-w-0 flex-1 items-end"
                        title={day + ' · ' + count}
                      >
                        <div
                          className="w-full rounded-t-md bg-gradient-to-t from-brand/75 to-brand transition-all duration-200 group-hover:from-brand group-hover:to-[#ff8c61]"
                          style={{ height: Math.max(3, (count / maxTrend) * 100) + '%' }}
                        />
                      </div>
                    ))}
                  </div>
                </div>

                <div className="mt-3 flex justify-between text-[11.5px] font-semibold text-muted">
                  <span>{data.from}</span>
                  <span>{data.to}</span>
                </div>
              </section>

              <section className={panelClass + ' p-6'}>
                <div className="mb-4 flex items-center justify-between">
                  <div>
                    <h2 className="text-base font-extrabold tracking-tight text-ink">
                      Channels by Platform
                    </h2>
                    <p className="text-xs text-muted">Connected social share</p>
                  </div>
                  <Link
                    to="/channels"
                    className="inline-flex items-center gap-1 text-xs font-bold text-brand hover:underline"
                  >
                    Manage <ArrowUpRight size={13} />
                  </Link>
                </div>

                {data.platforms.length ? (
                  <ul className="max-h-60 space-y-3.5 overflow-auto pr-1">
                    {data.platforms.map(({ provider, count }) => {
                      const pct = Math.max(6, Math.round((count / totalPlatformChannels) * 100));
                      return (
                        <li key={provider} className="space-y-1.5 text-sm">
                          <div className="flex items-center justify-between">
                            <span className="font-semibold capitalize text-ink">{provider}</span>
                            <strong className="tabular-nums text-xs text-ink">
                              {count.toLocaleString()}
                            </strong>
                          </div>
                          <div className="h-2 w-full overflow-hidden rounded-full bg-canvas">
                            <div
                              className="h-full rounded-full bg-brand transition-all"
                              style={{ width: `${pct}%` }}
                            />
                          </div>
                        </li>
                      );
                    })}
                  </ul>
                ) : (
                  <div className="rounded-xl border border-dashed border-line bg-canvas p-8 text-center text-xs text-muted">
                    No connected channels yet.
                  </div>
                )}
              </section>
            </div>

            {/* Bottom Alerts & Infrastructure */}
            <div className="grid gap-6 lg:grid-cols-2">
              <section className={panelClass + ' p-6'}>
                <div className="mb-4 flex items-center justify-between">
                  <div>
                    <h2 className="text-base font-extrabold tracking-tight text-ink">
                      Recent Provider Alerts
                    </h2>
                    <p className="text-xs text-muted">Latest failed publishing attempts</p>
                  </div>
                  <Link
                    className="inline-flex items-center gap-1 text-xs font-bold text-brand hover:underline"
                    to="/errors"
                  >
                    View errors <ArrowUpRight size={13} />
                  </Link>
                </div>

                {data.alerts.length ? (
                  <ul className="space-y-2.5">
                    {data.alerts.map((alert) => (
                      <li
                        key={alert.id}
                        className="flex items-center justify-between gap-3 rounded-xl border border-line/80 bg-canvas px-4 py-3 text-sm"
                      >
                        <div className="flex items-center gap-2.5">
                          <span className="h-2 w-2 rounded-full bg-rose-500" />
                          <span className="font-semibold capitalize text-ink">
                            {alert.platform ?? 'Unknown platform'}
                          </span>
                        </div>
                        <time className="text-xs font-medium text-muted">
                          {formatDate(alert.at)}
                        </time>
                      </li>
                    ))}
                  </ul>
                ) : (
                  <div className="rounded-xl border border-dashed border-line bg-canvas p-6 text-center text-xs font-medium text-muted">
                    No failures recorded in this period.
                  </div>
                )}
              </section>

              <section className={panelClass + ' p-6'}>
                <div className="mb-4 flex items-center justify-between">
                  <div>
                    <h2 className="text-base font-extrabold tracking-tight text-ink">
                      Infrastructure
                    </h2>
                    <p className="text-xs text-muted">Live service heartbeats</p>
                  </div>
                  <StatusBadge tone="success" dot>
                    Telemetry Active
                  </StatusBadge>
                </div>

                <ul className="space-y-2.5">
                  {data.services.map((service) => (
                    <li
                      key={service.name}
                      className="flex items-center justify-between gap-3 rounded-xl border border-line/80 bg-canvas px-4 py-3 text-sm"
                    >
                      <div className="flex items-center gap-3">
                        <div className="flex h-8 w-8 items-center justify-center rounded-lg border border-line bg-surface text-brand">
                          <Activity size={15} />
                        </div>
                        <div>
                          <div className="font-semibold text-ink">{service.name}</div>
                          <div className="text-[11.5px] text-muted">{formatDate(service.at)}</div>
                        </div>
                      </div>
                      <StatusBadge
                        dot
                        tone={service.status === 'Reporting' ? 'success' : 'warning'}
                      >
                        {service.status}
                      </StatusBadge>
                    </li>
                  ))}
                </ul>
              </section>
            </div>
          </>
        )}
      </QueryState>
    </div>
  );
}
