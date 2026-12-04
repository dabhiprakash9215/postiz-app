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
    script.onload = () => checkoutWindow.Razorpay ? resolve(checkoutWindow.Razorpay) : fail();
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
      const order = await billingResponse<CheckoutOrder>(await fetch('/billing/razorpay/order', { method: 'POST' }));
      const checkout = new Razorpay({
        key: order.key,
        order_id: order.orderId,
        amount: order.amount,
        currency: order.currency,
        name: data?.plan?.name ?? 'Socialite',
        prefill: { email: user?.email },
        modal: { ondismiss: () => setPhase((current) => current === 'checkout' ? 'idle' : current) },
        handler: async (result) => {
          setPhase('verifying');
          try {
            const status = await billingResponse<BillingStatus>(await fetch('/billing/razorpay/verify', {
              method: 'POST',
              body: JSON.stringify(result),
            }));
            await mutate(status, { revalidate: false });
          } catch {
            setMessage('We could not confirm the payment yet. Check its status before paying again.');
          }
          setPhase('pending');
        },
      });
      checkout.open();
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'Could not open checkout.');
      setPhase('idle');
      void mutate();
    }
  };

  const price = data?.plan && new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: data.plan.currency,
    minimumFractionDigits: 0,
  }).format(data.plan.amount / 100);

  return (
    <div className="flex w-full max-w-[960px] flex-col gap-4">
    <section className="w-full max-w-[460px] rounded-[20px] border border-newBorder bg-newBgColorInner p-[28px] text-newTextColor">
      <h1 className="text-[24px] font-semibold">Workspace billing</h1>
      {!data && <p className="mt-[12px]" role="status">{error?.message || 'Loading plan…'}</p>}
      {data?.plan && (
        <div className="mt-[20px] border-y border-newBorder py-[18px]">
          <p className="font-semibold">{data.plan.name}</p>
          <p className="mt-[8px]"><span className="text-[30px] font-semibold">{price}</span> for {data.plan.accessDays} days</p>
          <p className="mt-[4px] text-sm text-textItemBlur">One payment. Renew manually when access expires.</p>
        </div>
      )}
      {data?.accessUntil ? (
        <div className="mt-[20px]" role="status">
          <p>Access active until {new Date(data.accessUntil).toLocaleString()}.</p>
          {data.paymentId && <p className="mt-[6px] text-sm text-textItemBlur">Payment reference {data.paymentId}</p>}
        </div>
      ) : data && (
        <div className="mt-[20px]">
          {!data.canPay ? (
            <p>Ask a workspace admin to activate access.</p>
          ) : !data.checkoutAvailable ? (
            <p>Checkout is currently unavailable.</p>
          ) : phase === 'pending' ? (
            <p role="status">Waiting for Razorpay to confirm your payment.</p>
          ) : (
            <button
              type="button"
              onClick={pay}
              disabled={phase !== 'idle'}
              className="w-full rounded-[10px] bg-btnPrimary px-[16px] py-[12px] font-semibold text-white disabled:opacity-60"
            >
              {phase === 'idle' ? `Pay ${price} with Razorpay` : phase === 'verifying' ? 'Verifying payment…' : 'Opening checkout…'}
            </button>
          )}
          {message && <p className="mt-[12px] text-sm" role="status">{message}</p>}
          <button type="button" className="mt-[12px] text-sm underline" onClick={async () => {
            try {
              const status = data.canPay
                ? await mutate(billingResponse<BillingStatus>(await fetch('/billing/razorpay/refresh', { method: 'POST' })), { revalidate: false })
                : await mutate();
              if (!status?.accessUntil) {
                setPhase((current) => current === 'pending' ? 'idle' : current);
                setMessage('No active payment has been confirmed yet.');
              }
            } catch {
              setMessage('Could not check payment status. Please try again.');
            }
          }}>Refresh payment status</button>
        </div>
      )}
    </section>
      <RazorpayPaymentHistory revision={`${data?.accessUntil ?? ''}:${phase}`} />
    </div>
  );
}
