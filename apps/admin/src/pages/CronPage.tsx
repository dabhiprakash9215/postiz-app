import { useEffect, useRef, useState } from 'react';
import { FileText, Pause, Play, RefreshCw } from 'lucide-react';
import { toast } from 'sonner';
import { buttonClass, DataTable, fieldClass, Pagination, panelClass, primaryButtonClass, QueryState } from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { api, getApiErrorMessage } from '@/lib/api';
import { formatDate, type Page, useConsoleQuery } from '@/lib/console';
import { queryClient } from '@/lib/queryClient';

type Run = {
  id: string;
  task: string;
  trigger: 'manual' | 'scheduled';
  status: 'running' | 'succeeded' | 'failed' | 'interrupted';
  exitCode: number | null;
  startedAt: string;
  finishedAt: string | null;
};

type Task = {
  id: string;
  name: string;
  worker: 'backend' | 'orchestrator';
  workerOnline: boolean;
  workerLastSeenAt: string | null;
  enabled: boolean;
  available: boolean;
  cadence: string;
  cadences: Record<string, string>;
  expression: string;
  nextAt: string | null;
  requestedAt: string | null;
  requiresConfirmation: boolean;
  lastRun: Run | null;
};

const workerNames = { backend: 'Laravel backend', orchestrator: 'Laravel orchestrator' };

function RunStatus({ status }: { status: Run['status'] }) {
  const tone = { running: 'info', succeeded: 'success', failed: 'danger', interrupted: 'warning' } as const;
  return <StatusBadge tone={tone[status]}><span className="capitalize">{status}</span></StatusBadge>;
}

function RunLog({ run, name, onClose }: { run: Run; name: string; onClose: () => void }) {
  const panel = useRef<HTMLElement>(null);
  const log = useConsoleQuery<{
    run: Run;
    captured: boolean;
    output: string;
    withheldLines: number;
    truncated: boolean;
    exceptionType: string | null;
  }>('cron/runs/' + encodeURIComponent(run.id) + '/log', undefined, run.status === 'running' ? 5_000 : undefined);

  useEffect(() => {
    panel.current?.focus();
    panel.current?.scrollIntoView({ block: 'nearest' });
  }, [run.id]);

  const detail = log.data;

  return <section ref={panel} tabIndex={-1} aria-label="Scheduled task run log" className={panelClass + ' space-y-3 p-5'}>
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h3 className="font-bold">{name} log</h3>
        <p className="text-sm text-muted">{formatDate(run.startedAt)} · {run.trigger} run</p>
      </div>
      <div className="flex items-center gap-2">
        <RunStatus status={detail?.run.status ?? run.status} />
        <button className={buttonClass} onClick={onClose}>Close log</button>
      </div>
    </div>
    <QueryState query={log}>
      {detail && <>
        {detail.exceptionType && <p className="text-sm text-rose-600">Exception {detail.exceptionType}</p>}
        {detail.output ? <pre tabIndex={0} aria-label="Captured console output"
          className="max-h-72 overflow-auto whitespace-pre-wrap break-words rounded-xl border border-line bg-canvas p-4 text-xs text-ink">{detail.output}</pre>
          : <p className="text-sm text-muted">{detail.run.status === 'running' ? 'Output is available after the run finishes.'
            : detail.captured ? 'This run produced no displayable console output.' : 'No console output was saved for this run.'}</p>}
        {detail.withheldLines > 0 && <p className="text-xs text-muted">
          {detail.withheldLines} {detail.withheldLines === 1 ? 'line was' : 'lines were'} withheld from the console log.
        </p>}
        {detail.truncated && <p className="text-xs text-muted">Output reached the 8 KiB capture limit.</p>}
      </>}
    </QueryState>
  </section>;
}

