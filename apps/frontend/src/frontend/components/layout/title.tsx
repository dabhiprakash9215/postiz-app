'use client';

import { usePathname } from 'next/navigation';
import { useMemo } from 'react';
import { useMenuItem } from '@gitroom/frontend/components/layout/top.menu';
const routeSubtitles: Record<string, string> = {
  '/launches':
    'Plan, schedule, and monitor multi-channel social publishing velocity.',
  '/agents': 'Draft ideas and automate publishing workflows with AI.',
  '/analytics':
    'Monitor engagement metrics, impressions, and audience growth.',
  '/media': 'Organize creative assets, brand visuals, and video libraries.',
  '/billing': 'Manage your workspace subscription, seats, and invoices.',
  '/settings':
    'Configure workspace preferences, team roles, and integrations.',
};

export const Title = () => {
  const path = usePathname();
  const { all: menuItems } = useMenuItem();
  const currentItem = useMemo(() => {
    return menuItems.find((item) => path.indexOf(item.path) > -1);
  }, [path, menuItems]);

  const subtitle = useMemo(() => {
    const match = Object.keys(routeSubtitles).find((prefix) =>
      path.startsWith(prefix)
    );
    return match
      ? routeSubtitles[match]
      : 'Social operations & publishing workspace overview.';
  }, [path]);

  return (
    <div className="flex flex-col min-w-0">
      <h1 className="text-[22px] mobile:text-[18px] leading-[1.2] font-[700] tracking-[-0.02em] text-btnText truncate">
        {currentItem?.name || 'Overview'}
      </h1>
      <p className="text-[12.5px] font-[400] text-textItemBlur truncate mt-[2px] mobile:hidden">
        {subtitle}
      </p>
    </div>
  );
};
