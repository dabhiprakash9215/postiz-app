import { useState } from 'react';
import useSWR from 'swr';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useUser } from '@/components/layout/user.context';

type Page<T> = { items: T[]; pages: number };
type Payment = {
  id: string; orderId: string; paymentId: string | null; amount: number; currency: string;
  status: string; createdAt: string; mode: 'test' | 'live'; hasReceipt: boolean;
};
type PaymentEvent = {
  id: string; type: string; at: string; emailStatus: string | null;
  reason: string | null; amount: number | null; currency: string;
};

const eventNames: Record<string, string> = {
  order_created: 'Order created',
  payment_authorized: 'Payment authorized',
  payment_failed: 'Payment failed',
  payment_captured: 'Payment captured',
  payment_refunded: 'Payment fully refunded',
  partial_refund: 'Partial refund processed',
};

const paymentPath = '/billing/razorpay/payments';
const linkClass = 'text-sm underline disabled:opacity-50';

async function readPage<T>(response: Response): Promise<Page<T>> {
  if (!response.ok) throw new Error('Could not load billing history.');
  return response.json();
}

function PaymentPages({ page, pages, onChange }: { page: number; pages: number; onChange: (page: number) => void }) {
  if (pages < 2) return null;
  return (
    <div className="mt-3 flex items-center gap-3 text-sm">
      <button type="button" className={linkClass} disabled={page <= 1} onClick={() => onChange(page - 1)}>Previous</button>
      <span>{page} / {pages}</span>
      <button type="button" className={linkClass} disabled={page >= pages} onClick={() => onChange(page + 1)}>Next</button>
    </div>
  );
}

function PaymentActivity({ id }: { id: string }) {
  const fetch = useFetch();
  const user = useUser();
  const [page, setPage] = useState(1);
  const { data, error } = useSWR([paymentPath, user?.orgId, id, page], () =>
    fetch(`${paymentPath}/${id}/events?page=${page}`).then(readPage<PaymentEvent>), { refreshInterval: 15000 });

  if (!data) return <p role="status" className="mt-3 text-sm">{error ? 'Could not load payment activity.' : 'Loading activity…'}</p>;
  return (
    <div className="mt-3 border-t border-newBorder pt-3">
      {data.items.length === 0 ? <p className="text-sm">No activity recorded.</p> : (
        <ul className="space-y-2 text-sm">
          {data.items.map((event) => (
            <li key={event.id}>
              <span className="font-semibold">{eventNames[event.type] || event.type}</span>
              <span className="ml-2 text-textItemBlur">{new Date(event.at).toLocaleString()}</span>
              {event.emailStatus && <span className="ml-2 text-textItemBlur">Email {event.emailStatus}</span>}
              {event.reason && <span className="ml-2 text-textItemBlur">{event.reason.replace(/_/g, ' ')}</span>}
              {event.amount !== null && <span className="ml-2">{new Intl.NumberFormat('en-IN', { style: 'currency', currency: event.currency }).format(event.amount / 100)}</span>}
            </li>
          ))}
        </ul>
      )}
      <PaymentPages page={page} pages={data.pages} onChange={setPage} />
    </div>
  );
}

export function RazorpayPaymentHistory({ revision }: { revision: string | null | undefined }) {
  const fetch = useFetch();
  const user = useUser();
  const [page, setPage] = useState(1);
  const [expanded, setExpanded] = useState<string | null>(null);
  const [downloading, setDownloading] = useState<string | null>(null);
  const [downloadError, setDownloadError] = useState('');
  const { data, error, mutate, isValidating } = useSWR([paymentPath, user?.orgId, page, revision], () =>
    fetch(`${paymentPath}?page=${page}`).then(readPage<Payment>));

  async function download(id: string) {
    setDownloading(id);
    setDownloadError('');
    try {
      const response = await fetch(`${paymentPath}/${id}/receipt`);
      if (!response.ok) throw new Error();
      const url = URL.createObjectURL(await response.blob());
      const link = document.createElement('a');
      link.href = url;
      link.download = `socialite-receipt-${id}.pdf`;
      link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch {
      setDownloadError('Could not download the receipt. Please try again.');
    } finally {
      setDownloading(null);
    }
  }

  return (
    <section className="w-full rounded-[20px] border border-newBorder bg-newBgColorInner p-[24px] text-newTextColor">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-lg font-semibold">Payment history</h2>
        <button type="button" className={linkClass} disabled={isValidating} onClick={() => void mutate()}>Refresh</button>
      </div>
      {downloadError && <p className="mb-3 text-sm" role="alert">{downloadError}</p>}
      {!data && <p role="status" className="text-sm">{error ? 'Could not load billing history.' : 'Loading payments…'}</p>}
      {data?.items.length === 0 && <p className="text-sm">No payments to show.</p>}
      {data?.items.map((payment) => (
        <article key={payment.id} className="border-t border-newBorder py-3">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div>
              <p className="font-semibold">
                {new Intl.NumberFormat('en-IN', { style: 'currency', currency: payment.currency }).format(payment.amount / 100)}
                <span className="ml-2 text-sm font-normal">{payment.status}{payment.mode === 'test' ? ' · Test mode' : ''}</span>
              </p>
              <p className="mt-1 break-all text-sm text-textItemBlur">{payment.paymentId || payment.orderId}</p>
              <p className="text-sm text-textItemBlur">{new Date(payment.createdAt).toLocaleString()}</p>
            </div>
            <div className="flex flex-wrap gap-3">
              <button type="button" className={linkClass} aria-expanded={expanded === payment.id} onClick={() => setExpanded(expanded === payment.id ? null : payment.id)}>Activity</button>
              {payment.hasReceipt && <button type="button" disabled={downloading !== null} className={linkClass} onClick={() => void download(payment.id)}>Receipt PDF</button>}
            </div>
          </div>
          {expanded === payment.id && <PaymentActivity key={payment.id} id={payment.id} />}
        </article>
      ))}
      {data && <PaymentPages page={page} pages={data.pages} onChange={(next) => { setExpanded(null); setPage(next); }} />}
    </section>
  );
}
