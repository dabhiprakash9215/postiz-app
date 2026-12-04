import { CreditCard, DollarSign, Receipt, TrendingUp } from 'lucide-react';
import { toast } from 'sonner';
import { PageHeader } from '@/components/PageHeader';
import { StatCard } from '@/components/StatCard';
import { StatusBadge } from '@/components/StatusBadge';
import { MOCK_INVOICES } from '@/data/mockAdminData';

export default function BillingPage() {
  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader
        badge="Revenue"
        title="Subscriptions & Billing"
        description="Track recurring revenue, subscription plans, and recent workspace invoices."
        actions={
          <button
            type="button"
            onClick={() => toast.success('Synced Stripe & billing ledger preview')}
            className="rounded-full bg-brand px-4 py-2 text-xs font-bold text-white hover:bg-brand-hover"
          >
            Sync Billing Ledger
          </button>
        }
      />

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard label="Monthly Recurring (MRR)" value="$42,900" delta="+15.6%" icon={DollarSign} tone="emerald" />
        <StatCard label="Annual Run Rate (ARR)" value="$514.8K" delta="+21.0%" icon={TrendingUp} tone="brand" />
        <StatCard label="Active Subscriptions" value="1,284" delta="+9.3%" icon={CreditCard} tone="blue" />
        <StatCard label="Paid Invoices (30d)" value="99.1%" delta="+0.4%" icon={Receipt} tone="emerald" />
      </div>

      <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-xs">
        <div className="border-b border-line px-5 py-4">
          <h2 className="text-sm font-bold text-ink">Recent Workspace Invoices</h2>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-line bg-canvas text-[11px] font-bold uppercase tracking-wider text-muted">
                <th className="px-5 py-3">Invoice</th>
                <th className="px-5 py-3">Workspace</th>
                <th className="px-5 py-3">Plan</th>
                <th className="px-5 py-3">Amount</th>
                <th className="px-5 py-3">Status</th>
                <th className="px-5 py-3 text-right">Date</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {MOCK_INVOICES.map((inv) => (
                <tr key={inv.id} className="hover:bg-canvas/60">
                  <td className="px-5 py-3.5 font-mono text-xs font-bold text-ink">{inv.id}</td>
                  <td className="px-5 py-3.5">
                    <div className="text-xs font-bold text-ink">{inv.workspace}</div>
                    <div className="text-[11px] text-muted">{inv.email}</div>
                  </td>
                  <td className="px-5 py-3.5">
                    <StatusBadge tone="brand">{inv.plan}</StatusBadge>
                  </td>
                  <td className="px-5 py-3.5 text-xs font-extrabold text-ink">{inv.amount}</td>
                  <td className="px-5 py-3.5">
                    <StatusBadge
                      dot
                      tone={
                        inv.status === 'Paid'
                          ? 'success'
                          : inv.status === 'Pending'
                          ? 'warning'
                          : 'neutral'
                      }
                    >
                      {inv.status}
                    </StatusBadge>
                  </td>
                  <td className="px-5 py-3.5 text-right text-xs text-muted">{inv.date}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
