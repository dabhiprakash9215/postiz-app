export type TimeRange = '7d' | '30d' | '90d';

export interface DashboardMetricSet {
  users: { value: string; delta: string };
  workspaces: { value: string; delta: string };
  channels: { value: string; delta: string };
  published: { value: string; delta: string };
  failedRate: { value: string; delta: string };
  mrr: { value: string; delta: string };
}

export const METRICS_BY_RANGE: Record<TimeRange, DashboardMetricSet> = {
  '7d': {
    users: { value: '1,482', delta: '+8.4%' },
    workspaces: { value: '614', delta: '+5.2%' },
    channels: { value: '2,390', delta: '+11.7%' },
    published: { value: '18,940', delta: '+14.3%' },
    failedRate: { value: '0.42%', delta: '-0.18%' },
    mrr: { value: '$28,450', delta: '+9.1%' },
  },
  '30d': {
    users: { value: '6,248', delta: '+18.4%' },
    workspaces: { value: '2,190', delta: '+12.6%' },
    channels: { value: '9,412', delta: '+21.2%' },
    published: { value: '74,820', delta: '+19.8%' },
    failedRate: { value: '0.38%', delta: '-0.24%' },
    mrr: { value: '$42,900', delta: '+15.6%' },
  },
  '90d': {
    users: { value: '16,940', delta: '+34.2%' },
    workspaces: { value: '5,830', delta: '+27.9%' },
    channels: { value: '24,680', delta: '+31.5%' },
    published: { value: '219,450', delta: '+41.0%' },
    failedRate: { value: '0.45%', delta: '-0.31%' },
    mrr: { value: '$118,200', delta: '+28.4%' },
  },
};

export interface VelocityPoint {
  label: string;
  published: number;
  scheduled: number;
  failed: number;
}

export const PUBLISHING_VELOCITY: VelocityPoint[] = [
  { label: 'Mon', published: 1840, scheduled: 620, failed: 14 },
  { label: 'Tue', published: 2290, scheduled: 740, failed: 11 },
  { label: 'Wed', published: 2650, scheduled: 890, failed: 9 },
  { label: 'Thu', published: 2410, scheduled: 810, failed: 16 },
  { label: 'Fri', published: 2980, scheduled: 950, failed: 8 },
  { label: 'Sat', published: 1920, scheduled: 540, failed: 7 },
  { label: 'Sun', published: 2150, scheduled: 680, failed: 6 },
];

export const PLATFORM_BREAKDOWN = [
  { name: 'Facebook Pages', count: 3420, share: 36, color: '#1877F2', growth: '+22%' },
  { name: 'Instagram Business', count: 2540, share: 27, color: '#E4405F', growth: '+19%' },
  { name: 'LinkedIn Pages', count: 1490, share: 16, color: '#0A66C2', growth: '+14%' },
  { name: 'X / Twitter', count: 980, share: 10, color: '#141417', growth: '+8%' },
  { name: 'YouTube & TikTok', count: 982, share: 11, color: '#FF5B1F', growth: '+26%' },
];

export interface AdminUserRecord {
  id: string;
  name: string;
  email: string;
  workspace: string;
  role: 'Super Admin' | 'Owner' | 'Editor';
  plan: 'Ultimate' | 'Pro' | 'Team' | 'Starter';
  status: 'Active' | 'Trialing' | 'Suspended';
  channels: number;
  posts30d: number;
  lastActive: string;
}

export const MOCK_USERS: AdminUserRecord[] = [
  {
    id: 'usr_101',
    name: 'Prakash Dabhi',
    email: 'dabhiprakash32244@gmail.com',
    workspace: 'Next Gen Coders HQ',
    role: 'Super Admin',
    plan: 'Ultimate',
    status: 'Active',
    channels: 14,
    posts30d: 482,
    lastActive: '2 mins ago',
  },
  {
    id: 'usr_102',
    name: 'Ananya Sharma',
    email: 'ananya@shubhmoment.in',
    workspace: 'Shubh Moment Events',
    role: 'Owner',
    plan: 'Pro',
    status: 'Active',
    channels: 8,
    posts30d: 319,
    lastActive: '18 mins ago',
  },
  {
    id: 'usr_103',
    name: 'Rohan Verma',
    email: 'rohan@nuodigitec.com',
    workspace: 'Nuodigitec Media',
    role: 'Owner',
    plan: 'Team',
    status: 'Active',
    channels: 19,
    posts30d: 865,
    lastActive: '1 hr ago',
  },
  {
    id: 'usr_104',
    name: 'Maya Patel',
    email: 'maya@brandcraft.io',
    workspace: 'BrandCraft Studio',
    role: 'Editor',
    plan: 'Pro',
    status: 'Trialing',
    channels: 5,
    posts30d: 94,
    lastActive: '3 hrs ago',
  },
  {
    id: 'usr_105',
    name: 'Karan Mehta',
    email: 'karan@auroraretail.co',
    workspace: 'Aurora Retail',
    role: 'Owner',
    plan: 'Starter',
    status: 'Suspended',
    channels: 2,
    posts30d: 12,
    lastActive: '4 days ago',
  },
  {
    id: 'usr_106',
    name: 'Sneha Kulkarni',
    email: 'sneha@pulseagency.com',
    workspace: 'Pulse Social Agency',
    role: 'Owner',
    plan: 'Ultimate',
    status: 'Active',
    channels: 27,
    posts30d: 1240,
    lastActive: '9 mins ago',
  },
];

