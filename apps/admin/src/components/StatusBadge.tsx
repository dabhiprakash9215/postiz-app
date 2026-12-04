import { cn } from '@/lib/utils';

type BadgeTone = 'success' | 'warning' | 'danger' | 'neutral' | 'brand' | 'info';

const TONE_MAP: Record<BadgeTone, string> = {
  success: 'bg-emerald-500/10 text-emerald-700 border-emerald-500/20',
  warning: 'bg-amber-500/10 text-amber-700 border-amber-500/20',
  danger: 'bg-rose-500/10 text-rose-700 border-rose-500/20',
  neutral: 'bg-canvas text-muted border-line',
  brand: 'bg-brand/10 text-brand border-brand/20',
  info: 'bg-blue-500/10 text-blue-700 border-blue-500/20',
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
        'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-bold',
        TONE_MAP[tone]
      )}
    >
      {dot && <span className="h-1.5 w-1.5 rounded-full bg-current" />}
      {children}
    </span>
  );
}
