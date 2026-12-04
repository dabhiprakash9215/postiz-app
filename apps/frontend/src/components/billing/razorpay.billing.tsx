import { useEffect, useState } from 'react';
import useSWR from 'swr';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useUser } from '@/components/layout/user.context';
import { RazorpayPaymentHistory } from './razorpay.payment.history';

type BillingStatus = {
  canPay: boolean;
  checkoutAvailable: boolean;
  accessUntil: string | null;
  paymentId: string | null;
  plan: { name: string; amount: number; currency: string; accessDays: number } | null;
};

type CheckoutOrder = { key: string; orderId: string; amount: number; currency: string };
type CheckoutResult = {
  razorpay_order_id: string;
  razorpay_payment_id: string;
  razorpay_signature: string;
};
type Checkout = new (options: {
  key: string;
  order_id: string;
  amount: number;
  currency: string;
  name: string;
  prefill: { email?: string };
  handler: (result: CheckoutResult) => void;
  modal: { ondismiss: () => void };
}) => { open: () => void };

let checkoutScript: Promise<Checkout> | undefined;

function loadCheckout(): Promise<Checkout> {
  const checkoutWindow = window as Window & { Razorpay?: Checkout };
  if (checkoutWindow.Razorpay) return Promise.resolve(checkoutWindow.Razorpay);

  checkoutScript ??= new Promise<Checkout>((resolve, reject) => {
    const script = document.createElement('script');
    const fail = () => {
      script.remove();
      reject(new Error('Could not load Razorpay Checkout. Please try again.'));
    };
    script.src = 'https://checkout.razorpay.com/v1/checkout.js';
    script.onload = () => (checkoutWindow.Razorpay ? resolve(checkoutWindow.Razorpay) : fail());
    script.onerror = fail;
    document.head.appendChild(script);
  }).catch((error) => {
    checkoutScript = undefined;
    throw error;
  });

  return checkoutScript;
}

async function billingResponse<T>(response: Response): Promise<T> {
  const data = await response.json().catch(() => null);
  if (!response.ok) {
    throw new Error(data?.message || 'Billing is temporarily unavailable.');
  }
  return data;
}

const INCLUDED_FEATURES = [
  'Visual Calendar Scheduling & Instant Post Now',
  'Multi-Page Facebook, Instagram & Social OAuth Sync',
  'Unified Media Library, Inbox & Performance Analytics',
  '60-Second Precision Automated Cron Publishing',
];

