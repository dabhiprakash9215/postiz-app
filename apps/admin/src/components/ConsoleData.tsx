import type { ReactNode } from 'react';
import { AlertCircle, ChevronLeft, ChevronRight, Inbox, RefreshCw } from 'lucide-react';

export const fieldClass =
  'w-full rounded-xl border border-line bg-canvas px-3.5 py-2.5 text-sm text-ink placeholder:text-muted/70 outline-none transition-all focus:border-brand focus:bg-surface focus:ring-4 focus:ring-brand/10 disabled:opacity-50';

export const buttonClass =
  'inline-flex items-center justify-center gap-2 rounded-full border border-line bg-surface px-4 py-2 text-xs font-bold text-ink shadow-[0_1px_2px_rgba(0,0,0,0.04)] transition-all hover:border-brand/45 hover:bg-canvas active:scale-[0.99] disabled:pointer-events-none disabled:opacity-50';

export const primaryButtonClass =
  'inline-flex items-center justify-center gap-2 rounded-full bg-brand px-4.5 py-2 text-xs font-bold text-white shadow-[0_6px_16px_-4px_rgba(255,91,31,0.45)] transition-all hover:bg-brand-hover active:scale-[0.99] disabled:pointer-events-none disabled:opacity-50';

export const panelClass =
  'rounded-2xl border border-line bg-surface shadow-[0_1px_3px_rgba(19,19,22,0.04),0_12px_28px_-16px_rgba(19,19,22,0.08)]';

export function QueryState({
  query,
  children,
}: {
  query: { isPending: boolean; isError: boolean; refetch: () => Promise<unknown> };
  children: ReactNode;
}) {
  if (query.isPending) {
    return (
      <div role="status" className={panelClass + ' space-y-3 p-6'}>
        <div className="h-4 w-44 animate-pulse rounded-full bg-line/70" />
        <div className="grid gap-3 sm:grid-cols-3">
          <div className="h-20 animate-pulse rounded-xl bg-canvas" />
          <div className="h-20 animate-pulse rounded-xl bg-canvas" />
          <div className="h-20 animate-pulse rounded-xl bg-canvas" />
        </div>
      </div>
    );
  }

  if (query.isError) {
    return (
      <div
        role="alert"
        className={
          panelClass +
          ' flex flex-wrap items-center justify-between gap-4 border-rose-500/30 bg-rose-500/[0.04] p-5'
        }
      >
        <div className="flex items-center gap-3">
          <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-rose-500/10 text-rose-600">
            <AlertCircle size={18} />
          </div>
          <div>
            <p className="text-sm font-bold text-ink">Unable to load telemetry</p>
            <p className="text-xs text-muted">Could not load this data from the console API.</p>
          </div>
        </div>
        <button className={buttonClass} onClick={() => void query.refetch()}>
          <RefreshCw size={14} /> Try again
        </button>
      </div>
    );
  }

  return children;
}

export function DataTable({
  columns,
  rows,
  empty,
}: {
  columns: string[];
  rows: { id: string; cells: ReactNode[] }[];
  empty: string;
}) {
  return (
    <div className={panelClass + ' overflow-hidden'}>
      <div className="overflow-x-auto">
        <table className="w-full min-w-[620px] border-collapse text-left text-sm">
          <thead className="border-b border-line bg-canvas/80 text-[11px] font-bold uppercase tracking-[0.07em] text-muted">
            <tr>
              {columns.map((column) => (
                <th scope="col" key={column} className="px-5 py-3.5 font-bold">
                  {column}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-line/80">
            {rows.map((row) => (
              <tr
                key={row.id}
                className="transition-colors hover:bg-brand/[0.025]"
              >
                {row.cells.map((cell, index) => (
                  <td key={index} className="px-5 py-4 align-middle text-[13.5px]">
                    {cell}
                  </td>
                ))}
              </tr>
            ))}
            {rows.length === 0 && (
              <tr>
                <td colSpan={columns.length} className="px-5 py-14 text-center">
                  <div className="mx-auto flex max-w-xs flex-col items-center gap-2 text-muted">
                    <div className="flex h-10 w-10 items-center justify-center rounded-2xl border border-line bg-canvas">
                      <Inbox size={18} />
                    </div>
                    <p className="text-sm font-medium">{empty}</p>
                  </div>
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
}

export function Pagination({
  page,
  pages,
  onChange,
}: {
  page: number;
  pages: number;
  onChange: (page: number) => void;
}) {
  if (pages <= 1 && page <= 1) return null;
  return (
    <nav
      aria-label="Pagination"
      className="flex items-center justify-between rounded-2xl border border-line bg-surface px-4 py-2.5 text-xs font-semibold text-muted shadow-xs"
    >
      <span>
        Page <strong className="text-ink">{page}</strong> of{' '}
        <strong className="text-ink">{pages}</strong>
      </span>
      <div className="flex items-center gap-2">
        <button
          className={buttonClass}
          disabled={page <= 1}
          onClick={() => onChange(page - 1)}
          aria-label="Previous page"
        >
          <ChevronLeft size={14} /> Prev
        </button>
        <button
          className={buttonClass}
          disabled={page >= pages}
          onClick={() => onChange(page + 1)}
          aria-label="Next page"
        >
          Next <ChevronRight size={14} />
        </button>
      </div>
    </nav>
  );
}
