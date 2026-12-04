import { useState } from 'react';
import { Receipt, RefreshCw, X } from 'lucide-react';
import {
  buttonClass,
  DataTable,
  Pagination,
  panelClass,
  QueryState,
} from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { formatDate, type Page, useConsoleQuery } from '@/lib/console';
import { cn } from '@/lib/utils';

interface Subscription {
  id: string;
  workspace: string;
  tier: string;
  period: string;
  provider: string | null;
  cancelAt: string | null;
  stripeInvoices: boolean;
}

interface Invoice {
  id: string;
  number: string | null;
  status: string | null;
  amountLabel: string;
  created: number;
}

function Invoices({
  subscription,
  close,
}: {
  subscription: Subscription;
  close: () => void;
}) {
  const [cursors, setCursors] = useState<string[]>([]);
  const after = cursors.at(-1);
  const query = useConsoleQuery<{ items: Invoice[]; nextCursor: string | null }>(
    'subscriptions/' + encodeURIComponent(subscription.id) + '/invoices',
    after ? { after } : undefined
  );
  const next = query.data?.nextCursor;

  return (
    <section className={panelClass + ' space-y-4 border-brand/25 p-6'}>
      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line pb-4">
        <div className="flex items-center gap-2.5">
          <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-brand/10 text-brand">
            <Receipt size={17} />
          </div>
          <h2 className="text-base font-extrabold text-ink">
            {subscription.workspace} invoices
          </h2>
        </div>
        <div className="flex gap-2">
          <button
            className={buttonClass}
            disabled={query.isFetching}
            onClick={() => void query.refetch()}
          >
            <RefreshCw size={14} className={cn(query.isFetching && 'animate-spin')} /> Sync from
            Stripe
          </button>
          <button className={buttonClass} onClick={close}>
            <X size={14} /> Close
          </button>
        </div>
      </div>

      <QueryState query={query}>
        {query.data && (
          <>
            <DataTable
              columns={['Invoice', 'Status', 'Total', 'Created']}
              empty="Stripe has no invoices for this workspace."
              rows={query.data.items.map((invoice) => ({
                id: invoice.id,
                cells: [
                  <span className="font-mono text-xs font-bold text-ink">
                    {invoice.number || invoice.id}
                  </span>,
                  <StatusBadge tone={invoice.status === 'paid' ? 'success' : 'neutral'}>
                    {invoice.status ?? '—'}
                  </StatusBadge>,
                  <strong className="tabular-nums text-ink">{invoice.amountLabel}</strong>,
                  <span className="text-xs text-muted">
                    {new Date(invoice.created * 1000).toLocaleDateString()}
                  </span>,
                ],
              }))}
            />
            {(cursors.length > 0 || next) && (
              <nav aria-label="Invoice pages" className="flex justify-end gap-2">
                <button
                  className={buttonClass}
                  disabled={!cursors.length}
                  onClick={() => setCursors(cursors.slice(0, -1))}
                >
                  Previous
                </button>
                <button
                  className={buttonClass}
                  disabled={!next}
                  onClick={() => next && setCursors([...cursors, next])}
                >
                  Next
                </button>
              </nav>
            )}
          </>
        )}
      </QueryState>
    </section>
  );
}

export default function StripeBillingPage() {
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<Subscription>();
  const query = useConsoleQuery<Page<Subscription>>('subscriptions', { page });

  return (
    <div className="space-y-6">
      <PageHeader
        badge="Revenue"
        title="Subscriptions & Billing"
        description="Inspect workspace subscriptions and retrieve current invoices from Stripe."
      />
      <QueryState query={query}>
        {query.data && (
          <>
            <DataTable
              columns={[
                'Workspace',
                'Plan',
                'Period',
                'Provider',
                'Scheduled cancellation',
                'Invoices',
              ]}
              empty="No subscriptions yet."
              rows={query.data.items.map((row) => ({
                id: row.id,
                cells: [
                  <strong className="text-ink">{row.workspace}</strong>,
                  <StatusBadge tone="brand">{row.tier}</StatusBadge>,
                  <span className="capitalize text-ink">{row.period}</span>,
                  row.provider ?? '—',
                  <span className="text-xs text-muted">{formatDate(row.cancelAt)}</span>,
                  row.stripeInvoices ? (
                    <button className={buttonClass} onClick={() => setSelected(row)}>
                      <Receipt size={13} /> View invoices
                    </button>
                  ) : (
                    <span className="text-muted">—</span>
                  ),
                ],
              }))}
            />
            <Pagination page={query.data.page} pages={query.data.pages} onChange={setPage} />
          </>
        )}
      </QueryState>
      {selected && (
        <Invoices key={selected.id} subscription={selected} close={() => setSelected(undefined)} />
      )}
    </div>
  );
}