export interface ChannelRecord {
  id: string;
  pageName: string;
  provider: 'Facebook' | 'Instagram' | 'LinkedIn' | 'X' | 'YouTube' | 'TikTok';
  workspace: string;
  followers: string;
  tokenStatus: 'Healthy' | 'Expiring Soon' | 'Reconnect Required';
  lastPublished: string;
}

export const MOCK_CHANNELS: ChannelRecord[] = [
  {
    id: 'chn_01',
    pageName: 'Shubh Moment',
    provider: 'Facebook',
    workspace: 'Shubh Moment Events',
    followers: '24.8K',
    tokenStatus: 'Healthy',
    lastPublished: '14 mins ago',
  },
  {
    id: 'chn_02',
    pageName: 'NEXT EVENT',
    provider: 'Facebook',
    workspace: 'Shubh Moment Events',
    followers: '12.1K',
    tokenStatus: 'Healthy',
    lastPublished: '2 hrs ago',
  },
  {
    id: 'chn_03',
    pageName: '@nuovella.in',
    provider: 'Instagram',
    workspace: 'Nuodigitec Media',
    followers: '58.4K',
    tokenStatus: 'Healthy',
    lastPublished: '45 mins ago',
  },
  {
    id: 'chn_04',
    pageName: 'Pulse Agency Official',
    provider: 'LinkedIn',
    workspace: 'Pulse Social Agency',
    followers: '19.3K',
    tokenStatus: 'Expiring Soon',
    lastPublished: '6 hrs ago',
  },
  {
    id: 'chn_05',
    pageName: '@nextgencoders',
    provider: 'X',
    workspace: 'Next Gen Coders HQ',
    followers: '41.2K',
    tokenStatus: 'Healthy',
    lastPublished: '1 hr ago',
  },
  {
    id: 'chn_06',
    pageName: 'Aurora Lifestyle Clips',
    provider: 'YouTube',
    workspace: 'Aurora Retail',
    followers: '8.7K',
    tokenStatus: 'Reconnect Required',
    lastPublished: '3 days ago',
  },
  {
    id: 'chn_07',
    pageName: '@brandcraft.studio',
    provider: 'TikTok',
    workspace: 'BrandCraft Studio',
    followers: '92.0K',
    tokenStatus: 'Healthy',
    lastPublished: '31 mins ago',
  },
];

export interface ErrorLogRecord {
  id: string;
  platform: 'Facebook' | 'Instagram' | 'LinkedIn' | 'X' | 'YouTube';
  handle: string;
  workspace: string;
  severity: 'Critical' | 'Auth Expired' | 'Rate Limit';
  message: string;
  code: string;
  occurredAt: string;
  payload: Record<string, unknown>;
}

export const MOCK_ERRORS: ErrorLogRecord[] = [
  {
    id: 'err_9041',
    platform: 'Facebook',
    handle: 'Shubh Moment',
    workspace: 'Shubh Moment Events',
    severity: 'Auth Expired',
    code: 'OAUTH_190',
    message: 'Error validating access token: Session has expired or permissions were revoked.',
    occurredAt: '12 mins ago',
    payload: {
      provider: 'facebook',
      graphVersion: 'v26.0',
      fbErrorCode: 190,
      endpoint: '/123456789/feed',
    },
  },
  {
    id: 'err_9040',
    platform: 'Instagram',
    handle: '@nuovella.in',
    workspace: 'Nuodigitec Media',
    severity: 'Rate Limit',
    code: 'IG_LIMIT_429',
    message: 'Application request limit reached for media container publish window.',
    occurredAt: '39 mins ago',
    payload: {
      provider: 'instagram',
      retryAfterSec: 900,
      containerId: '1799283710293',
    },
  },
  {
    id: 'err_9039',
    platform: 'YouTube',
    handle: 'Aurora Lifestyle Clips',
    workspace: 'Aurora Retail',
    severity: 'Critical',
    code: 'YT_UPLOAD_403',
    message: 'Custom thumbnail rejected: channel requires phone verification.',
    occurredAt: '2 hrs ago',
    payload: {
      provider: 'youtube',
      videoId: 'dQw4w9WgXcQ',
      fallbackApplied: true,
    },
  },
  {
    id: 'err_9038',
    platform: 'LinkedIn',
    handle: 'Pulse Agency Official',
    workspace: 'Pulse Social Agency',
    severity: 'Auth Expired',
    code: 'LI_REVOKED',
    message: 'Refresh token invalid; administrator must re-authorize LinkedIn Page.',
    occurredAt: '5 hrs ago',
    payload: {
      provider: 'linkedin-page',
      orgUrn: 'urn:li:organization:847291',
    },
  },
  {
    id: 'err_9037',
    platform: 'X',
    handle: '@nextgencoders',
    workspace: 'Next Gen Coders HQ',
    severity: 'Rate Limit',
    code: 'X_429',
    message: 'Too many requests in 15-minute user tweet window; queued for retry.',
    occurredAt: 'Yesterday · 21:14',
    payload: {
      provider: 'x',
      attempt: 2,
      nextRetry: '15m',
    },
  },
];

