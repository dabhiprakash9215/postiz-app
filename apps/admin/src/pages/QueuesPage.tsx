import { useState } from 'react';
import { Activity, CheckCircle2, Clock, RefreshCw } from 'lucide-react';
import { toast } from 'sonner';
import { PageHeader } from '@/components/PageHeader';
import { StatCard } from '@/components/StatCard';
import { StatusBadge } from '@/components/StatusBadge';
import { MOCK_QUEUE_JOBS } from '@/data/mockAdminData';
import { cn } from '@/lib/utils';

const QUEUES = ['all', 'publish', 'sync', 'analytics', 'media'] as const;

export default function QueuesPage() {
  const [queueFilter, setQueueFilter] = useState<string>('all');

  const jobs = MOCK_QUEUE_JOBS.filter(
    (j) => queueFilter === 'all' || j.queue === queueFilter
  );

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader
        badge="Orchestrator"
        title="Queue Monitor"
        description="Track scheduled publishing, media processing, and token-sync worker queues."
        actions={
          <button
            type="button"
            onClick={() => toast.success('Queue metrics refreshed')}
            className="inline-flex items-center gap-1.5 rounded-full border border-line bg-surface px-4 py-2 text-xs font-bold text-ink hover:border-brand/40"
          >
            <RefreshCw className="h-3.5 w-3.5" />
            Refresh Queues
          </button>
        }
      />

      <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
        <StatCard label="Cron Cadence" value="Every 60s" icon={Clock} tone="brand" hint="Active orchestrator loop" />
        <StatCard label="Active Workers" value="4 Healthy" icon={Activity} tone="emerald" hint="publish · sync · analytics · media" />
        <StatCard label="Success Throughput" value="99.6%" icon={CheckCircle2} tone="emerald" hint="Avg dispatch time 640ms" />
      </div>

      <div className="flex flex-wrap gap-2">
        {QUEUES.map((name) => (
          <button
            key={name}
            type="button"
            onClick={() => setQueueFilter(name)}
            className={cn(
              'rounded-full border px-4 py-1.5 text-xs font-bold capitalize transition-colors',
              queueFilter === name
                ? 'border-brand bg-brand text-white'
                : 'border-line bg-surface text-muted hover:text-ink'
            )}
          >
            {name}
          </button>
        ))}
      </div>

      <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-xs">
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-line bg-canvas text-[11px] font-bold uppercase tracking-wider text-muted">
                <th className="px-5 py-3.5">Job ID</th>
                <th className="px-5 py-3.5">Queue / Type</th>
                <th className="px-5 py-3.5">Target</th>
                <th className="px-5 py-3.5">Status</th>
                <th className="px-5 py-3.5">Duration</th>
                <th className="px-5 py-3.5 text-right">Dispatched</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {jobs.map((job) => (
                <tr key={job.id} className="hover:bg-canvas/60">
                  <td className="px-5 py-3.5 font-mono text-xs text-muted">{job.id}</td>
                  <td className="px-5 py-3.5">
                    <div className="text-xs font-bold text-ink">{job.type}</div>
                    <div className="text-[11px] capitalize text-muted">Queue: {job.queue}</div>
                  </td>
                  <td className="px-5 py-3.5 text-xs font-medium text-ink">{job.target}</td>
                  <td className="px-5 py-3.5">
                    <StatusBadge
                      dot
                      tone={
                        job.status === 'Completed'
                          ? 'success'
                          : job.status === 'Running'
                          ? 'info'
                          : job.status === 'Retrying'
                          ? 'warning'
                          : 'neutral'
                      }
                    >
                      {job.status}
                    </StatusBadge>
                  </td>
                  <td className="px-5 py-3.5 font-mono text-xs text-ink">{job.duration}</td>
                  <td className="px-5 py-3.5 text-right text-xs text-muted">{job.createdAt}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
