import { useState, type ReactNode } from 'react';
import clsx from 'clsx';

export const waFieldClass =
  'min-w-0 w-full rounded-[12px] border border-newBorder bg-newBgColor px-[14px] py-[10px] text-[13.5px] text-btnText placeholder:text-textItemBlur/60 outline-none transition-all duration-150 focus:border-[#10B981] focus:bg-newBgColorInner focus:ring-4 focus:ring-[#10B981]/10 disabled:opacity-50';

export const waPanelClass =
  'wa-enter rounded-[22px] border border-newBorder bg-newBgColorInner p-[22px] sm:p-[26px] shadow-[0_6px_24px_-12px_rgba(20,20,23,0.08)]';

export const waSubCardClass =
  'rounded-[16px] border border-newBorder bg-newBgColor/70 p-[16px] transition-all duration-200 hover:border-[#10B981]/35';

export const waSecondaryBtnClass =
  'inline-flex items-center justify-center gap-[7px] rounded-full border border-newBorder bg-newBgColorInner px-[16px] py-[9px] text-[13px] font-[600] text-btnText shadow-xs transition-all duration-150 hover:border-[#10B981]/45 hover:bg-newBgColor active:scale-[0.98] cursor-pointer disabled:pointer-events-none disabled:opacity-50';

export const waPrimaryBtnClass =
  'inline-flex items-center justify-center gap-[8px] rounded-full bg-gradient-to-r from-[#10B981] to-[#059669] px-[18px] py-[9.5px] text-[13px] font-[700] text-white shadow-[0_8px_20px_-6px_rgba(16,185,129,0.5)] transition-all duration-150 hover:brightness-105 active:scale-[0.98] cursor-pointer disabled:pointer-events-none disabled:opacity-50';

export const waBrandBtnClass =
  'inline-flex items-center justify-center gap-[8px] rounded-full bg-[#FF5B1F] px-[18px] py-[9.5px] text-[13px] font-[700] text-white shadow-[0_8px_20px_-6px_rgba(255,91,31,0.45)] transition-all duration-150 hover:bg-[#E84B14] active:scale-[0.98] cursor-pointer disabled:pointer-events-none disabled:opacity-50';

export function WaButton({
  children,
  onClick,
  disabled,
  submit = false,
  variant = 'secondary',
  className,
}: {
  children: ReactNode;
  onClick?: () => void;
  disabled?: boolean;
  submit?: boolean;
  variant?: 'secondary' | 'primary' | 'brand';
  className?: string;
}) {
  return (
    <button
      type={submit ? 'submit' : 'button'}
      className={clsx(
        variant === 'primary'
          ? waPrimaryBtnClass
          : variant === 'brand'
          ? waBrandBtnClass
          : waSecondaryBtnClass,
        className
      )}
      onClick={onClick}
      disabled={disabled}
    >
      {children}
    </button>
  );
}

export function WaField({
  label,
  hint,
  children,
}: {
  label: string;
  hint?: string;
  children: ReactNode;
}) {
  return (
    <label className="grid gap-[6px]">
      <span className="text-[11.5px] font-[700] uppercase tracking-[0.06em] text-textItemBlur">
        {label}
      </span>
      {children}
      {hint && <span className="text-[11.5px] text-textItemBlur/80">{hint}</span>}
    </label>
  );
}

export function WaBadge({
  children,
  tone = 'neutral',
  pulse = false,
}: {
  children: ReactNode;
  tone?: 'emerald' | 'amber' | 'rose' | 'brand' | 'neutral';
  pulse?: boolean;
}) {
  const toneClass = {
    emerald: 'bg-emerald-500/12 text-emerald-700 border-emerald-500/25',
    amber: 'bg-amber-500/12 text-amber-700 border-amber-500/25',
    rose: 'bg-rose-500/12 text-rose-700 border-rose-500/25',
    brand: 'bg-[#FF5B1F]/12 text-[#FF5B1F] border-[#FF5B1F]/25',
    neutral: 'bg-newBgColor text-textItemBlur border-newBorder',
  }[tone];

  return (
    <span
      className={clsx(
        'inline-flex items-center gap-[6px] rounded-full border px-[10px] py-[3px] text-[11px] font-[700]',
        toneClass
      )}
    >
      <span className={clsx('h-[6px] w-[6px] rounded-full bg-current', pulse && 'animate-pulse')} />
      {children}
    </span>
  );
}

export function WaFeedback({ loading, error }: { loading?: boolean; error?: string }) {
  if (error) {
    return (
      <div
        role="alert"
        className="wa-pop flex items-center gap-[10px] rounded-[14px] border border-rose-500/25 bg-rose-500/10 px-[16px] py-[12px] text-[13px] font-[600] text-rose-700"
      >
        <span className="h-[8px] w-[8px] shrink-0 rounded-full bg-rose-500" />
        <span>{error}</span>
      </div>
    );
  }
  if (loading) {
    return (
      <div
        role="status"
        className="flex items-center gap-[10px] rounded-[14px] border border-newBorder bg-newBgColorInner px-[16px] py-[12px] text-[13px] font-[500] text-textItemBlur"
      >
        <span className="h-[14px] w-[14px] animate-spin rounded-full border-2 border-[#10B981] border-t-transparent" />
        <span>Loading…</span>
      </div>
    );
  }
  return null;
}

export function CopyReadOnlyField({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState(false);

  const copy = () => {
    void navigator.clipboard?.writeText(value);
    setCopied(true);
    window.setTimeout(() => setCopied(false), 1800);
  };

  return (
    <div className="grid gap-[6px]">
      <span className="text-[11px] font-[700] uppercase tracking-[0.06em] text-textItemBlur">
        {label}
      </span>
      <div className="flex items-center gap-[8px]">
        <input
          className={waFieldClass + ' font-mono text-[12px]'}
          value={value}
          readOnly
          onFocus={(event) => event.target.select()}
        />
        <button
          type="button"
          onClick={copy}
          className={clsx(
            waSecondaryBtnClass,
            'shrink-0 px-[14px] py-[10px] text-[12px]',
            copied && 'border-emerald-500/40 text-emerald-700'
          )}
        >
          {copied ? 'Copied!' : 'Copy'}
        </button>
      </div>
    </div>
  );
}