export interface QueueJobRecord {
  id: string;
  queue: 'publish' | 'sync' | 'analytics' | 'media';
  type: string;
  target: string;
  status: 'Completed' | 'Running' | 'Queued' | 'Retrying';
  duration: string;
  createdAt: string;
}

export const MOCK_QUEUE_JOBS: QueueJobRecord[] = [
  {
    id: 'job_44091',
    queue: 'publish',
    type: 'post.publish.facebook',
    target: 'Shubh Moment (#pst_8821)',
    status: 'Completed',
    duration: '640ms',
    createdAt: '1 min ago',
  },
  {
    id: 'job_44090',
    queue: 'publish',
    type: 'post.publish.instagram',
    target: '@nuovella.in (#pst_8820)',
    status: 'Running',
    duration: '1.2s',
    createdAt: '2 mins ago',
  },
  {
    id: 'job_44089',
    queue: 'analytics',
    type: 'insights.sync.facebook',
    target: 'NEXT EVENT Page',
    status: 'Queued',
    duration: '—',
    createdAt: '4 mins ago',
  },
  {
    id: 'job_44088',
    queue: 'media',
    type: 'media.transcode.reel',
    target: 'wedding-highlight.mp4',
    status: 'Completed',
    duration: '4.8s',
    createdAt: '9 mins ago',
  },
  {
    id: 'job_44087',
    queue: 'sync',
    type: 'oauth.refresh.linkedin',
    target: 'Pulse Agency Official',
    status: 'Retrying',
    duration: '890ms',
    createdAt: '16 mins ago',
  },
];

export interface InvoiceRecord {
  id: string;
  workspace: string;
  email: string;
  plan: 'Ultimate' | 'Pro' | 'Team';
  amount: string;
  status: 'Paid' | 'Pending' | 'Refunded';
  date: string;
}

export const MOCK_INVOICES: InvoiceRecord[] = [
  {
    id: 'INV-2026-1042',
    workspace: 'Pulse Social Agency',
    email: 'sneha@pulseagency.com',
    plan: 'Ultimate',
    amount: '$99.00',
    status: 'Paid',
    date: 'Dec 04, 2026',
  },
  {
    id: 'INV-2026-1041',
    workspace: 'Nuodigitec Media',
    email: 'rohan@nuodigitec.com',
    plan: 'Team',
    amount: '$49.00',
    status: 'Paid',
    date: 'Dec 03, 2026',
  },
  {
    id: 'INV-2026-1040',
    workspace: 'Shubh Moment Events',
    email: 'ananya@shubhmoment.in',
    plan: 'Pro',
    amount: '$29.00',
    status: 'Paid',
    date: 'Dec 02, 2026',
  },
  {
    id: 'INV-2026-1039',
    workspace: 'BrandCraft Studio',
    email: 'maya@brandcraft.io',
    plan: 'Pro',
    amount: '$29.00',
    status: 'Pending',
    date: 'Dec 01, 2026',
  },
  {
    id: 'INV-2026-1038',
    workspace: 'Aurora Retail',
    email: 'karan@auroraretail.co',
    plan: 'Pro',
    amount: '$29.00',
    status: 'Refunded',
    date: 'Nov 28, 2026',
  },
];

export const SYSTEM_SERVICES = [
  { name: 'Laravel API Gateway', latency: '24ms', uptime: '99.98%', healthy: true },
  { name: 'Orchestrator Cron Loop', latency: '60s tick', uptime: '100%', healthy: true },
  { name: 'Meta Graph API v26.0', latency: '118ms', uptime: '99.94%', healthy: true },
  { name: 'MySQL Primary Cluster', latency: '4ms', uptime: '99.99%', healthy: true },
];
