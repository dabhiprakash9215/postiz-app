import { useState } from 'react';
import { Code2, Search, X } from 'lucide-react';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { MOCK_ERRORS, type ErrorLogRecord } from '@/data/mockAdminData';
import { cn } from '@/lib/utils';

const PLATFORMS = ['All', 'Facebook', 'Instagram', 'LinkedIn', 'X', 'YouTube'] as const;

export default function ErrorsPage() {
  const [platform, setPlatform] = useState<string>('All');
  const [query, setQuery] = useState('');
  const [inspectItem, setInspectItem] = useState<ErrorLogRecord | null>(null);

  const rows = MOCK_ERRORS.filter((row) => {
    const matchPlatform = platform === 'All' || row.platform === platform;
    const q = query.trim().toLowerCase();
    const matchQuery =
      !q ||
      row.message.toLowerCase().includes(q) ||
      row.handle.toLowerCase().includes(q) ||
      row.workspace.toLowerCase().includes(q) ||
      row.code.toLowerCase().includes(q);
    return matchPlatform && matchQuery;
  });

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader
        badge="Diagnostics"
        title="Publishing Error Logs"
        description="Inspect OAuth expirations, rate-limit notices, and Graph API responses across channels."
      />

      <div className="flex flex-col gap-3 rounded-2xl border border-line bg-surface p-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="relative flex-1 max-w-sm">
          <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <input
            type="text"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Search error code, handle, or message..."
            className="h-9 w-full rounded-xl border border-line bg-canvas pl-9 pr-3 text-xs font-medium text-ink outline-none focus:border-brand"
          />
        </div>

        <div className="flex flex-wrap gap-1.5">
          {PLATFORMS.map((item) => (
            <button
              key={item}
              type="button"
              onClick={() => setPlatform(item)}
              className={cn(
                'rounded-full border px-3.5 py-1 text-xs font-bold transition-colors',
                platform === item
                  ? 'border-brand bg-brand text-white'
                  : 'border-line bg-canvas text-muted hover:text-ink'
              )}
            >
              {item}
            </button>
          ))}
        </div>
      </div>

      <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-xs">
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-line bg-canvas text-[11px] font-bold uppercase tracking-wider text-muted">
                <th className="px-5 py-3.5">Platform / Channel</th>
                <th className="px-5 py-3.5">Severity</th>
                <th className="px-5 py-3.5">Message</th>
                <th className="px-5 py-3.5">Occurred</th>
                <th className="px-5 py-3.5 text-right">Payload</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {rows.map((row) => (
                <tr key={row.id} className="hover:bg-canvas/60">
                  <td className="px-5 py-4 align-top">
                    <div className="text-xs font-bold text-ink">{row.platform}</div>
                    <div className="text-xs text-muted">
                      {row.handle} &middot; {row.workspace}
                    </div>
                  </td>
                  <td className="px-5 py-4 align-top">
                    <StatusBadge
                      dot
                      tone={
                        row.severity === 'Critical'
                          ? 'danger'
                          : row.severity === 'Auth Expired'
                          ? 'warning'
                          : 'info'
                      }
                    >
                      {row.severity}
                    </StatusBadge>
                    <div className="mt-1 font-mono text-[11px] text-muted">{row.code}</div>
                  </td>
                  <td className="max-w-md px-5 py-4 align-top text-xs leading-relaxed text-ink">
                    {row.message}
                  </td>
                  <td className="whitespace-nowrap px-5 py-4 align-top text-xs text-muted">
                    {row.occurredAt}
                  </td>
                  <td className="px-5 py-4 align-top text-right">
                    <button
                      type="button"
                      onClick={() => setInspectItem(row)}
                      className="inline-flex items-center gap-1 rounded-full border border-line bg-canvas px-3 py-1.5 text-xs font-semibold text-ink hover:border-brand/40 hover:text-brand"
                    >
                      <Code2 className="h-3.5 w-3.5" />
                      Inspect
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* Payload Modal */}
      {inspectItem && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div
            className="fixed inset-0 bg-ink/45 backdrop-blur-xs"
            onClick={() => setInspectItem(null)}
          />
          <div className="relative z-10 w-full max-w-lg rounded-2xl border border-line bg-surface p-6 shadow-2xl space-y-4">
            <div className="flex items-start justify-between">
              <div>
                <h3 className="text-base font-extrabold text-ink">
                  {inspectItem.platform} &middot; {inspectItem.code}
                </h3>
                <p className="text-xs text-muted">{inspectItem.handle}</p>
              </div>
              <button
                type="button"
                onClick={() => setInspectItem(null)}
                className="rounded-lg p-1 text-muted hover:bg-canvas"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <p className="rounded-xl border border-line bg-canvas p-3 text-xs text-ink">
              {inspectItem.message}
            </p>
            <pre className="overflow-x-auto rounded-xl bg-[#141417] p-4 font-mono text-xs text-emerald-300">
              {JSON.stringify(inspectItem.payload, null, 2)}
            </pre>
          </div>
        </div>
      )}
    </div>
  );
}