export default function CronPage() {
  const tasks = useConsoleQuery<{ items: Task[]; timezone: string }>('cron', undefined, 15_000);
  const [worker, setWorker] = useState('');
  const [historyTask, setHistoryTask] = useState('');
  const [page, setPage] = useState(1);
  const [busy, setBusy] = useState('');
  const [confirmation, setConfirmation] = useState<Task>();
  const [viewing, setViewing] = useState<Run>();
  const history = useConsoleQuery<Page<Run>>('cron/runs', { task: historyTask, page }, 15_000);
  const items = tasks.data?.items ?? [];
  const names = new Map(items.map((job) => [job.id, job.name]));

  async function change(task: Task, action: 'resume' | 'pause' | 'cadence' | 'run' | 'cancel', cadence?: string) {
    setBusy(task.id);
    const path = '/console/cron/' + encodeURIComponent(task.id);
    try {
      if (action === 'run') await api.post(path + '/run', task.requiresConfirmation ? { confirm: true } : {});
      else if (action === 'cancel') await api.delete(path + '/run');
      else await api.patch(path, action === 'cadence' ? { cadence } : { enabled: action === 'resume' });
      setConfirmation(undefined);
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: ['console', 'cron'] }),
        queryClient.invalidateQueries({ queryKey: ['console', 'cron/runs'] }),
      ]);
      toast.success({
        resume: 'Task resumed', pause: 'Task paused', cadence: 'Schedule updated',
        run: 'Run queued for the scheduler', cancel: 'Waiting request cancelled',
      }[action]);
    } catch (error) { toast.error(getApiErrorMessage(error, 'Could not update the scheduled task')); }
    finally { setBusy(''); }
  }

  function showHistory(task: string) {
    setHistoryTask(task);
    setPage(1);
    setViewing(undefined);
  }

  return <div className="space-y-6">
    <PageHeader badge="Scheduler" title="Cron Management" description="Manage Laravel scheduled jobs. Pausing a task lets its current run finish."
      actions={<button className={buttonClass} disabled={tasks.isFetching || history.isFetching} onClick={() => void Promise.all([tasks.refetch(), history.refetch()])}>
        <RefreshCw size={16} /> Refresh
      </button>} />

    <QueryState query={tasks}>
      <div className="grid gap-3 sm:grid-cols-2">
        {(Object.keys(workerNames) as Task['worker'][]).map((key) => {
          const task = items.find((item) => item.worker === key);
          return <div className={panelClass + ' flex items-center justify-between gap-3 p-4'} key={key}>
            <div><h2 className="text-sm font-semibold">{workerNames[key]}</h2>
              <p className="mt-1 text-xs text-muted">Last heartbeat {formatDate(task?.workerLastSeenAt ?? null)}</p>
            </div>
            <StatusBadge tone={task?.workerOnline ? 'success' : 'warning'} dot>{task?.workerOnline ? 'Online' : 'No recent heartbeat'}</StatusBadge>
          </div>;
        })}
      </div>
      <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
        <select className={fieldClass + ' max-w-64'} aria-label="Filter by cron worker" value={worker} onChange={(event) => setWorker(event.target.value)}>
          <option value="">All workers</option><option value="backend">Laravel backend</option><option value="orchestrator">Laravel orchestrator</option>
        </select>
        <p className="text-xs text-muted">Scheduler timezone {tasks.data?.timezone}</p>
      </div>

      {confirmation && <section className={panelClass + ' mt-4 flex flex-wrap items-center justify-between gap-3 p-4'} aria-label="Confirm workflow history pruning">
        <div><strong className="text-sm">Queue expired workflow history cleanup?</strong>
          <p className="text-xs text-muted">The configured retention policy determines which finished records are deleted.</p></div>
        <div className="flex gap-2">
          <button className={buttonClass} disabled={Boolean(busy)} onClick={() => setConfirmation(undefined)}>Back</button>
          <button className={primaryButtonClass} disabled={Boolean(busy)} onClick={() => void change(confirmation, 'run')}>Confirm cleanup</button>
        </div>
      </section>}

      <div className="mt-3">
        <DataTable columns={['Scheduled task', 'Schedule', 'Last run', 'Controls']} empty="No scheduled tasks match this worker."
          rows={items.filter((job) => !worker || job.worker === worker).map((job) => ({
            id: job.id,
            cells: [
              <div className="min-w-40">
                <strong>{job.name}</strong>
                <div className="my-1 text-xs text-muted">{workerNames[job.worker]}</div>
                <StatusBadge tone={!job.available ? 'neutral' : job.enabled ? 'success' : 'warning'}>
                  {!job.available ? 'Disabled by deployment' : job.enabled ? 'Enabled' : 'Paused'}
                </StatusBadge>
              </div>,
              <div className="min-w-44">
                <select className={fieldClass} aria-label={job.name + ' schedule'} value={job.cadence} disabled={Boolean(busy) || !job.available}
                  onChange={(event) => void change(job, 'cadence', event.target.value)}>
                  {Object.entries(job.cadences).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </select>
                <div className="mt-2 text-xs text-muted">Next {formatDate(job.nextAt)}</div>
              </div>,
              <div className="min-w-36">
                {job.lastRun ? <><RunStatus status={job.lastRun.status} />
                  <div className="mt-1 text-xs text-muted">{formatDate(job.lastRun.startedAt)}</div></>
                  : <span className="text-sm text-muted">No runs recorded</span>}
                {job.lastRun && <button className="mt-1 inline-flex items-center gap-1 text-xs font-semibold text-brand hover:underline"
                  onClick={() => setViewing(job.lastRun ?? undefined)}><FileText size={13} /> View log</button>}
                {job.requestedAt && <div className="mt-1 text-xs font-semibold text-brand">Manual run queued</div>}
              </div>,
              <div className="flex min-w-48 flex-wrap gap-2">
                <button className={buttonClass} disabled={Boolean(busy) || !job.available} onClick={() => void change(job, job.enabled ? 'pause' : 'resume')}>
                  {job.enabled ? <Pause size={14} /> : <Play size={14} />} {job.enabled ? 'Pause' : 'Resume'}
                </button>
                {job.requestedAt
                  ? <button className={buttonClass} disabled={Boolean(busy)} onClick={() => void change(job, 'cancel')}>Cancel request</button>
                  : <button className={buttonClass} disabled={Boolean(busy) || !job.enabled || !job.available}
                    onClick={() => job.requiresConfirmation ? setConfirmation(job) : void change(job, 'run')}>Run now</button>}
              </div>,
            ],
          }))} />
      </div>
    </QueryState>

    <section className="space-y-3" aria-label="Cron run history">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h2 className="text-lg font-bold">Run history</h2>
        <select className={fieldClass + ' max-w-72'} aria-label="Filter run history" value={historyTask} onChange={(event) => showHistory(event.target.value)}>
          <option value="">All scheduled tasks</option>
          {items.map((job) => <option value={job.id} key={job.id}>{job.name}</option>)}
        </select>
      </div>
      {viewing && <RunLog run={viewing} name={names.get(viewing.task) ?? viewing.task} onClose={() => setViewing(undefined)} />}
      <QueryState query={history}>
        <DataTable columns={['Task', 'Trigger', 'Result', 'Started', 'Finished', 'Output']} empty="No runs have been recorded."
          rows={(history.data?.items ?? []).map((run) => ({
            id: run.id,
            cells: [names.get(run.task) ?? run.task, <span className="capitalize">{run.trigger}</span>,
              <div><RunStatus status={run.status} />{run.exitCode !== null && run.exitCode !== 0 && <div className="mt-1 text-xs text-muted">Exit code {run.exitCode}</div>}</div>,
              formatDate(run.startedAt), formatDate(run.finishedAt),
              <button className={buttonClass} onClick={() => setViewing(run)}><FileText size={14} /> View log</button>],
          }))} />
        {history.data && <Pagination page={history.data.page} pages={history.data.pages} onChange={setPage} />}
      </QueryState>
    </section>
  </div>;
}