export function RazorpayBilling({ onActivated }: { onActivated?: () => void }) {
  const fetch = useFetch();
  const user = useUser();
  const [phase, setPhase] = useState<'idle' | 'checkout' | 'verifying' | 'pending'>('idle');
  const [message, setMessage] = useState('');
  const { data, error, mutate } = useSWR(
    ['/billing/razorpay', user?.orgId],
    async ([path]) => billingResponse<BillingStatus>(await fetch(path)),
    { refreshInterval: phase === 'pending' ? 5000 : 0 }
  );

  useEffect(() => {
    if (data?.accessUntil) onActivated?.();
  }, [data?.accessUntil, onActivated]);

  const pay = async () => {
    setPhase('checkout');
    setMessage('');
    try {
      const Razorpay = await loadCheckout();
      const order = await billingResponse<CheckoutOrder>(
        await fetch('/billing/razorpay/order', { method: 'POST' })
      );
      const checkout = new Razorpay({
        key: order.key,
        order_id: order.orderId,
        amount: order.amount,
        currency: order.currency,
        name: data?.plan?.name ?? 'Socialite',
        prefill: { email: user?.email },
        modal: {
          ondismiss: () => setPhase((current) => (current === 'checkout' ? 'idle' : current)),
        },
        handler: async (result) => {
          setPhase('verifying');
          try {
            const status = await billingResponse<BillingStatus>(
              await fetch('/billing/razorpay/verify', {
                method: 'POST',
                body: JSON.stringify(result),
              })
            );
            await mutate(status, { revalidate: false });
          } catch {
            setMessage(
              'We could not confirm the payment yet. Check its status before paying again.'
            );
          }
          setPhase('pending');
        },
      });
      checkout.open();
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not open checkout.');
      setPhase('idle');
      void mutate();
    }
  };

  const price =
    data?.plan &&
    new Intl.NumberFormat('en-IN', {
      style: 'currency',
      currency: data.plan.currency,
      minimumFractionDigits: 0,
    }).format(data.plan.amount / 100);

  return (
    <div className="w-full max-w-[1160px] mx-auto flex flex-col gap-[22px]">
      {/* Executive Activation Banner */}
      {!data?.accessUntil && (
        <div className="relative overflow-hidden rounded-[24px] border border-newBorder bg-newBgColorInner p-[24px] sm:p-[28px] shadow-[0_8px_28px_-14px_rgba(20,20,23,0.08)]">
          <div
            aria-hidden="true"
            className="pointer-events-none absolute -top-20 right-[-40px] w-[260px] h-[260px] rounded-full bg-[#FF5B1F]/[0.08] blur-[70px]"
          />
          <div className="relative flex flex-col md:flex-row md:items-center justify-between gap-[16px]">
            <div>
              <div className="inline-flex items-center gap-[8px] px-[12px] py-[4px] rounded-full bg-[#FF5B1F]/10 border border-[#FF5B1F]/20 text-[11px] font-[700] uppercase tracking-[0.06em] text-[#FF5B1F] mb-[10px]">
                <span className="w-[6px] h-[6px] rounded-full bg-[#FF5B1F]" />
                Workspace Activation Pass
              </div>
              <h2 className="text-[22px] sm:text-[26px] font-[800] tracking-[-0.025em] text-btnText">
                Activate your Socialite Workspace
              </h2>
              <p className="text-[13.5px] text-textItemBlur mt-[4px] max-w-[640px] leading-[1.6]">
                All sidebar tools are visible and locked for preview. Complete your 30-day workspace
                activation pass to unlock Calendar publishing, Analytics, Media, and connected
                social channels immediately.
              </p>
            </div>
            <div className="shrink-0 inline-flex items-center gap-[8px] px-[14px] py-[8px] rounded-full border border-newBorder bg-newBgColor text-[12px] font-[600] text-textItemBlur">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" className="text-emerald-600">
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" />
              </svg>
              Razorpay Verified Checkout
            </div>
          </div>
        </div>
      )}

      {/* Main 2-Column Billing & History Grid */}
      <div className="grid grid-cols-1 xl:grid-cols-12 gap-[22px] items-start">
        {/* Left: Plan & Checkout Card */}
        <section className="xl:col-span-5 rounded-[24px] border border-newBorder bg-newBgColorInner overflow-hidden shadow-[0_12px_36px_-18px_rgba(20,20,23,0.12)] text-newTextColor">
          {/* Dark Accent Plan Header */}
          <div className="relative overflow-hidden bg-[#141417] p-[24px] sm:p-[28px] text-white">
            <div
              aria-hidden="true"
              className="pointer-events-none absolute -top-16 -right-12 w-[200px] h-[200px] rounded-full bg-[#FF5B1F]/30 blur-[60px]"
            />
            <div className="relative flex items-start justify-between gap-[12px]">
              <div>
                <div className="text-[11px] font-[700] uppercase tracking-[0.08em] text-[#ff9b73]">
                  30-Day Full Access
                </div>
                <h2 className="text-[20px] font-[800] tracking-[-0.02em] mt-[4px]">
                  {data?.plan?.name ?? 'Socialite Workspace'}
                </h2>
              </div>
              <span className="px-[10px] py-[4px] rounded-full bg-white/10 border border-white/15 text-[11px] font-[600] text-white/90">
                Manual Renewal
              </span>
            </div>

            {!data && (
              <p className="relative mt-[18px] text-[13.5px] text-white/70" role="status">
                {error?.message || 'Loading plan…'}
              </p>
            )}

            {data?.plan && (
              <div className="relative mt-[18px] flex items-baseline gap-[8px]">
                <span className="text-[40px] leading-none font-[800] tracking-[-0.03em] tabular-nums">
                  {price}
                </span>
                <span className="text-[13.5px] font-[500] text-white/70">
                  for {data.plan.accessDays} days
                </span>
              </div>
            )}
            <p className="relative mt-[8px] text-[12.5px] text-white/65">
              One payment. Renew manually when access expires—no surprise auto-debits.
            </p>
          </div>

          {/* Card Body: Features + CTA */}
          <div className="p-[24px] sm:p-[28px] space-y-[20px]">
            <ul className="space-y-[10px]">
              {INCLUDED_FEATURES.map((feature) => (
                <li
                  key={feature}
                  className="flex items-start gap-[10px] text-[13px] text-textItemBlur"
                >
                  <span className="mt-[2px] flex h-[18px] w-[18px] shrink-0 items-center justify-center rounded-full bg-[#FF5B1F]/12 text-[#FF5B1F]">
                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                      <path
                        d="M5 13l4 4L19 7"
                        stroke="currentColor"
                        strokeWidth="3"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      />
                    </svg>
                  </span>
                  <span className="text-btnText font-[500]">{feature}</span>
                </li>
              ))}
            </ul>

            {data?.accessUntil ? (
              <div
                className="rounded-[16px] border border-emerald-500/25 bg-emerald-500/10 p-[16px] text-[13.5px]"
                role="status"
              >
                <p className="font-[700] text-emerald-700">
                  Access active until {new Date(data.accessUntil).toLocaleString()}.
                </p>
                {data.paymentId && (
                  <p className="mt-[4px] font-mono text-[12px] text-textItemBlur">
                    Payment reference: {data.paymentId}
                  </p>
                )}
              </div>
            ) : (
              data && (
                <div className="space-y-[12px] pt-[6px] border-t border-newBorder">
                  {!data.canPay ? (
                    <div className="rounded-[14px] border border-amber-500/30 bg-amber-500/10 p-[14px] text-[13px] font-[600] text-amber-800">
                      Ask a workspace admin to activate access.
                    </div>
                  ) : !data.checkoutAvailable ? (
                    <div className="rounded-[14px] border border-rose-500/25 bg-rose-500/10 p-[14px] text-[13px] font-[600] text-rose-700">
                      Checkout is currently unavailable.
                    </div>
                  ) : phase === 'pending' ? (
                    <div
                      className="rounded-[14px] border border-[#FF5B1F]/25 bg-[#FF5B1F]/10 p-[14px] text-[13px] font-[600] text-[#FF5B1F]"
                      role="status"
                    >
                      Waiting for Razorpay to confirm your payment…
                    </div>
                  ) : (
                    <button
                      type="button"
                      onClick={pay}
                      disabled={phase !== 'idle'}
                      className="flex h-[48px] w-full items-center justify-center gap-[10px] rounded-full bg-[#FF5B1F] hover:bg-[#e84b14] text-[14.5px] font-[700] text-white shadow-[0_12px_26px_-6px_rgba(255,91,31,0.52)] transition-all cursor-pointer disabled:opacity-60"
                    >
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <rect x="2" y="5" width="20" height="14" rx="3" stroke="currentColor" strokeWidth="2" />
                        <path d="M2 10h20" stroke="currentColor" strokeWidth="2" />
                      </svg>
                      <span>
                        {phase === 'idle'
                          ? `Pay ${price} with Razorpay`
                          : phase === 'verifying'
                          ? 'Verifying payment…'
                          : 'Opening checkout…'}
                      </span>
                    </button>
                  )}

                  {message && (
                    <p
                      className="rounded-[12px] border border-newBorder bg-newBgColor px-[12px] py-[9px] text-[12.5px] font-[500] text-btnText"
                      role="status"
                    >
                      {message}
                    </p>
                  )}

                  <div className="flex items-center justify-between pt-[4px]">
                    <button
                      type="button"
                      className="inline-flex items-center gap-[6px] text-[12.5px] font-[600] text-textItemBlur hover:text-[#FF5B1F] underline cursor-pointer transition-colors"
                      onClick={async () => {
                        try {
                          const status = data.canPay
                            ? await mutate(
                                billingResponse<BillingStatus>(
                                  await fetch('/billing/razorpay/refresh', { method: 'POST' })
                                ),
                                { revalidate: false }
                              )
                            : await mutate();
                          if (!status?.accessUntil) {
                            setPhase((current) => (current === 'pending' ? 'idle' : current));
                            setMessage('No active payment has been confirmed yet.');
                          }
                        } catch {
                          setMessage('Could not check payment status. Please try again.');
                        }
                      }}
                    >
                      Refresh payment status
                    </button>
                    <span className="text-[11px] font-[600] text-textItemBlur">
                      UPI &middot; Cards &middot; NetBanking
                    </span>
                  </div>
                </div>
              )
            )}
          </div>
        </section>

        {/* Right: Payment History Card */}
        <div className="xl:col-span-7">
          <RazorpayPaymentHistory revision={data?.accessUntil ?? data?.paymentId} />
        </div>
      </div>
    </div>
  );
}
