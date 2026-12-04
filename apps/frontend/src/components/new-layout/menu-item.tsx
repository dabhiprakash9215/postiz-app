import { FC, ReactNode } from 'react';
import { useLocation, Link } from 'react-router-dom';
import clsx from 'clsx';

export const MenuItem: FC<{
  label: string;
  icon: ReactNode;
  path: string;
  onClick?: () => void;
  disabled?: boolean;
}> = ({ label, icon, path, onClick, disabled = false }) => {
  const { pathname: currentPath } = useLocation();
  const isActive = !disabled && currentPath.indexOf(path) === 0;

  const className = clsx(
    'group w-full h-[42px] px-[14px] gap-[12px] flex flex-row font-[600] text-[13.5px] items-center justify-start rounded-[12px] transition-all duration-150',
    disabled
      ? 'opacity-45 cursor-not-allowed text-textItemBlur select-none'
      : isActive
      ? 'text-textItemFocused bg-boxFocused shadow-[inset_0_0_0_1px_rgba(255,91,31,0.12)]'
      : 'text-textItemBlur hover:text-btnText hover:bg-boxHover'
  );

  const inner = (
    <>
      <div
        className={clsx(
          'w-[20px] h-[20px] flex items-center justify-center shrink-0',
          !disabled && 'transition-transform group-hover:scale-105'
        )}
      >
        {icon}
      </div>
      <div className="flex-1 text-start truncate leading-[1.2]">{label}</div>
      {disabled && (
        <svg
          width="13"
          height="13"
          viewBox="0 0 24 24"
          fill="none"
          aria-hidden="true"
          className="shrink-0 opacity-75"
        >
          <rect
            x="4"
            y="11"
            width="16"
            height="10"
            rx="2.5"
            stroke="currentColor"
            strokeWidth="2"
          />
          <path
            d="M8 11V7a4 4 0 0 1 8 0v4"
            stroke="currentColor"
            strokeWidth="2"
            strokeLinecap="round"
          />
        </svg>
      )}
    </>
  );

  if (disabled) {
    return (
      <button
        type="button"
        disabled
        aria-disabled="true"
        title={`${label} — Activate workspace billing to unlock`}
        className={className}
      >
        {inner}
      </button>
    );
  }

  if (onClick) {
    return (
      <button onClick={onClick} title={label} className={className}>
        {inner}
      </button>
    );
  }

  return (
    <Link
      to={path}
      title={label}
      {...(path.indexOf('http') === 0 && { target: '_blank' })}
      className={className}
    >
      {inner}
    </Link>
  );
};
