import { cn } from '@/lib/utils';

type BadgeTone = 'success' | 'warning' | 'danger' | 'neutral' | 'brand' | 'info';

const TONE_MAP: Record<BadgeTone, string> = {
  success: 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 ring-emerald-500/25',
  warning: 'bg-amber-500/10 text-amber-700 dark:text-amber-300 ring-amber-500/25',
  danger: 'bg-rose-500/10 text-rose-700 dark:text-rose-300 ring-rose-500/25',
  neutral: 'bg-canvas text-muted ring-line',
  brand: 'bg-brand/10 text-brand ring-brand/25',
  info: 'bg-sky-500/10 text-sky-700 dark:text-sky-300 ring-sky-500/25',
};

export function StatusBadge({
  children,
  tone = 'neutral',
  dot = false,
}: {
  children: React.ReactNode;
  tone?: BadgeTone;
  dot?: boolean;
}) {
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-bold ring-1 ring-inset',
        TONE_MAP[tone]
      )}
    >
      {dot && <span className="h-1.5 w-1.5 rounded-full bg-current" />}
      {children}
    </span>
  );
}
