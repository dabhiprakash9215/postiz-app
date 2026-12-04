import { clsx, type ClassValue } from 'clsx';
import dayjs from 'dayjs';
import relativeTime from 'dayjs/plugin/relativeTime';
import { twMerge } from 'tailwind-merge';

dayjs.extend(relativeTime);

export function cn(...inputs: ClassValue[]) {
  return twMerge(clsx(inputs));
}

export function formatDateTime(value?: string | null) {
  if (!value) return '—';
  return dayjs(value).format('MMM D, YYYY · HH:mm');
}

export function formatRelative(value?: string | null) {
  if (!value) return '—';
  return dayjs(value).fromNow();
}
