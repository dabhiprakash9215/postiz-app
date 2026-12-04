import type { ReactNode } from 'react';

export function PageHeader({
  badge,
  title,
  description,
  actions,
}: {
  badge?: string;
  title: string;
  description: string;
  actions?: ReactNode;
}) {
  return (
    <div className="flex flex-col gap-4 border-b border-line/70 pb-5 sm:flex-row sm:items-end sm:justify-between">
      <div className="space-y-1.5">
        {badge && (
          <div className="inline-flex items-center gap-1.5 rounded-full border border-brand/20 bg-brand/10 px-2.5 py-0.5 text-[10.5px] font-bold uppercase tracking-[0.08em] text-brand">
            <span className="h-1.5 w-1.5 rounded-full bg-brand" />
            {badge}
          </div>
        )}
        <h1 className="text-2xl font-extrabold tracking-[-0.025em] text-ink sm:text-[28px] sm:leading-tight">
          {title}
        </h1>
        <p className="max-w-2xl text-sm text-muted">{description}</p>
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2.5 shrink-0">{actions}</div>}
    </div>
  );
}
