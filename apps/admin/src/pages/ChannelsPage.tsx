import { useState } from 'react';
import { RefreshCw, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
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
import { api, getApiErrorMessage } from '@/lib/api';
import { formatDate, type Page, useConsoleQuery } from '@/lib/console';
import { cn } from '@/lib/utils';

interface Channel {
  id: string;
  provider: string;
  name: string | null;
  handle: string | null;
  workspace: string | null;
  expiresAt: string | null;
  updatedAt: string | null;
  status: string;
  liveCheck: boolean;
}

interface WhatsAppChannel {
  id: string;
  display_number: string;
  label: string | null;
  enabled: boolean;
  last_event_at: string | null;
  waba_id: string;
  account: string;
  verified_at: string | null;
  workspace: string;
  failures: number;
  queued: number;
}

function WhatsAppChannels() {
  const [page, setPage] = useState(1);
  const query = useConsoleQuery<Page<WhatsAppChannel>>('whatsapp/channels', { page });
  return (
    <section className="space-y-4 pt-2">
      <PageHeader
        badge="Messaging"
        title="WhatsApp Business"
        description="Monitor connected numbers, webhook activity, recent send failures, and campaign backlog."
        actions={
          <button
            className={buttonClass}
            disabled={query.isFetching}
            onClick={() => void query.refetch()}
          >
            <RefreshCw size={14} className={cn(query.isFetching && 'animate-spin')} /> Refresh
            WhatsApp
          </button>
        }
      />
      <QueryState query={query}>
        {query.data && (
          <>
            <DataTable
              columns={[
                'Number',
                'Business account',
                'Workspace',
                'Connection',
                'Last webhook',
                'Failures (24h)',
                'Queued',
              ]}
              empty="No WhatsApp numbers connected."
              rows={query.data.items.map((row) => ({
                id: row.id,
                cells: [
                  <div>
                    <strong className="text-ink">{row.label || row.display_number}</strong>
                    {row.label && <p className="text-xs text-muted">{row.display_number}</p>}
                  </div>,
                  <div>
                    <span className="font-medium text-ink">{row.account}</span>
                    <p className="font-mono text-[11px] text-muted">{row.waba_id}</p>
                  </div>,
                  row.workspace,
                  <StatusBadge
                    dot
                    tone={row.enabled && (row.verified_at || row.last_event_at) ? 'success' : 'warning'}
                  >
                    {row.enabled
                      ? row.verified_at || row.last_event_at
                        ? 'Webhook verified'
                        : 'Setup required'
                      : 'Disconnected'}
                  </StatusBadge>,
                  <span className="text-xs text-muted">{formatDate(row.last_event_at)}</span>,
                  <span className="font-bold tabular-nums">{row.failures}</span>,
                  <span className="font-bold tabular-nums">{row.queued}</span>,
                ],
              }))}
            />
            <Pagination page={query.data.page} pages={query.data.pages} onChange={setPage} />
          </>
        )}
      </QueryState>
    </section>
  );
}

export default function ChannelsPage() {
  const [provider, setProvider] = useState('');
  const [page, setPage] = useState(1);
  const [checking, setChecking] = useState<string>();
  const query = useConsoleQuery<Page<Channel>>('channels', { provider, page });
  const data = query.data;

  async function verify(id: string) {
    setChecking(id);
    try {
      const result = await api.post<{ verified: boolean }>(
        '/console/channels/' + encodeURIComponent(id) + '/authorization-check'
      );
      if (result.data.verified) toast.success('Twitch authorization verified');
      else toast.error('Twitch did not confirm this authorization');
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Could not verify authorization'));
    } finally {
      setChecking(undefined);
    }
  }

  return (
    <div className="space-y-8">
      <div className="space-y-5">
        <PageHeader
          badge="Integrations"
          title="Connected Social Channels"
          description="Review stored connection status, reconnect requirements, and OAuth expiry."
          actions={
            <button
              className={buttonClass}
              disabled={query.isFetching}
              onClick={() => void query.refetch()}
            >
              <RefreshCw size={14} className={cn(query.isFetching && 'animate-spin')} /> Refresh
              health
            </button>
          }
        />

        <div className={panelClass + ' flex flex-wrap items-center justify-between gap-3 p-4'}>
          <select
            aria-label="Platform"
            className={fieldClass + ' max-w-56 font-semibold'}
            value={provider}
            onChange={(event) => {
              setProvider(event.target.value);
              setPage(1);
            }}
          >
            <option value="">All platforms</option>
            {[...new Set([...(data?.providers ?? []), ...(provider ? [provider] : [])])].map(
              (value) => (
                <option key={value}>{value}</option>
              )
            )}
          </select>
          <span className="text-xs font-medium text-muted">
            OAuth tokens &amp; authorization verification
          </span>
        </div>

        <QueryState query={query}>
          {data && (
            <>
              <DataTable
                columns={[
                  'Channel',
                  'Provider',
                  'Workspace',
                  'Connection',
                  'OAuth expiry',
                  'Updated',
                  'Live check',
                ]}
                empty="No channels match this platform."
                rows={data.items.map((row) => ({
                  id: row.id,
                  cells: [
                    <div>
                      <strong className="text-ink">
                        {row.name || row.handle || 'Unnamed channel'}
                      </strong>
                      <p className="text-xs text-muted">{row.handle}</p>
                    </div>,
                    <StatusBadge tone="neutral">{row.provider}</StatusBadge>,
                    <span className="font-medium text-ink">{row.workspace ?? '—'}</span>,
                    <StatusBadge dot tone={row.status === 'Connected' ? 'success' : 'warning'}>
                      {row.status}
                    </StatusBadge>,
                    <span className="text-xs text-muted">{formatDate(row.expiresAt)}</span>,
                    <span className="text-xs text-muted">{formatDate(row.updatedAt)}</span>,
                    row.liveCheck ? (
                      <button
                        className={buttonClass}
                        disabled={checking !== undefined}
                        onClick={() => void verify(row.id)}
                      >
                        <ShieldCheck size={13} />
                        {checking === row.id ? 'Checking…' : 'Verify'}
                      </button>
                    ) : (
                      <span className="text-muted">—</span>
                    ),
                  ],
                }))}
              />
              <Pagination page={data.page} pages={data.pages} onChange={setPage} />
            </>
          )}
        </QueryState>
      </div>

      <WhatsAppChannels />
    </div>
  );
}
