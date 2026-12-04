import { useState } from 'react';
import useSWR from 'swr';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useUser } from '@/components/layout/user.context';

type Page<T> = { items: T[]; pages: number };
type Payment = {
  id: string;
  orderId: string;
  paymentId: string | null;
  amount: number;
  currency: string;
  status: string;
  createdAt: string;
  mode: 'test' | 'live';
  hasReceipt: boolean;
};
type PaymentEvent = {
  id: string;
  type: string;
  at: string;
  emailStatus: string | null;
  reason: string | null;
  amount: number | null;
  currency: string;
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
const pillButtonClass =
  'inline-flex items-center gap-[5px] rounded-full border border-newBorder bg-newBgColor px-[12px] py-[5px] text-[12px] font-[600] text-btnText hover:border-[#FF5B1F]/40 hover:text-[#FF5B1F] transition-colors cursor-pointer disabled:opacity-50';

async function readPage<T>(response: Response): Promise<Page<T>> {
  if (!response.ok) throw new Error('Could not load billing history.');
  return response.json();
}

function statusPillClass(status: string) {
  if (status === 'Captured') {
    return 'bg-emerald-500/10 text-emerald-700 border-emerald-500/25';
  }
  if (status === 'Pending') {
    return 'bg-amber-500/10 text-amber-700 border-amber-500/25';
  }
  return 'bg-newBgColor text-textItemBlur border-newBorder';
}

function PaymentPages({
  page,
  pages,
  onChange,
}: {
  page: number;
  pages: number;
  onChange: (page: number) => void;
}) {
  if (pages < 2) return null;
  return (
    <div className="mt-[16px] pt-[14px] border-t border-newBorder flex items-center justify-between text-[12.5px] text-textItemBlur">
      <span>
        Page <strong className="text-btnText">{page}</strong> of{' '}
        <strong className="text-btnText">{pages}</strong>
      </span>
      <div className="flex items-center gap-[8px]">
        <button
          type="button"
          className={pillButtonClass}
          disabled={page <= 1}
          onClick={() => onChange(page - 1)}
        >
          Previous
        </button>
        <button
          type="button"
          className={pillButtonClass}
          disabled={page >= pages}
          onClick={() => onChange(page + 1)}
        >
          Next
        </button>
      </div>
    </div>
  );
}

function PaymentActivity({ id }: { id: string }) {
  const fetch = useFetch();
  const user = useUser();
  const [page, setPage] = useState(1);
  const { data, error } = useSWR(
    [paymentPath, user?.orgId, id, page],
    () => fetch(`${paymentPath}/${id}/events?page=${page}`).then(readPage<PaymentEvent>),
    { refreshInterval: 15000 }
  );

  if (!data) {
    return (
      <p role="status" className="mt-[12px] text-[12.5px] text-textItemBlur">
        {error ? 'Could not load payment activity.' : 'Loading activity…'}
      </p>
    );
  }

  return (
    <div className="mt-[14px] rounded-[14px] border border-newBorder bg-newBgColor p-[14px]">
      <div className="text-[11px] font-[700] uppercase tracking-[0.06em] text-textItemBlur mb-[10px]">
        Order Activity Timeline
      </div>
      {data.items.length === 0 ? (
        <p className="text-[12.5px] text-textItemBlur">No activity recorded.</p>
      ) : (
        <ul className="space-y-[8px] text-[12.5px]">
          {data.items.map((event) => (
            <li
              key={event.id}
              className="flex flex-wrap items-center justify-between gap-[8px] rounded-[10px] bg-newBgColorInner border border-newBorder/70 px-[12px] py-[8px]"
            >
              <div className="flex flex-wrap items-center gap-[8px]">
                <span className="w-[6px] h-[6px] rounded-full bg-[#FF5B1F]" />
                <span className="font-[700] text-btnText">
                  {eventNames[event.type] || event.type}
                </span>
                {event.emailStatus && (
                  <span className="px-[8px] py-[2px] rounded-full bg-newBgColor border border-newBorder text-[11px] text-textItemBlur">
                    Email {event.emailStatus}
                  </span>
                )}
                {event.reason && (
                  <span className="text-textItemBlur">{event.reason.replace(/_/g, ' ')}</span>
                )}
              </div>
              <div className="flex items-center gap-[10px] text-[11.5px] text-textItemBlur">
                {event.amount !== null && (
                  <strong className="text-btnText tabular-nums">
                    {new Intl.NumberFormat('en-IN', {
                      style: 'currency',
                      currency: event.currency,
                    }).format(event.amount / 100)}
                  </strong>
                )}
                <span>{new Date(event.at).toLocaleString()}</span>
              </div>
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
  const { data, error, mutate, isValidating } = useSWR(
    [paymentPath, user?.orgId, page, revision],
    () => fetch(`${paymentPath}?page=${page}`).then(readPage<Payment>)
  );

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
    <section className="w-full rounded-[24px] border border-newBorder bg-newBgColorInner p-[24px] sm:p-[28px] text-newTextColor shadow-[0_8px_28px_-14px_rgba(20,20,23,0.08)]">
      <div className="mb-[18px] flex flex-wrap items-center justify-between gap-[12px] pb-[14px] border-b border-newBorder">
        <div>
          <h2 className="text-[18px] font-[800] tracking-[-0.02em] text-btnText">
            Payment history
          </h2>
          <p className="text-[12.5px] text-textItemBlur mt-[2px]">
            Recent Razorpay orders, payment status, and downloadable PDF receipts.
          </p>
        </div>
        <button
          type="button"
          className={pillButtonClass}
          disabled={isValidating}
          onClick={() => void mutate()}
        >
          <svg
            width="12"
            height="12"
            viewBox="0 0 24 24"
            fill="none"
            aria-hidden="true"
            className={isValidating ? 'animate-spin' : ''}
          >
            <path
              d="M21 12a9 9 0 1 1-2.64-6.36M21 3v6h-6"
              stroke="currentColor"
              strokeWidth="2"
              strokeLinecap="round"
              strokeLinejoin="round"
            />
          </svg>
          Refresh
        </button>
      </div>

      {downloadError && (
        <p
          className="mb-[14px] rounded-[12px] border border-rose-500/25 bg-rose-500/10 px-[12px] py-[8px] text-[12.5px] font-[600] text-rose-700"
          role="alert"
        >
          {downloadError}
        </p>
      )}

      {!data && (
        <p role="status" className="py-[20px] text-[13.5px] text-textItemBlur">
          {error ? 'Could not load billing history.' : 'Loading payments…'}
        </p>
      )}

      {data?.items.length === 0 && (
        <div className="rounded-[16px] border border-dashed border-newBorder bg-newBgColor p-[28px] text-center">
          <div className="text-[14px] font-[700] text-btnText">No payments recorded yet</div>
          <p className="text-[12.5px] text-textItemBlur mt-[4px]">
            Your workspace order and payment receipts will appear here once initiated.
          </p>
        </div>
      )}

      <div className="space-y-[12px]">
        {data?.items.map((payment) => (
          <article
            key={payment.id}
            className="rounded-[16px] border border-newBorder bg-newBgColor/55 p-[16px] transition-colors hover:border-[#FF5B1F]/30"
          >
            <div className="flex flex-wrap items-start justify-between gap-[12px]">
              <div>
                <div className="flex flex-wrap items-center gap-[8px]">
                  <span className="text-[16px] font-[800] text-btnText tabular-nums">
                    {new Intl.NumberFormat('en-IN', {
                      style: 'currency',
                      currency: payment.currency,
                    }).format(payment.amount / 100)}
                  </span>
                  <span
                    className={`px-[9px] py-[2px] rounded-full border text-[11px] font-[700] ${statusPillClass(
                      payment.status
                    )}`}
                  >
                    {payment.status}
                  </span>
                  {payment.mode === 'test' && (
                    <span className="px-[8px] py-[2px] rounded-full border border-newBorder bg-newBgColorInner text-[11px] font-[600] text-textItemBlur">
                      Test mode
                    </span>
                  )}
                </div>
                <p className="mt-[6px] break-all font-mono text-[12px] text-textItemBlur">
                  {payment.paymentId || payment.orderId}
                </p>
                <p className="mt-[2px] text-[12px] text-textItemBlur">
                  {new Date(payment.createdAt).toLocaleString()}
                </p>
              </div>

              <div className="flex flex-wrap items-center gap-[8px]">
                <button
                  type="button"
                  className={pillButtonClass}
                  aria-expanded={expanded === payment.id}
                  onClick={() => setExpanded(expanded === payment.id ? null : payment.id)}
                >
                  Activity
                </button>
                {payment.hasReceipt && (
                  <button
                    type="button"
                    disabled={downloading !== null}
                    className={pillButtonClass}
                    onClick={() => void download(payment.id)}
                  >
                    Receipt PDF
                  </button>
                )}
              </div>
            </div>
            {expanded === payment.id && <PaymentActivity key={payment.id} id={payment.id} />}
          </article>
        ))}
      </div>

      {data && (
        <PaymentPages
          page={page}
          pages={data.pages}
          onChange={(next) => {
            setExpanded(null);
            setPage(next);
          }}
        />
      )}
    </section>
  );
}
