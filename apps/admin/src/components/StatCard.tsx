import type { LucideIcon } from 'lucide-react';
import { cn } from '@/lib/utils';

interface StatCardProps {
  label: string;
  value: string | number;
  delta?: string;
  hint?: string;
  icon: LucideIcon;
  tone?: 'default' | 'brand' | 'emerald' | 'rose' | 'blue';
}

const TONE_CLASSES: Record<NonNullable<StatCardProps['tone']>, string> = {
  default: 'bg-canvas text-ink border-line',
  brand: 'bg-brand/10 text-brand border-brand/20',
  emerald: 'bg-emerald-500/10 text-emerald-600 border-emerald-500/20',
  rose: 'bg-rose-500/10 text-rose-600 border-rose-500/20',
  blue: 'bg-blue-500/10 text-blue-600 border-blue-500/20',
};

export function StatCard({
  label,
  value,
  delta,
  hint,
  icon: Icon,
  tone = 'default',
}: StatCardProps) {
  const isNegative = delta?.startsWith('-');

  return (
    <div className="group rounded-2xl border border-line bg-surface p-5 shadow-xs transition-all hover:-translate-y-0.5 hover:border-brand/30 hover:shadow-md">
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <p className="text-[11px] font-bold uppercase tracking-wider text-muted">
            {label}
          </p>
          <div className="mt-2 flex items-baseline gap-2">
            <p className="text-2xl font-extrabold tracking-tight text-ink">{value}</p>
            {delta && (
              <span
                className={cn(
                  'rounded-full px-2 py-0.5 text-[11px] font-bold',
                  isNegative
                    ? 'bg-emerald-500/10 text-emerald-600'
                    : 'bg-emerald-500/10 text-emerald-600'
                )}
              >
                {delta}
              </span>
            )}
          </div>
        </div>
        <div
          className={cn(
            'flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border transition-transform group-hover:scale-105',
            TONE_CLASSES[tone]
          )}
        >
          <Icon className="h-5 w-5" />
        </div>
      </div>
      {hint && <p className="mt-3 text-xs text-muted">{hint}</p>}
    </div>
  );
}
