import { useState } from 'react';
import { RefreshCw } from 'lucide-react';
import { toast } from 'sonner';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { MOCK_CHANNELS } from '@/data/mockAdminData';
import { cn } from '@/lib/utils';

const PROVIDERS = ['All', 'Facebook', 'Instagram', 'LinkedIn', 'X', 'YouTube', 'TikTok'] as const;

const PROVIDER_COLORS: Record<string, string> = {
  Facebook: 'bg-[#1877F2] text-white',
  Instagram: 'bg-[#E4405F] text-white',
  LinkedIn: 'bg-[#0A66C2] text-white',
  X: 'bg-[#141417] text-white',
  YouTube: 'bg-[#FF0000] text-white',
  TikTok: 'bg-[#111111] text-white',
};

export default function ChannelsPage() {
  const [provider, setProvider] = useState<string>('All');

  const rows = MOCK_CHANNELS.filter(
    (c) => provider === 'All' || c.provider === provider
  );

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader
        badge="Integrations"
        title="Connected Social Channels"
        description="Monitor OAuth token health and publishing readiness across Meta, LinkedIn, X, YouTube, and TikTok."
        actions={
          <button
            type="button"
            onClick={() => toast.success('Verified OAuth health across 7 sample channels')}
            className="inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-4 py-2 text-xs font-bold text-ink hover:border-brand/40"
          >
            <RefreshCw className="h-3.5 w-3.5" />
            Sync Token Health
          </button>
        }
      />

      <div className="flex flex-wrap gap-2">
        {PROVIDERS.map((item) => (
          <button
            key={item}
            type="button"
            onClick={() => setProvider(item)}
            className={cn(
              'rounded-full border px-4 py-1.5 text-xs font-bold transition-colors',
              provider === item
                ? 'border-brand bg-brand text-white'
                : 'border-line bg-surface text-muted hover:text-ink'
            )}
          >
            {item}
          </button>
        ))}
      </div>

      <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
        {rows.map((channel) => (
          <div
            key={channel.id}
            className="flex flex-col justify-between rounded-2xl border border-line bg-surface p-5 shadow-xs transition-all hover:border-brand/30 hover:shadow-md"
          >
            <div className="flex items-start justify-between gap-3">
              <div className="flex items-center gap-3">
                <span
                  className={cn(
                    'flex h-10 w-10 items-center justify-center rounded-xl text-xs font-extrabold',
                    PROVIDER_COLORS[channel.provider] || 'bg-ink text-white'
                  )}
                >
                  {channel.provider.slice(0, 2).toUpperCase()}
                </span>
                <div>
                  <h3 className="text-sm font-bold text-ink">{channel.pageName}</h3>
                  <p className="text-xs text-muted">{channel.workspace}</p>
                </div>
              </div>
              <StatusBadge
                dot
                tone={
                  channel.tokenStatus === 'Healthy'
                    ? 'success'
                    : channel.tokenStatus === 'Expiring Soon'
                    ? 'warning'
                    : 'danger'
                }
              >
                {channel.tokenStatus}
              </StatusBadge>
            </div>

            <div className="mt-5 grid grid-cols-2 gap-3 border-t border-line pt-4 text-xs">
              <div>
                <span className="text-muted">Audience</span>
                <div className="mt-0.5 font-extrabold text-ink">{channel.followers}</div>
              </div>
              <div className="text-right">
                <span className="text-muted">Last Post</span>
                <div className="mt-0.5 font-semibold text-ink">{channel.lastPublished}</div>
              </div>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}
