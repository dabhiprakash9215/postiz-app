import { useState } from 'react';
import { Activity, RefreshCw } from 'lucide-react';
import {
  buttonClass,
  DataTable,
  fieldClass,
  panelClass,
  QueryState,
} from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatCard } from '@/components/StatCard';
import { StatusBadge } from '@/components/StatusBadge';
import { formatDate, useConsoleQuery, useConsoleSettings } from '@/lib/console';
import { cn } from '@/lib/utils';

interface QueueData {
  counts: Record<string, number>;
  items: {
    id: string;
    type: string;
    status: string;
    attempts: number;
    availableAt: string | null;
    updatedAt: string | null;
  }[];
}

export default function QueuesPage() {
  const [queue, setQueue] = useState('all');
  const settings = useConsoleSettings();
  const query = useConsoleQuery<QueueData>(
    'queues',
    { queue },
    (settings.data?.settings.refreshIntervalSec ?? 30) * 1000
  );
  const data = query.data;

  return (
    <div className="space-y-6">
      <PageHeader
        badge="Workers"
        title="Queue Monitor"
        description="Job counts and the 50 most recently updated jobs."
        actions={
          <button
            className={buttonClass}
            disabled={query.isFetching}
            onClick={() => void query.refetch()}
          >
            <RefreshCw size={14} className={cn(query.isFetching && 'animate-spin')} /> Refresh
          </button>
        }
      />

      <div className={panelClass + ' flex flex-wrap items-center justify-between gap-3 p-4'}>
        <select
          aria-label="Queue"
          className={fieldClass + ' max-w-52 font-semibold capitalize'}
          value={queue}
          onChange={(event) => setQueue(event.target.value)}
        >
          {['all', 'publish', 'sync', 'analytics', 'media'].map((item) => (
            <option key={item} value={item}>
              {item === 'all' ? 'All queues' : item}
            </option>
          ))}
        </select>
        <span className="text-xs font-medium text-muted">
          Auto-refresh every {settings.data?.settings.refreshIntervalSec ?? 30}s
        </span>
      </div>

      <QueryState query={query}>
        {data && (
          <>
            <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
              {Object.entries(data.counts).map(([label, value]) => (
                <StatCard
                  key={label}
                  label={label}
                  value={value.toLocaleString()}
                  icon={Activity}
                  tone={label === 'failed' ? 'rose' : 'brand'}
                />
              ))}
            </div>
            <DataTable
              columns={['Job', 'Status', 'Attempts', 'Available', 'Updated']}
              empty="No jobs in this queue."
              rows={data.items.map((row) => ({
                id: row.type + row.id,
                cells: [
                  <div>
                    <strong className="text-ink">{row.type}</strong>
                    <div className="font-mono text-[11px] text-muted">{row.id}</div>
                  </div>,
                  <StatusBadge dot tone={row.status === 'failed' ? 'danger' : 'neutral'}>
                    {row.status}
                  </StatusBadge>,
                  <span className="font-bold tabular-nums">{row.attempts}</span>,
                  <span className="text-xs text-muted">{formatDate(row.availableAt)}</span>,
                  <span className="text-xs text-muted">{formatDate(row.updatedAt)}</span>,
                ],
              }))}
            />
          </>
        )}
      </QueryState>
    </div>
  );
}
