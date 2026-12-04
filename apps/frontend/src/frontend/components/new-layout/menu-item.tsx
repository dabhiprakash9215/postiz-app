'use client';
import { FC, ReactNode } from 'react';
import { usePathname } from 'next/navigation';
import clsx from 'clsx';
import Link from 'next/link';

export const MenuItem: FC<{ label: string; icon: ReactNode; path: string; onClick?: () => void }> = ({
  label,
  icon,
  path,
  onClick,
}) => {
  const currentPath = usePathname();
  const isActive = currentPath.indexOf(path) === 0;

  const className = clsx(
    'group w-full h-[42px] px-[14px] gap-[12px] flex flex-row font-[600] text-[13.5px] items-center justify-start rounded-[12px] transition-all duration-150',
    isActive
      ? 'text-textItemFocused bg-boxFocused shadow-[inset_0_0_0_1px_rgba(255,91,31,0.12)]'
      : 'text-textItemBlur hover:text-btnText hover:bg-boxHover'
  );

  const inner = (
    <>
      <div className="w-[20px] h-[20px] flex items-center justify-center shrink-0 transition-transform group-hover:scale-105">
        {icon}
      </div>
      <div className="flex-1 text-start truncate leading-[1.2]">{label}</div>
    </>
  );

  if (onClick) {
    return (
      <button onClick={onClick} title={label} className={className}>
        {inner}
      </button>
    );
  }

  return (
    <Link
      prefetch={true}
      href={path}
      title={label}
      {...path.indexOf('http') === 0 && { target: '_blank' }}
      className={className}
    >
      {inner}
    </Link>
  );
};
