import { Fragment, useState } from 'react';
import { buttonClass, fieldClass, panelClass, primaryButtonClass, QueryState } from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { useConsoleQuery } from '@/lib/console';
import type { Page } from '@/lib/console';
import { api } from '@/lib/api';
import { useAppDispatch, useAppSelector } from '@/state/hooks';
import {
  applyBillingFilters, billingPeriod, defaultBillingFilters, setBillingPage, setBillingView, toggleBillingOrder,
} from '@/state/billingSlice';
import type { BillingFilters } from '@/state/billingSlice';

type Payment = {
  id: string;
  orderId: string;
  paymentId: string | null;
  workspace: string;
  plan: string;
  customer: string | null;
  amount: number;
  currency: string;
  mode: 'test' | 'live';
  status: 'Pending' | 'Captured' | 'Refunded';
  createdAt: string;
  paidAt: string | null;
  refundedAt: string | null;
  accessUntil: string | null;
  hasReceipt: boolean;
};

type PaymentEvent = {
  id: string;
  type: string;
  reference: string;
  source: string;
  at: string;
  emailStatus: string | null;
  emailSentAt: string | null;
  emailAttempts: number | null;
  reason: string | null;
  amount: number | null;
  currency: string;
};

type Activity = PaymentEvent & { orderId: string; orderRecordId: string; workspace: string; mode: Payment['mode'] };
type Totals = {
  mode: Payment['mode']; currency: string; orders: number; captured: number; pending: number; refunded: number;
  gross: number; refundAmount: number; net: number;
};
type Analytics = {
  totals: Totals[];
  trend: { day: string; count: number }[];
  trendMetric: string;
  eventCounts: { type: string; count: number }[];
};
const events = {
  order_created: 'Order created',
  payment_authorized: 'Payment authorized',
  payment_failed: 'Payment failed',
  payment_captured: 'Payment captured',
  partial_refund: 'Partial refund',
  payment_refunded: 'Full refund',
};
const headings = 'border-b border-line bg-canvas text-left text-[11px] font-bold uppercase tracking-wider text-muted';
const cell = 'px-4 py-3 align-top';
const istDate = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Kolkata' });
const dayFormat = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const formatTime = (value: string | null) => value ? istDate.format(new Date(value)) : '—';
const money = (value: number, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(value / 100);
const eventName = (type: string) => events[type as keyof typeof events] ?? type.replaceAll('_', ' ');

function Pager({ page, pages, onChange }: { page: number; pages: number; onChange: (page: number) => void }) {
  if (pages <= 1) return null;
  return (
    <nav aria-label="Pages" className="flex items-center justify-end gap-3 border-t border-line px-4 py-3 text-xs">
      <button type="button" className={buttonClass} disabled={page <= 1} onClick={() => onChange(page - 1)}>Previous</button>
      <span>{page} / {pages}</span>
      <button type="button" className={buttonClass} disabled={page >= pages} onClick={() => onChange(page + 1)}>Next</button>
    </nav>
  );
}

function EmailState({ event }: { event: PaymentEvent }) {
  if (!event.emailStatus) return <>—</>;
  return (
    <>
      <StatusBadge tone={event.emailStatus === 'sent' ? 'success' : event.emailStatus === 'failed' ? 'warning' : 'neutral'}>
        {event.emailStatus}
      </StatusBadge>
      {event.emailAttempts !== null && <div className="mt-1 text-xs text-muted">Attempts {event.emailAttempts}</div>}
      {event.emailSentAt && <div className="text-xs text-muted">{formatTime(event.emailSentAt)}</div>}
    </>
  );
}

function OrderActivity({ id }: { id: string }) {
  const [page, setPage] = useState(1);
  const query = useConsoleQuery<Page<PaymentEvent>>(`billing/razorpay/${id}/events`, { page });
  return (
    <div className="px-4 py-4">
      <h3 className="mb-3 font-semibold">Order activity</h3>
      <QueryState query={query}>
        {query.data?.items.length === 0 && <p className="text-sm text-muted">No activity recorded for this order.</p>}
        <ul className="space-y-2 text-sm">
          {query.data?.items.map((event) => (
            <li key={event.id} className="flex flex-wrap items-baseline gap-3">
              <strong>{eventName(event.type)}</strong>
              <span>{formatTime(event.at)}</span>
              <span className="capitalize">{event.source}</span>
              <span className="font-mono text-xs">{event.reference}</span>
              {event.reason && <span>{event.reason.replaceAll('_', ' ')}</span>}
              {event.amount !== null && <span>{money(event.amount, event.currency)}</span>}
              {event.emailStatus && <EmailState event={event} />}
            </li>
          ))}
        </ul>
        {query.data && <Pager page={page} pages={query.data.pages} onChange={setPage} />}
      </QueryState>
    </div>
  );
}

function BillingAnalytics({ data, onEvent }: { data: Analytics; onEvent: (type: string) => void }) {
  const max = Math.max(1, ...data.trend.map(({ count }) => count));
  if (!data.totals.length) {
    return <p className={panelClass + ' p-5 text-sm text-muted'}>No orders match the selected filters.</p>;
  }
  return (
    <section aria-label="Billing analytics" className="space-y-4">
      {data.totals.map((total) => (
        <div key={total.mode + total.currency} className={panelClass + ' p-5'}>
          <h2 className="mb-4 text-sm font-bold capitalize">{total.mode} payments · {total.currency}</h2>
          <dl className="grid grid-cols-2 gap-x-4 gap-y-4 sm:grid-cols-4 xl:grid-cols-6">
            {[
              ['Orders', total.orders], ['Captured', total.captured], ['Pending', total.pending],
              ['Fully refunded', total.refunded], ['Captured rate', `${Math.round(total.captured / total.orders * 100)}%`],
              ['Gross captured', money(total.gross, total.currency)], ['Refund amount', money(total.refundAmount, total.currency)],
              ['Net before fees', money(total.net, total.currency)],
            ].map(([name, value]) => (
              <div key={name}>
                <dt className="text-xs text-muted">{name}</dt>
                <dd className="mt-1 text-lg font-bold tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>
          <p className="mt-3 text-xs text-muted">Totals include the recorded refunds for the matching orders.</p>
        </div>
      ))}
      <div className="grid gap-4 lg:grid-cols-[2fr_1fr]">
        <div className={panelClass + ' p-5'}>
          <h2 className="font-bold">{data.trendMetric} by day <span className="font-normal text-muted">(IST)</span></h2>
          {data.trend.length === 0 ? <p className="mt-3 text-sm text-muted">No dated records match.</p> : (
            <div className="mt-4 overflow-x-auto">
              <ol className="flex min-w-max items-end gap-2 border-b border-line px-1 pb-2 text-center">
                {data.trend.map(({ day, count }) => (
                  <li key={day} className="flex w-11 flex-col items-center justify-end text-xs" title={`${day}: ${count}`}>
                    <span className="tabular-nums">{count}</span>
                    <span aria-hidden="true" className="my-1 w-5 rounded-t bg-brand/75" style={{ height: Math.max(4, count / max * 68) }} />
                    <time dateTime={day} className="whitespace-nowrap text-[10px] text-muted">{dayFormat.format(new Date(day))}</time>
                  </li>
                ))}
              </ol>
              <p className="mt-2 text-xs text-muted">Most recent 31 days with matching records</p>
            </div>
          )}
        </div>
        <div className={panelClass + ' p-5'}>
          <h2 className="mb-3 font-bold">Activity counts</h2>
          {data.eventCounts.length ? (
            <div className="flex flex-wrap gap-2">
              {data.eventCounts.map(({ type, count }) => (
                <button type="button" key={type} className={buttonClass + ' !text-xs'} onClick={() => onEvent(type)}>
                  {eventName(type)} <strong className="tabular-nums">{count}</strong>
                </button>
              ))}
            </div>
          ) : <p className="text-sm text-muted">No activity matches.</p>}
        </div>
      </div>
    </section>
  );
}

export default function BillingPage() {
  const dispatch = useAppDispatch();
  const { filters, page, view, activePayment } = useAppSelector((state) => state.billing);
  const [draft, setDraft] = useState(filters);
  const [downloadError, setDownloadError] = useState('');
  const [downloading, setDownloading] = useState(false);
  const params = Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== ''));
  const analytics = useConsoleQuery<Analytics>('billing/razorpay/analytics', params);
  const query = useConsoleQuery<Page<Payment | Activity>>(view === 'orders' ? 'billing/razorpay' : 'billing/razorpay/activity', { ...params, page });

  function apply(next: BillingFilters, nextView?: typeof view) {
    dispatch(applyBillingFilters({ filters: next, view: nextView }));
    setDraft(next);
    setDownloadError('');
  }

  async function download(path: string, filename: string, queryParams?: Record<string, string>) {
    setDownloading(true);
    setDownloadError('');
    try {
      const { data } = await api.get<Blob>(`/console/billing/razorpay/${path}`, { responseType: 'blob', params: queryParams });
      const url = URL.createObjectURL(data);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch {
      setDownloadError('Could not download the PDF. Please try again.');
    } finally {
      setDownloading(false);
    }
  }

  const selects: { key: keyof BillingFilters; label: string; options: [string, string][] }[] = [
    { key: 'dateBy', label: 'Date basis', options: [['created', 'Order created'], ['captured', 'Payment captured'], ['refunded', 'Full refund recorded'], ['activity', 'Activity recorded']] },
    { key: 'mode', label: 'Mode', options: [['', 'All modes'], ['live', 'Live'], ['test', 'Test']] },
    { key: 'status', label: 'Payment status', options: [['', 'All statuses'], ['pending', 'Pending'], ['captured', 'Captured'], ['refunded', 'Refunded']] },
    { key: 'event', label: 'Event type', options: [['', 'All events'], ...Object.entries(events)] },
    { key: 'source', label: 'Event source', options: [['', 'All sources'], ['checkout', 'Checkout'], ['webhook', 'Webhook'], ['refresh', 'Status refresh'], ['import', 'Imported']] },
    { key: 'email', label: 'Email status', options: [['', 'All email statuses'], ['queued', 'Queued'], ['sending', 'Sending'], ['sent', 'Sent'], ['failed', 'Failed'], ['none', 'No email']] },
    { key: 'sort', label: 'Sort by', options: [['newest', 'Newest first'], ['oldest', 'Oldest first'], ['amount_desc', 'Highest order amount'], ['amount_asc', 'Lowest order amount']] },
  ];
  const invalidRange = !!(draft.from && draft.to && draft.from > draft.to);
  const unapplied = Object.keys(draft).some((key) => draft[key as keyof BillingFilters] !== filters[key as keyof BillingFilters]);

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader title="Razorpay payments" description="Review orders, payment events, refunds and email delivery."
        actions={<div className="flex flex-wrap gap-2">
          <button type="button" className={buttonClass} disabled={query.isFetching || analytics.isFetching} onClick={() => {
            void query.refetch();
            void analytics.refetch();
          }}>Refresh</button>
          <button type="button" className={primaryButtonClass} disabled={downloading || unapplied}
            onClick={() => void download('report', 'socialite-razorpay-report.pdf', params)}>Export report PDF</button>
        </div>}
      />
      {downloadError && <p role="alert" className="text-sm text-rose-700">{downloadError}</p>}

      <form className={panelClass + ' space-y-4 p-5'} onSubmit={(event) => { event.preventDefault(); if (!invalidRange) apply(draft); }}>
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h2 className="font-bold">Filters <span className="text-xs font-normal text-muted">(IST)</span></h2>
          <div className="flex flex-wrap gap-2">
            {[7, 30, 90].map((days) => (
              <button type="button" key={days} className={buttonClass + ' !px-3 !py-1 !text-xs'}
                onClick={() => setDraft({ ...draft, ...billingPeriod(days) })}>Last {days} days</button>
            ))}
            <button type="button" className={buttonClass + ' !px-3 !py-1 !text-xs'}
              onClick={() => setDraft({ ...draft, from: '', to: '' })}>All dates</button>
          </div>
        </div>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {([
            ['from', 'From date', 'date', ''], ['to', 'To date', 'date', ''],
            ['workspace', 'Workspace name', 'search', 'Search workspaces'], ['q', 'Order, payment or refund ID', 'search', 'Search references'],
            ['customer', 'Customer', 'search', 'Name or email'],
          ] as const).map(([key, label, type, placeholder]) => (
            <label key={key} className="space-y-1 text-xs font-semibold">
              <span>{label}</span>
              <input className={fieldClass} type={type} value={draft[key]} placeholder={placeholder}
                onChange={(event) => setDraft({ ...draft, [key]: event.target.value })}
                maxLength={type === 'search' ? key === 'q' ? 120 : 160 : undefined} />
            </label>
          ))}
          {selects.map(({ key, label, options }) => (
            <label key={key} className="space-y-1 text-xs font-semibold">
              <span>{label}</span>
              <select className={fieldClass} value={draft[key]} onChange={(event) => setDraft({ ...draft, [key]: event.target.value })}>
                {options.map(([value, text]) => <option key={value} value={value}>{text}</option>)}
              </select>
            </label>
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <button type="submit" className={primaryButtonClass} disabled={invalidRange}>Apply filters</button>
          <button type="button" className={buttonClass} onClick={() => apply(defaultBillingFilters())}>Reset</button>
          {invalidRange ? <span role="alert" className="text-sm text-rose-700">The end date must be on or after the start date.</span> :
            unapplied && <span className="text-sm text-muted">Apply changes to update the analytics and PDF.</span>}
        </div>
      </form>

      <QueryState query={analytics}>
        {analytics.data && <BillingAnalytics data={analytics.data} onEvent={(type) => apply({ ...filters, event: type }, 'activity')} />}
      </QueryState>

      <section className={panelClass + ' overflow-hidden'} aria-label="Payment records">
        <div className="flex flex-wrap gap-2 border-b border-line p-3">
          <button type="button" aria-pressed={view === 'orders'} className={view === 'orders' ? primaryButtonClass : buttonClass}
            onClick={() => dispatch(setBillingView('orders'))}>Orders</button>
          <button type="button" aria-pressed={view === 'activity'} className={view === 'activity' ? primaryButtonClass : buttonClass}
            onClick={() => dispatch(setBillingView('activity'))}>Activity logs</button>
        </div>
        <QueryState query={query}>
          {query.data && (query.data.items.length ? (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead className={headings}>
                  <tr>{(view === 'orders'
                    ? ['Order and payment', 'Workspace', 'Amount', 'Status', 'Dates (IST)', 'Actions']
                    : ['Event and reference', 'Workspace and order', 'Time (IST)', 'Source', 'Details', 'Email'])
                    .map((label) => <th key={label} scope="col" className={cell}>{label}</th>)}</tr>
                </thead>
                <tbody className="divide-y divide-line">
                  {query.data.items.map((row) => 'type' in row ? (
                    <tr key={row.id}>
                      <td className={cell}><strong>{eventName(row.type)}</strong><div className="break-all font-mono text-xs text-muted">{row.reference}</div></td>
                      <td className={cell}>{row.workspace}<div className="break-all font-mono text-xs text-muted">{row.orderId}</div></td>
                      <td className={cell}>{formatTime(row.at)}</td>
                      <td className={cell}><span className="capitalize">{row.source}</span><div className="text-xs capitalize text-muted">{row.mode}</div></td>
                      <td className={cell}>{row.amount !== null && <div>{money(row.amount, row.currency)}</div>}
                        {row.reason && <div>{row.reason.replaceAll('_', ' ')}</div>}{row.amount === null && !row.reason && '—'}</td>
                      <td className={cell}><EmailState event={row} /></td>
                    </tr>
                  ) : (
                    <Fragment key={row.id}>
                    <tr>
                      <td className={cell + ' break-all font-mono text-xs'}>{row.orderId}
                        {row.paymentId && <div className="text-muted">{row.paymentId}</div>}</td>
                      <td className={cell}>{row.workspace}<div className="text-xs text-muted">{row.plan}</div>
                        {row.customer && <div className="break-all text-xs text-muted">{row.customer}</div>}</td>
                      <td className={cell}>{money(row.amount, row.currency)}</td>
                      <td className={cell}>
                        <StatusBadge tone={row.status === 'Captured' ? 'success' : row.status === 'Pending' ? 'warning' : 'neutral'}>{row.status}</StatusBadge>
                        <div className="mt-1 text-xs capitalize text-muted">{row.mode}</div>
                      </td>
                      <td className={cell + ' text-xs'}>
                        <div>Created {formatTime(row.createdAt)}</div>
                        {row.paidAt && <div>Captured {formatTime(row.paidAt)}</div>}
                        {row.refundedAt && <div>Refunded {formatTime(row.refundedAt)}</div>}
                        {row.accessUntil && <div>Access until {formatTime(row.accessUntil)}</div>}
                      </td>
                      <td className={cell}>
                        <div className="flex flex-wrap gap-2">
                          <button type="button" className={buttonClass} aria-expanded={activePayment === row.id}
                            onClick={() => dispatch(toggleBillingOrder(row.id))}>Activity</button>
                          {row.hasReceipt && <button type="button" className={buttonClass} disabled={downloading}
                            onClick={() => void download(`${row.id}/receipt`, `socialite-receipt-${row.id}.pdf`)}>Receipt PDF</button>}
                        </div>
                      </td>
                    </tr>
                    {activePayment === row.id && (
                      <tr><td colSpan={6}><OrderActivity id={row.id} /></td></tr>
                    )}
                    </Fragment>
                  ))}
                </tbody>
              </table>
            </div>
          ) : <p className="p-5 text-sm text-muted">No {view === 'orders' ? 'orders' : 'activity'} match the selected filters.</p>)}
          {query.data && <Pager page={query.data.page} pages={query.data.pages} onChange={(next) => dispatch(setBillingPage(next))} />}
        </QueryState>
      </section>
    </div>
  );
}
