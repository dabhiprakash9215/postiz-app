import { useState } from 'react';
import { AlertTriangle, Eye, Search, X } from 'lucide-react';
import {
  buttonClass,
  DataTable,
  fieldClass,
  Pagination,
  panelClass,
  QueryState,
} from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { useAdminAuth } from '@/hooks/useAdminAuth';
import { formatDate, type Page, useConsoleQuery } from '@/lib/console';

interface ErrorRow {
  id: string;
  platform: string | null;
  workspace: string | null;
  handle: string | null;
  message: string;
  state: string;
  at: string | null;
}

export default function ErrorsPage() {
  const { user } = useAdminAuth();
  const [provider, setProvider] = useState('');
  const [search, setSearch] = useState('');
  const [filter, setFilter] = useState('');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<ErrorRow>();
  const query = useConsoleQuery<Page<ErrorRow>>('errors', { provider, q: filter, page });
  const data = query.data;

  return (
    <div className="space-y-6">
      <PageHeader
        badge="Diagnostics"
        title="Publishing Error Logs"
        description="Investigate failed publishing attempts by platform."
      />

      <form
        className={panelClass + ' flex flex-wrap items-center gap-3 p-4'}
        onSubmit={(event) => {
          event.preventDefault();
          setFilter(search.trim());
          setPage(1);
        }}
      >
        <select
          aria-label="Filter by platform"
          className={fieldClass + ' max-w-52 font-semibold'}
          value={provider}
          onChange={(event) => {
            setProvider(event.target.value);
            setPage(1);
          }}
        >
          <option value="">All platforms</option>
          {[...new Set([...(data?.providers ?? []), ...(provider ? [provider] : [])])].map(
            (item) => (
              <option key={item}>{item}</option>
            )
          )}
        </select>

        {user?.superAdmin && (
          <>
            <div className="relative flex-1 min-w-[220px] max-w-sm">
              <Search
                size={15}
                className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted"
              />
              <input
                className={fieldClass + ' pl-9'}
                aria-label="Search errors"
                placeholder="Post ID, handle, or message"
                maxLength={120}
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
            </div>
            <button className={buttonClass}>Search</button>
          </>
        )}
      </form>

      <QueryState query={query}>
        {data && (
          <>
            <DataTable
              columns={['Platform', 'Workspace', 'Error', 'Updated', 'Details']}
              empty="No publishing errors match these filters."
              rows={data.items.map((row) => ({
                id: row.id,
                cells: [
                  <StatusBadge dot tone="danger">
                    {row.platform ?? 'Unknown'}
                  </StatusBadge>,
                  <span className="font-medium text-ink">{row.workspace ?? '—'}</span>,
                  <span className="block max-w-md truncate text-ink">{row.message}</span>,
                  <span className="text-xs text-muted">{formatDate(row.at)}</span>,
                  <button className={buttonClass} onClick={() => setSelected(row)}>
                    <Eye size={13} /> Inspect
                  </button>,
                ],
              }))}
            />
            <Pagination page={data.page} pages={data.pages} onChange={setPage} />
          </>
        )}
      </QueryState>

      {selected && (
        <section
          className={panelClass + ' space-y-3 border-rose-500/30 p-6'}
          aria-label="Error details"
        >
          <div className="flex items-start justify-between gap-3 border-b border-line pb-3">
            <div className="flex items-center gap-2.5">
              <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-rose-500/10 text-rose-600">
                <AlertTriangle size={17} />
              </div>
              <div>
                <h2 className="font-extrabold text-ink">Error details</h2>
                <p className="font-mono text-[11px] text-muted">
                  {selected.id} &middot; {selected.state} &middot;{' '}
                  {selected.handle ?? selected.platform ?? 'Unknown'}
                </p>
              </div>
            </div>
            <button className={buttonClass} onClick={() => setSelected(undefined)}>
              <X size={14} /> Close
            </button>
          </div>
          <p className="break-words rounded-xl border border-line bg-canvas p-4 text-sm leading-relaxed text-ink">
            {selected.message}
          </p>
        </section>
      )}
    </div>
  );
}
