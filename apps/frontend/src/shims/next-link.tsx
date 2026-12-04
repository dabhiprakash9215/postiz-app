import React from 'react';
import { Link as RouterLink, LinkProps as RouterLinkProps } from 'react-router-dom';

type UrlObject = {
  pathname?: string;
  search?: string;
  hash?: string;
  query?: Record<string, any>;
};

export interface NextLinkProps extends Omit<RouterLinkProps, 'to' | 'prefetch'> {
  href: string | UrlObject;
  prefetch?: boolean;
  replace?: boolean;
  scroll?: boolean;
  shallow?: boolean;
  passHref?: boolean;
  locale?: string | false;
}

function resolveHref(href: string | UrlObject): string {
  if (typeof href === 'string') return href;
  const pathname = href.pathname || '';
  const search = href.search || (href.query ? `?${new URLSearchParams(href.query as any).toString()}` : '');
  const hash = href.hash || '';
  return `${pathname}${search}${hash}`;
}

const Link = React.forwardRef<HTMLAnchorElement, NextLinkProps>(
  ({ href, prefetch: _p, scroll: _s, shallow: _sh, passHref: _ph, locale: _l, ...rest }, ref) => {
    const to = resolveHref(href);
    if (to.startsWith('http://') || to.startsWith('https://') || to.startsWith('mailto:')) {
      return <a ref={ref} href={to} {...(rest as any)} />;
    }
    return <RouterLink ref={ref} to={to} {...rest} />;
  }
);

Link.displayName = 'Link';
export default Link;
