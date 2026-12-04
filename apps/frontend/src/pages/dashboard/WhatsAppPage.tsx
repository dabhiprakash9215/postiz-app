import { useCallback, useEffect, useState, type FormEvent } from 'react';
import clsx from 'clsx';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import {
  CopyReadOnlyField,
  WaBadge,
  WaButton,
  WaFeedback,
  WaField,
  waFieldClass,
  waPanelClass,
  waSubCardClass,
} from '@/components/whatsapp/WhatsAppUI';
import { ComposeMessageModal } from '@/components/whatsapp/ComposeMessageModal';
import WhatsAppChatbotBuilder from './WhatsAppChatbotBuilder';

type Api = <T>(path: string, method?: string, body?: object) => Promise<T>;
type Phone = {
  id: string;
  phone_number_id: string;
  display_number: string;
  label: string | null;
  enabled: boolean;
  last_event_at: string | null;
  members: string[];
};
type ComposeTarget = { numberId?: string; recipient?: string; name?: string };
type PhoneWithAccount = Phone & { account: string };
type Account = {
  id: string;
  name: string;
  waba_id: string;
  verified_at: string | null;
  connected: boolean;
  webhook_url: string | null;
  verify_token: string | null;
  numbers: Phone[];
};
type Member = { id: string; email: string };
type Connections = { accounts: Account[]; can_manage: boolean; members: Member[] };
type MetaNumber = { id: string; display_phone_number: string; verified_name: string };
type Contact = {
  id: string;
  number_id: string;
  recipient: string;
  name: string | null;
  label: string | null;
  account_name: string;
  display_number: string;
  last_inbound_at: string | null;
  resolved: boolean;
  opted_in_at: string | null;
  opted_out_at: string | null;
  assignee_id: string | null;
  assignee: string | null;
  unread: number;
  chatbot_handoff: boolean | null;
};
type Message = {
  id: string;
  kind: string;
  body: string | null;
  direction: string;
  status: string;
  error_code: string | null;
  occurred_at: string;
  media_id: string | null;
};
type Template = {
  id: string;
  name: string;
  language: string;
  status: string;
  category: string;
  components?: { type: string; text?: string }[];
};
type Page<T> = { data: T[]; current_page: number; last_page: number };
type MessagePage = Page<Message> & {
  assignees: Member[];
  can_assign: boolean;
  chatbot_handoff: boolean;
};
type Campaign = {
  id: string;
  name: string;
  paused: boolean;
  scheduled_at: string;
  counts: Record<string, number>;
};
type Automation = { id: string; keyword: string; reply: string; enabled: boolean };
type Operations = {
  campaigns: Campaign[];
  automations: Automation[];
  counts: Record<string, number>;
  billable: Record<string, number>;
};

const tabs = [
  'Connections',
  'Inbox',
  'Contacts',
  'Templates',
  'Campaigns',
  'Automations',
  'Chatbots',
  'Analytics',
] as const;
type Tab = (typeof tabs)[number];

function TabIcon({ tab }: { tab: Tab }) {
  const path = {
    Connections: 'M13.828 10.172a4 4 0 0 0-5.656 0l-4 4a4 4 0 1 0 5.656 5.656l1.102-1.101m-.758-4.899a4 4 0 0 0 5.656 0l4-4a4 4 0 0 0-5.656-5.656l-1.1 1.1',
    Inbox: 'M20 13V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v7m16 0v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-5m16 0h-2.586a1 1 0 0 0-.707.293l-2.414 2.414a1 1 0 0 1-.707.293h-3.172a1 1 0 0 1-.707-.293l-2.414-2.414A1 1 0 0 0 6.586 13H4',
    Contacts: 'M17 20h5v-2a3 3 0 0 0-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 0 1 5.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 0 1 9.288 0M15 7a3 3 0 1 1-6 0 3 3 0 0 1 6 0z',
    Templates: 'M9 12h6m-6 4h6m2 5H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5.586a1 1 0 0 1 .707.293l5.414 5.414a1 1 0 0 1 .293.707V19a2 2 0 0 1-2 2z',
    Campaigns: 'M11 5.882V19.24a1.76 1.76 0 0 1-3.417.592l-2.147-6.15M18 13a3 3 0 1 0 0-6M5.436 13.683A4.001 4.001 0 0 1 7 6h1.832c4.1 0 7.625-1.234 9.168-3v14c-1.543-1.766-5.067-3-9.168-3H7a3.988 3.988 0 0 1-1.564-.317z',
    Automations: 'M13 10V3L4 14h7v7l9-11h-7z',
    Chatbots: 'M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2H7a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2zM9 9h6v6H9V9z',
    Analytics: 'M9 19v-6a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2zm0 0V9a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v10m-6 0a2 2 0 0 0 2 2h2a2 2 0 0 0 2-2m0 0V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-2a2 2 0 0 1-2-2z',
  }[tab];

  return (
    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true" className="shrink-0">
      <path d={path} stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" />
    </svg>
  );
}

function utcDate(value: string) {
  const normalized = value.replace(' ', 'T');
  return new Date(/Z$|[+-]\d{2}:\d{2}$/.test(normalized) ? normalized : normalized + 'Z');
}

function date(value: string) {
  return utcDate(value).toLocaleString();
}

function useLoad<T>(load: () => Promise<T>, refresh = 0) {
  const [state, setState] = useState<{ data?: T; error?: string; loading: boolean }>({
    loading: true,
  });
  useEffect(() => {
    let active = true;
    setState((previous) => ({ ...previous, error: undefined, loading: true }));
    load().then(
      (data) => {
        if (active) setState({ data, loading: false });
      },
      (error: unknown) => {
        if (active)
          setState({ error: String(error instanceof Error ? error.message : error), loading: false });
      }
    );
    return () => {
      active = false;
    };
  }, [load, refresh]);
  return state;
}

export default function WhatsAppPage() {
  const fetchApi = useFetch();
  const [tab, setTab] = useState<Tab>('Connections');
  const [numberId, setNumberId] = useState('');
  const [refresh, setRefresh] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [compose, setCompose] = useState<ComposeTarget | null>(null);
  const [selectedContact, setSelectedContact] = useState<Contact>();

  const api: Api = useCallback(
    async <T,>(path: string, method = 'GET', body?: object) => {
      const response = await fetchApi('/whatsapp' + path, {
        method,
        ...(body ? { body: body instanceof FormData ? body : JSON.stringify(body) } : {}),
      });
      const data = await response.json();
      if (!response.ok) {
        throw new Error(
          Object.values(data.errors ?? {})
            .flat()
            .join(' ') ||
          data.message ||
          'WhatsApp request failed.'
        );
      }
      return data as T;
    },
    [fetchApi]
  );

  const load = useCallback(() => api<Connections>('/accounts'), [api]);
  const connections = useLoad(load, refresh);
  const numbers =
    connections.data?.accounts.flatMap((account) =>
      account.numbers.map((number) => ({ ...number, account: account.name }))
    ) ?? [];
  const number =
    numbers.find((item) => item.id === numberId) ??
    (tab === 'Inbox' ? undefined : numbers.find((item) => item.enabled) ?? numbers[0]);
  const activeCount = numbers.filter((n) => n.enabled).length;
  const verifiedWebhooks =
    connections.data?.accounts.filter((a) => Boolean(a.verified_at)).length ?? 0;

  async function run(work: () => Promise<unknown>, message?: string) {
    if (busy) return;
    setBusy(true);
    setError('');
    setNotice('');
    try {
      await work();
      if (message) setNotice(message);
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : String(failure));
    } finally {
      setBusy(false);
    }
  }

  const reload = () => setRefresh((value) => value + 1);
  const actions = { api, busy, run, reload };
  const enabledNumbers: PhoneWithAccount[] = numbers.filter((item) => item.enabled);
  const openCompose = (target?: ComposeTarget) => {
    setError('');
    setNotice('');
    setCompose(
      target ?? {
        numberId: number?.enabled ? number.id : enabledNumbers[0]?.id,
      }
    );
  };

  return (
    <main className="mx-auto w-full max-w-[1360px] space-y-[20px] pb-[28px]">
      {/* Executive Hero Header */}
      <header className="wa-enter relative overflow-hidden rounded-[24px] border border-newBorder bg-newBgColorInner p-[22px] sm:p-[28px] shadow-[0_10px_30px_-16px_rgba(20,20,23,0.1)]">
        <div
          aria-hidden="true"
          className="pointer-events-none absolute -top-24 right-[-40px] h-[240px] w-[240px] rounded-full bg-[#10B981]/[0.12] blur-[70px]"
        />
        <div
          aria-hidden="true"
          className="pointer-events-none absolute -bottom-24 left-[20%] h-[180px] w-[260px] rounded-full bg-[#FF5B1F]/[0.07] blur-[70px]"
        />

        <div className="relative flex flex-col gap-[18px] lg:flex-row lg:items-center lg:justify-between">
          <div className="flex items-start gap-[16px]">
            <div className="flex h-[52px] w-[52px] shrink-0 items-center justify-center rounded-[16px] bg-gradient-to-br from-[#25D366] to-[#059669] text-white shadow-[0_10px_22px_-6px_rgba(16,185,129,0.55)]">
              <svg width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path
                  d="M20 11.5a8 8 0 0 1-8 8H4l1.5-3.5A8 8 0 1 1 20 11.5Z"
                  stroke="currentColor"
                  strokeWidth="2"
                  strokeLinejoin="round"
                />
                <path
                  d="M8.5 11.5h.01M12 11.5h.01M15.5 11.5h.01"
                  stroke="currentColor"
                  strokeWidth="2.6"
                  strokeLinecap="round"
                />
              </svg>
            </div>
            <div>
              <div className="flex flex-wrap items-center gap-[8px]">
                <h1 className="text-[22px] sm:text-[26px] font-[800] tracking-[-0.025em] text-btnText">
                  WhatsApp Business
                </h1>
                <WaBadge tone="emerald" pulse>
                  Cloud API Ready
                </WaBadge>
              </div>
              <p className="mt-[3px] text-[13.5px] text-textItemBlur">
                Manage Meta WABA numbers, webhooks, live inbox conversations, templates, campaigns,
                and chatbots.
              </p>
            </div>
          </div>

          {/* Mini KPI Counters + Refresh */}
          <div className="flex flex-wrap items-center gap-[10px]">
            <div className="flex items-center gap-[14px] rounded-[16px] border border-newBorder bg-newBgColor px-[16px] py-[9px] text-[12px]">
              <div>
                <span className="text-textItemBlur">Accounts</span>
                <div className="font-[800] text-btnText tabular-nums">
                  {connections.data?.accounts.length ?? 0}
                </div>
              </div>
              <div className="h-[24px] w-[1px] bg-newBorder" />
              <div>
                <span className="text-textItemBlur">Active Numbers</span>
                <div className="font-[800] text-emerald-600 tabular-nums">{activeCount}</div>
              </div>
              <div className="h-[24px] w-[1px] bg-newBorder" />
              <div>
                <span className="text-textItemBlur">Webhooks</span>
                <div className="font-[800] text-btnText tabular-nums">
                  {verifiedWebhooks}/{connections.data?.accounts.length ?? 0}
                </div>
              </div>
            </div>

            {enabledNumbers.length > 0 && (
              <WaButton
                variant="brand"
                onClick={() => openCompose()}
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                  <path
                    d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7Z"
                    stroke="currentColor"
                    strokeWidth="2"
                    strokeLinecap="round"
                    strokeLinejoin="round"
                  />
                </svg>
                Send message
              </WaButton>
            )}

            <WaButton onClick={reload} disabled={connections.loading}>
              <svg
                width="14"
                height="14"
                viewBox="0 0 24 24"
                fill="none"
                aria-hidden="true"
                className={connections.loading ? 'animate-spin' : ''}
              >
                <path
                  d="M21 12a9 9 0 1 1-2.64-6.36M21 3v6h-6"
                  stroke="currentColor"
                  strokeWidth="2"
                  strokeLinecap="round"
                  strokeLinejoin="round"
                />
              </svg>
              Refresh
            </WaButton>
          </div>
        </div>
      </header>

      {/* Animated Segmented Pill Tabs */}
      <nav
        aria-label="WhatsApp sections"
        className="flex flex-wrap items-center gap-[6px] rounded-[18px] border border-newBorder bg-newBgColorInner p-[6px] shadow-xs"
      >
        {tabs
          .filter((item) => item !== 'Chatbots' || connections.data?.can_manage)
          .map((item) => {
            const active = tab === item;
            return (
              <button
                type="button"
                key={item}
                aria-current={active ? 'page' : undefined}
                className={clsx(
                  'inline-flex items-center gap-[7px] rounded-[12px] px-[14px] py-[8px] text-[13px] font-[600] transition-all duration-200 cursor-pointer',
                  active
                    ? 'bg-gradient-to-r from-[#10B981] to-[#059669] text-white shadow-[0_6px_16px_-4px_rgba(16,185,129,0.5)]'
                    : 'text-textItemBlur hover:bg-newBgColor hover:text-btnText'
                )}
                onClick={() => {
                  setTab(item);
                  setError('');
                  setNotice('');
                }}
              >
                <TabIcon tab={item} />
                <span>{item}</span>
              </button>
            );
          })}
      </nav>

      <WaFeedback
        loading={connections.loading && !connections.data}
        error={connections.error || error}
      />
      {notice && (
        <div
          role="status"
          className="wa-pop flex items-center gap-[10px] rounded-[14px] border border-emerald-500/25 bg-emerald-500/10 px-[16px] py-[11px] text-[13px] font-[600] text-emerald-700"
        >
          <span className="h-[8px] w-[8px] rounded-full bg-emerald-500" />
          <span>{notice}</span>
        </div>
      )}

      {/* Tab Body */}
      {connections.data && (
        <div key={tab} className="wa-enter space-y-[18px]">
          {tab === 'Connections' ? (
            <ConnectionsPanel
              accounts={connections.data.accounts}
              manage={connections.data.can_manage}
              members={connections.data.members}
              {...actions}
            />
          ) : (
            <>
              {numbers.length ? (
                <div className="rounded-[18px] border border-newBorder bg-newBgColorInner p-[16px] shadow-xs flex flex-wrap items-center justify-between gap-[14px]">
                  <div className="min-w-[260px] flex-1 max-w-md">
                    <WaField label="Business number">
                      <select
                        className={waFieldClass + ' font-[600]'}
                        value={number?.id ?? ''}
                        onChange={(event) => setNumberId(event.target.value)}
                      >
                        {tab === 'Inbox' && <option value="">All numbers</option>}
                        {numbers.map((item) => (
                          <option key={item.id} value={item.id}>
                            {item.account} &middot; {item.label || item.display_number}
                            {item.enabled ? '' : ' (disconnected)'}
                          </option>
                        ))}
                      </select>
                    </WaField>
                  </div>
                  {number && (
                    <WaBadge tone={number.enabled ? 'emerald' : 'amber'} pulse={number.enabled}>
                      {number.enabled ? 'Connected & Ready' : 'Disconnected'}
                    </WaBadge>
                  )}
                </div>
              ) : (
                <div className={waPanelClass + ' text-center py-[36px]'}>
                  <p className="text-[15px] font-[700] text-btnText">
                    Connect a business number to get started.
                  </p>
                  <p className="mt-[4px] text-[13px] text-textItemBlur">
                    Head to the Connections tab to link your Meta WhatsApp Business Account.
                  </p>
                  <div className="mt-[16px]">
                    <WaButton variant="primary" onClick={() => setTab('Connections')}>
                      Go to Connections &rarr;
                    </WaButton>
                  </div>
                </div>
              )}

              {numbers.length > 0 && tab === 'Inbox' && (
                <Inbox
                  key={number?.id ?? 'all'}
                  numberId={number?.id}
                  refresh={refresh}
                  selectedContact={selectedContact}
                  onSelectContact={setSelectedContact}
                  hasActiveNumber={enabledNumbers.length > 0}
                  onCompose={openCompose}
                  {...actions}
                />
              )}
              {number && tab === 'Contacts' && (
                <Contacts
                  key={number.id}
                  number={number}
                  manage={connections.data.can_manage}
                  refresh={refresh}
                  onCompose={openCompose}
                  {...actions}
                />
              )}
              {number && tab === 'Templates' && (
                <Templates
                  key={number.id}
                  number={number}
                  manage={connections.data.can_manage}
                  refresh={refresh}
                  {...actions}
                />
              )}
              {number && tab === 'Chatbots' && connections.data.can_manage && (
                <WhatsAppChatbotBuilder
                  key={number.id}
                  numberId={number.id}
                  enabled={number.enabled}
                  {...actions}
                />
              )}
              {number &&
                (tab === 'Campaigns' || tab === 'Automations' || tab === 'Analytics') && (
                  <OperationsPanel
                    key={number.id + tab}
                    tab={tab}
                    number={number}
                    manage={connections.data.can_manage}
                    refresh={refresh}
                    {...actions}
                  />
                )}
            </>
          )}
        </div>
      )}

      {compose && enabledNumbers.length > 0 && (
        <ComposeMessageModal
          target={compose}
          numbers={enabledNumbers}
          api={api}
          onClose={() => setCompose(null)}
          onSent={(contact) => {
            setCompose(null);
            setSelectedContact(contact);
            setTab('Inbox');
            setNotice('WhatsApp message submitted to Meta.');
            reload();
          }}
        />
      )}
    </main>
  );
}

type Actions = {
  api: Api;
  busy: boolean;
  run: (work: () => Promise<unknown>, message?: string) => Promise<void>;
  reload: () => void;
};

function ConnectionsPanel({
  accounts,
  manage,
  members,
  api,
  busy,
  run,
  reload,
}: Actions & { accounts: Account[]; manage: boolean; members: Member[] }) {
  const [edit, setEdit] = useState<Account>();
  const [showForm, setShowForm] = useState(false);

  return (
    <div className="space-y-[18px]">
      {manage && (
        <div className="flex flex-wrap items-center justify-between gap-[12px]">
          <div>
            <h2 className="text-[16px] font-[700] text-btnText">Connected Meta WABA Accounts</h2>
            <p className="text-[12.5px] text-textItemBlur">
              Link WhatsApp Business Cloud numbers using your Meta WABA ID, access token, and App
              Secret.
            </p>
          </div>
          <WaButton
            variant="primary"
            onClick={() => {
              setEdit(undefined);
              setShowForm(true);
            }}
          >
            + Add WhatsApp account
          </WaButton>
        </div>
      )}

      {manage && showForm && (
        <ConnectionForm
          key={edit?.id ?? 'new'}
          account={edit}
          api={api}
          busy={busy}
          run={run}
          reload={reload}
          close={() => setShowForm(false)}
        />
      )}

      {accounts.length === 0 && !showForm && (
        <div className="wa-enter grid grid-cols-1 lg:grid-cols-12 gap-[20px] rounded-[24px] border border-newBorder bg-newBgColorInner p-[24px] sm:p-[32px] shadow-card">
          <div className="lg:col-span-7 flex flex-col justify-center space-y-[14px]">
            <div className="w-fit rounded-full border border-emerald-500/25 bg-emerald-500/10 px-[12px] py-[4px] text-[11px] font-[700] uppercase tracking-[0.06em] text-emerald-700">
              Quick Setup
            </div>
            <h3 className="text-[22px] sm:text-[26px] font-[800] tracking-[-0.025em] text-btnText">
              No WhatsApp accounts connected.
            </h3>
            <p className="text-[14px] leading-[1.6] text-textItemBlur max-w-[540px]">
              Connect your official WhatsApp Business Cloud API account to start receiving replies
              in the shared Inbox, sending approved templates, and launching interactive chatbots.
            </p>
            {manage && (
              <div className="pt-[4px]">
                <WaButton
                  variant="primary"
                  onClick={() => {
                    setEdit(undefined);
                    setShowForm(true);
                  }}
                >
                  Connect Meta Account Now &rarr;
                </WaButton>
              </div>
            )}
          </div>

          <div className="lg:col-span-5 rounded-[18px] border border-newBorder bg-newBgColor p-[20px] space-y-[12px]">
            <div className="text-[12px] font-[700] uppercase tracking-[0.06em] text-btnText">
              3-Step Connection Checklist
            </div>
            {[
              [
                '1. Get Meta Credentials',
                'Open developers.facebook.com → WhatsApp → Step 1 for Messaging Account ID (WABA ID) & Token.',
              ],
              [
                '2. Copy App Secret',
                'Go to App settings → Basic → Show App Secret from the same Meta App.',
              ],
              [
                '3. Verify Webhook',
                'After connecting, paste the generated Callback URL & Verify token into Meta Step 2.',
              ],
            ].map(([title, desc]) => (
              <div
                key={title}
                className="rounded-[12px] border border-newBorder/80 bg-newBgColorInner p-[12px]"
              >
                <div className="text-[13px] font-[700] text-btnText">{title}</div>
                <p className="mt-[2px] text-[12px] leading-[1.5] text-textItemBlur">{desc}</p>
              </div>
            ))}
          </div>
        </div>
      )}

      {accounts.map((account) => (
        <AccountCard
          key={account.id}
          account={account}
          manage={manage}
          members={members}
          api={api}
          busy={busy}
          run={run}
          reload={reload}
          edit={() => {
            setEdit(account);
            setShowForm(true);
          }}
        />
      ))}
    </div>
  );
}

function ConnectionForm({
  account,
  api,
  busy,
  run,
  reload,
  close,
}: Actions & { account?: Account; close: () => void }) {
  const [waba, setWaba] = useState(account?.waba_id ?? '');
  const [name, setName] = useState(account?.name ?? '');
  const [token, setToken] = useState('');
  const [secret, setSecret] = useState('');
  const [found, setFound] = useState<MetaNumber[]>([]);
  const [selected, setSelected] = useState<string[]>([]);
  const [discovered, setDiscovered] = useState(false);

  function discover(event: FormEvent) {
    event.preventDefault();
    void run(async () => {
      const result = await api<{ numbers: MetaNumber[] }>('/accounts/discover', 'POST', {
        waba_id: waba,
        access_token: token,
      });
      setFound(result.numbers);
      setSelected(
        result.numbers
          .filter((item) =>
            account?.numbers.some((existing) => existing.enabled && existing.phone_number_id === item.id)
          )
          .map((item) => item.id)
      );
      setDiscovered(true);
    });
  }

  return (
    <form
      className="wa-pop overflow-hidden rounded-[22px] border border-newBorder bg-newBgColorInner shadow-[0_14px_38px_-18px_rgba(20,20,23,0.16)]"
      onSubmit={discover}
    >
      <div className="relative overflow-hidden bg-[#141417] px-[24px] py-[20px] text-white">
        <div
          aria-hidden="true"
          className="pointer-events-none absolute -top-12 right-0 h-[140px] w-[180px] rounded-full bg-[#25D366]/25 blur-[50px]"
        />
        <div className="relative flex flex-wrap items-center justify-between gap-[10px]">
          <div>
            <h2 className="text-[18px] font-[800] tracking-[-0.02em]">
              {account ? 'Update account credentials' : 'Connect your Meta account'}
            </h2>
            <p className="text-[12.5px] text-white/65 mt-[2px]">
              Credentials are encrypted at rest and verified directly against Meta Graph API.
            </p>
          </div>
          <WaBadge tone="emerald">Encrypted Storage</WaBadge>
        </div>
      </div>

      <div className="p-[24px] space-y-[18px]">
        <div className="grid gap-[16px] sm:grid-cols-2">
          <WaField label="Account label" hint="Friendly name for your workspace (e.g. Support Desk)">
            <input
              className={waFieldClass}
              value={name}
              placeholder="e.g. Muonnuo WhatsApp"
              onChange={(event) => setName(event.target.value)}
              maxLength={120}
              required
            />
          </WaField>

          <WaField
            label="WhatsApp Business Account ID"
            hint="Messaging account ID from Meta WhatsApp Step 1"
          >
            <input
              className={waFieldClass + ' font-mono'}
              value={waba}
              readOnly={!!account}
              placeholder="e.g. 1251666140616010"
              onChange={(event) => {
                setWaba(event.target.value);
                setDiscovered(false);
              }}
              inputMode="numeric"
              pattern="[0-9]+"
              required
            />
          </WaField>

          <WaField
            label="Meta access token"
            hint="Generate token in API Setup or System Users (permanent)"
          >
            <input
              className={waFieldClass}
              type="password"
              autoComplete="new-password"
              placeholder="EAA..."
              value={token}
              onChange={(event) => {
                setToken(event.target.value);
                setDiscovered(false);
              }}
              required
            />
          </WaField>

          <WaField
            label={account?.webhook_url ? 'New Meta App Secret (optional)' : 'Meta App Secret'}
            hint="Meta App Settings → Basic → App Secret (required for signed webhooks)"
          >
            <input
              className={waFieldClass}
              type="password"
              autoComplete="new-password"
              placeholder="••••••••••••••••"
              value={secret}
              onChange={(event) => setSecret(event.target.value)}
              required={!account?.webhook_url}
            />
          </WaField>
        </div>

        <div className="flex flex-wrap items-center gap-[10px] pt-[4px]">
          <WaButton submit disabled={busy} variant="primary">
            {busy ? 'Discovering…' : 'Find numbers'}
          </WaButton>
          <WaButton onClick={close}>Cancel</WaButton>
        </div>

        {discovered && (
          <fieldset className="wa-pop space-y-[12px] rounded-[16px] border border-emerald-500/25 bg-emerald-500/[0.04] p-[18px]">
            <legend className="px-[8px] text-[12px] font-[700] uppercase tracking-[0.06em] text-emerald-700">
              Select business numbers
            </legend>
            {!found.length && (
              <p className="text-[13px] text-textItemBlur">
                Meta returned no eligible numbers for this account.
              </p>
            )}
            <div className="grid gap-[10px] sm:grid-cols-2">
              {found.map((item) => {
                const checked = selected.includes(item.id);
                return (
                  <label
                    key={item.id}
                    className={clsx(
                      'flex items-center gap-[12px] rounded-[14px] border p-[14px] text-[13.5px] cursor-pointer transition-all',
                      checked
                        ? 'border-emerald-500 bg-newBgColorInner shadow-xs'
                        : 'border-newBorder bg-newBgColorInner/70 hover:border-emerald-500/40'
                    )}
                  >
                    <input
                      type="checkbox"
                      className="h-[16px] w-[16px] accent-[#10B981]"
                      checked={checked}
                      onChange={(event) =>
                        setSelected(
                          event.target.checked
                            ? [...selected, item.id]
                            : selected.filter((id) => id !== item.id)
                        )
                      }
                    />
                    <div>
                      <div className="font-[700] text-btnText">{item.display_phone_number}</div>
                      <div className="text-[12px] text-textItemBlur">
                        {item.verified_name || item.id}
                      </div>
                    </div>
                  </label>
                );
              })}
            </div>

            <div className="pt-[4px]">
              <WaButton
                variant="brand"
                disabled={
                  busy || !selected.length || !name.trim() || (!secret && !account?.webhook_url)
                }
                onClick={() =>
                  void run(async () => {
                    await api('/accounts', 'POST', {
                      waba_id: waba,
                      name,
                      access_token: token,
                      app_secret: secret || null,
                      numbers: selected,
                    });
                    close();
                    reload();
                  }, 'WhatsApp account saved.')
                }
              >
                Verify and connect
              </WaButton>
            </div>
          </fieldset>
        )}
      </div>
    </form>
  );
}

function AccountCard({
  account,
  manage,
  members,
  api,
  busy,
  run,
  reload,
  edit,
}: Actions & {
  account: Account;
  manage: boolean;
  members: Member[];
  edit: () => void;
}) {
  const [available, setAvailable] = useState<MetaNumber[]>();
  const endpoint = '/accounts/' + account.id;

  return (
    <section className={waPanelClass + ' wa-card-hover space-y-[18px]'}>
      <div className="flex flex-wrap items-start justify-between gap-[14px] border-b border-newBorder pb-[16px]">
        <div className="space-y-[4px]">
          <div className="flex flex-wrap items-center gap-[10px]">
            <h2 className="text-[18px] font-[800] text-btnText">{account.name}</h2>
            <WaBadge tone={account.connected ? 'emerald' : 'amber'} pulse={account.connected}>
              {account.connected ? 'Credentials saved' : 'Disconnected'}
            </WaBadge>
          </div>
          <p className="font-mono text-[12px] text-textItemBlur">WABA ID: {account.waba_id}</p>
        </div>

        {manage && (
          <div className="flex flex-wrap gap-[8px]">
            <WaButton disabled={busy} onClick={edit}>
              {account.connected ? 'Replace credentials' : 'Reconnect'}
            </WaButton>
            {account.connected && (
              <>
                <WaButton
                  disabled={busy}
                  onClick={() =>
                    void run(async () =>
                      setAvailable((await api<{ numbers: MetaNumber[] }>(endpoint + '/numbers')).numbers)
                    )
                  }
                >
                  + Add number
                </WaButton>
                <WaButton
                  disabled={busy}
                  onClick={() => {
                    if (window.confirm('Disconnect all numbers on this WhatsApp account?')) {
                      void run(async () => {
                        await api(endpoint, 'DELETE');
                        reload();
                      }, 'Account disconnected.');
                    }
                  }}
                >
                  Disconnect account
                </WaButton>
              </>
            )}
          </div>
        )}
      </div>

      {account.webhook_url && (
        <details
          open={!account.verified_at}
          className="rounded-[16px] border border-newBorder bg-newBgColor p-[16px]"
        >
          <summary className="flex cursor-pointer items-center justify-between text-[13.5px] font-[700] text-btnText">
            <span>Webhook {account.verified_at ? 'verified' : 'setup required'}</span>
            <WaBadge tone={account.verified_at ? 'emerald' : 'amber'}>
              {account.verified_at ? 'Verified' : 'Action Needed'}
            </WaBadge>
          </summary>
          <div className="mt-[14px] grid gap-[12px]">
            <p className="text-[12.5px] leading-[1.55] text-textItemBlur">
              In Meta&apos;s WhatsApp configuration (Step 2), set this callback and token, then
              subscribe to the <code>messages</code> field and the WABA.
            </p>
            <CopyReadOnlyField label="Callback URL" value={account.webhook_url} />
            <CopyReadOnlyField label="Verify token" value={account.verify_token ?? ''} />
          </div>
        </details>
      )}

      {available && (
        <div className="wa-pop flex flex-wrap items-center gap-[10px] rounded-[14px] border border-emerald-500/25 bg-emerald-500/[0.04] p-[14px]">
          {available
            .filter(
              (item) =>
                !account.numbers.some(
                  (current) => current.enabled && current.phone_number_id === item.id
                )
            )
            .map((item) => (
              <WaButton
                key={item.id}
                variant="primary"
                disabled={busy}
                onClick={() =>
                  void run(async () => {
                    await api(endpoint + '/numbers', 'POST', { phone_number_id: item.id });
                    reload();
                  }, 'Number connected.')
                }
              >
                Add {item.display_phone_number}
              </WaButton>
            ))}
          {!available.some(
            (item) =>
              !account.numbers.some(
                (current) => current.enabled && current.phone_number_id === item.id
              )
          ) && (
              <p className="text-[13px] text-textItemBlur">No additional numbers available.</p>
            )}
          <WaButton onClick={() => setAvailable(undefined)}>Done</WaButton>
        </div>
      )}

      <ul className="space-y-[10px]">
        {account.numbers.map((number) => (
          <li
            key={number.id}
            className={waSubCardClass + ' flex flex-wrap items-center justify-between gap-[12px]'}
          >
            <div className="space-y-[4px]">
              <div className="flex flex-wrap items-center gap-[8px]">
                <strong className="text-[14px] text-btnText">
                  {number.label || number.display_number}
                </strong>
                <WaBadge tone={number.enabled ? 'emerald' : 'neutral'} pulse={number.enabled}>
                  {number.enabled ? 'Enabled' : 'Disconnected'}
                </WaBadge>
              </div>
              <div className="text-[12px] text-textItemBlur">
                {number.display_number}
                {number.last_event_at && ' · Webhook event ' + date(number.last_event_at)}
              </div>
            </div>

            {manage && (
              <form
                className="flex flex-wrap items-center gap-[8px]"
                key={number.members.join(',')}
                onSubmit={(event) => {
                  event.preventDefault();
                  const values = new FormData(event.currentTarget);
                  void run(async () => {
                    await api('/numbers/' + number.id, 'PATCH', {
                      label: values.get('label'),
                      members: values.getAll('members'),
                    });
                    reload();
                  });
                }}
              >
                <input
                  aria-label={'Label for ' + number.display_number}
                  name="label"
                  className={waFieldClass + ' w-[170px] py-[7px] text-[12.5px]'}
                  defaultValue={number.label ?? ''}
                  placeholder="Number label"
                  maxLength={120}
                />
                {members.length > 0 && (
                  <details className="rounded-[12px] border border-newBorder bg-newBgColorInner px-[12px] py-[7px] text-[12.5px]">
                    <summary className="cursor-pointer font-[600] text-btnText">Agent access</summary>
                    <div className="mt-[8px] space-y-[4px]">
                      {members.map((member) => (
                        <label key={member.id} className="flex items-center gap-[8px] text-[12px]">
                          <input
                            name="members"
                            type="checkbox"
                            className="accent-[#10B981]"
                            value={member.id}
                            defaultChecked={number.members.includes(member.id)}
                          />
                          {member.email}
                        </label>
                      ))}
                    </div>
                  </details>
                )}
                <WaButton disabled={busy} submit>
                  Save number settings
                </WaButton>
                {number.enabled && (
                  <WaButton
                    disabled={busy}
                    onClick={() => {
                      if (
                        window.confirm('Disconnect this number? Its history will be kept.')
                      ) {
                        void run(async () => {
                          await api('/numbers/' + number.id, 'PATCH', { enabled: false });
                          reload();
                        }, 'Number disconnected.');
                      }
                    }}
                  >
                    Disconnect number
                  </WaButton>
                )}
              </form>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}

function Pagination({
  page,
  last,
  change,
}: {
  page: number;
  last: number;
  change: (page: number) => void;
}) {
  return last > 1 ? (
    <div className="flex items-center justify-between pt-[8px] text-[12.5px] text-textItemBlur">
      <span>
        Page <strong className="text-btnText">{page}</strong> of{' '}
        <strong className="text-btnText">{last}</strong>
      </span>
      <div className="flex items-center gap-[8px]">
        <WaButton disabled={page <= 1} onClick={() => change(page - 1)}>
          Previous
        </WaButton>
        <WaButton disabled={page >= last} onClick={() => change(page + 1)}>
          Next
        </WaButton>
      </div>
    </div>
  ) : null;
}

function Inbox({
  numberId,
  refresh,
  selectedContact,
  onSelectContact,
  hasActiveNumber,
  onCompose,
  ...actions
}: Actions & {
  numberId?: string;
  refresh: number;
  selectedContact?: Contact;
  onSelectContact: (contact?: Contact) => void;
  hasActiveNumber: boolean;
  onCompose: (target?: ComposeTarget) => void;
}) {
  const { api } = actions;
  const [contact, setContact] = useState<Contact | undefined>(selectedContact);
  const [page, setPage] = useState(1);
  const [poll, setPoll] = useState(0);
  useEffect(() => {
    if (selectedContact) {
      setContact(selectedContact);
    }
  }, [selectedContact]);
  useEffect(() => {
    const timer = window.setInterval(() => {
      if (!document.hidden) setPoll((value) => value + 1);
    }, 15000);
    return () => window.clearInterval(timer);
  }, []);
  const load = useCallback(
    () =>
      api<Page<Contact>>(
        '/contacts?page=' + page + (numberId ? '&number_id=' + numberId : '') + '&inbox=1'
      ),
    [api, numberId, page]
  );
  const threads = useLoad(load, refresh + poll);
  const current = threads.data?.data.find((row) => row.id === contact?.id) ?? contact;

  return (
    <div className="grid gap-[18px] md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)] items-start">
      <section className={waPanelClass + ' space-y-[12px]'} aria-label="Conversations">
        <div className="flex flex-wrap items-center justify-between gap-[8px] border-b border-newBorder pb-[10px]">
          <div>
            <h2 className="text-[15px] font-[800] text-btnText">Conversations</h2>
            <span className="text-[11px] font-[600] text-textItemBlur">Auto-sync 15s</span>
          </div>
          {hasActiveNumber && (
            <WaButton
              variant="primary"
              className="px-[11px] py-[6px] text-[12px]"
              onClick={() => onCompose(numberId ? { numberId } : undefined)}
            >
              + New message
            </WaButton>
          )}
        </div>
        <WaFeedback loading={threads.loading && !threads.data} error={threads.error} />
        {threads.data?.data.length === 0 && (
          <div className="rounded-[14px] border border-dashed border-newBorder bg-newBgColor p-[20px] text-center space-y-[10px]">
            <p className="text-[13px] text-textItemBlur">
              No conversations for the selected numbers yet.
            </p>
            {hasActiveNumber && (
              <WaButton
                variant="brand"
                onClick={() => onCompose(numberId ? { numberId } : undefined)}
              >
                Send a WhatsApp message
              </WaButton>
            )}
          </div>
        )}
        <div className="space-y-[8px]">
          {threads.data?.data.map((row) => {
            const selected = current?.id === row.id;
            return (
              <button
                type="button"
                key={row.id}
                className={clsx(
                  'block w-full rounded-[14px] border p-[12px] text-left transition-all duration-150 cursor-pointer',
                  selected
                    ? 'border-[#10B981] bg-emerald-500/[0.06] shadow-xs'
                    : 'border-newBorder bg-newBgColor/60 hover:border-[#10B981]/35 hover:bg-newBgColor'
                )}
                onClick={() => {
                  setContact(row);
                  onSelectContact(row);
                }}
              >
                <div className="flex items-center justify-between gap-[8px]">
                  <strong className="text-[13.5px] text-btnText truncate">
                    {row.name || '+' + row.recipient}
                  </strong>
                  {row.unread > 0 && <WaBadge tone="brand">{row.unread} unread</WaBadge>}
                </div>
                <span className="mt-[4px] block text-[11.5px] text-textItemBlur">
                  {row.account_name} &middot; {row.label || row.display_number} &middot;{' '}
                  {row.resolved ? 'Resolved' : 'Open'}
                  {row.assignee && ' · ' + row.assignee}
                  {row.chatbot_handoff ? ' · Team handling' : ''}
                </span>
              </button>
            );
          })}
        </div>
        <Pagination page={page} last={threads.data?.last_page ?? 1} change={setPage} />
      </section>

      {current ? (
        <Conversation
          key={current.id}
          contact={current}
          refresh={refresh + poll}
          onCompose={onCompose}
          {...actions}
        />
      ) : (
        <div className={waPanelClass + ' flex min-h-[320px] flex-col items-center justify-center text-center'}>
          <div className="flex h-[48px] w-[48px] items-center justify-center rounded-full bg-emerald-500/10 text-emerald-600 mb-[12px]">
            <TabIcon tab="Inbox" />
          </div>
          <p className="text-[15px] font-[700] text-btnText">Select or start a conversation.</p>
          <p className="mt-[4px] text-[12.5px] text-textItemBlur max-w-[320px]">
            Choose any customer thread from the left panel or start a new WhatsApp message to any
            phone number.
          </p>
          {hasActiveNumber && (
            <div className="mt-[16px]">
              <WaButton
                variant="brand"
                onClick={() => onCompose(numberId ? { numberId } : undefined)}
              >
                + Send WhatsApp message
              </WaButton>
            </div>
          )}
        </div>
      )}
    </div>
  );
}

function Conversation({
  contact,
  refresh,
  onCompose,
  api,
  busy,
  run,
  reload,
}: Actions & {
  contact: Contact;
  refresh: number;
  onCompose: (target?: ComposeTarget) => void;
}) {
  const fetchApi = useFetch();
  const [page, setPage] = useState(1);
  const [text, setText] = useState('');
  const [showTemplates, setShowTemplates] = useState(false);
  const endpoint = '/contacts/' + contact.id;
  const load = useCallback(
    () => api<MessagePage>(endpoint + '/messages?page=' + page),
    [api, endpoint, page]
  );
  const messages = useLoad(load, refresh);
  const expires = contact.last_inbound_at
    ? utcDate(contact.last_inbound_at).getTime() + 86400000
    : 0;
  const open = expires > Date.now();
  const handoff = messages.data?.chatbot_handoff ?? !!contact.chatbot_handoff;

  return (
    <section className={waPanelClass + ' space-y-[16px]'}>
      <div className="flex flex-wrap items-start justify-between gap-[12px] border-b border-newBorder pb-[14px]">
        <div>
          <div className="flex flex-wrap items-center gap-[8px]">
            <h2 className="text-[17px] font-[800] text-btnText">
              {contact.name || '+' + contact.recipient}
            </h2>
            <WaBadge tone={open ? 'emerald' : 'amber'}>
              {open ? 'Replies open until ' + new Date(expires).toLocaleString() : 'Template required'}
            </WaBadge>
          </div>
          <p className="mt-[3px] text-[12px] text-textItemBlur">
            Via {contact.label || contact.display_number}
          </p>
        </div>
        <div className="flex flex-wrap gap-[8px]">
          <WaButton
            disabled={busy}
            onClick={() =>
              void run(async () => {
                await api(endpoint, 'PATCH', { resolved: !contact.resolved });
                reload();
              })
            }
          >
            {contact.resolved ? 'Reopen' : 'Resolve'}
          </WaButton>
          {contact.unread > 0 && (
            <WaButton
              disabled={busy}
              onClick={() =>
                void run(async () => {
                  await api(endpoint, 'PATCH', { mark_read: true });
                  reload();
                })
              }
            >
              Mark Read
            </WaButton>
          )}
          <WaButton
            disabled={busy}
            onClick={() =>
              void run(
                async () => {
                  await api(endpoint + '/chatbot', 'PATCH', { handoff: !handoff });
                  reload();
                },
                handoff
                  ? 'Automation can start again on the next keyword.'
                  : 'Team handoff enabled for this conversation.'
              )
            }
          >
            {handoff ? 'Return to automation' : 'Take over chat'}
          </WaButton>
        </div>
      </div>

      {messages.data?.can_assign && (
        <div className="max-w-xs">
          <WaField label="Assigned to">
            <select
              className={waFieldClass}
              value={contact.assignee_id ?? ''}
              disabled={busy}
              onChange={(event) => {
                const assignee = event.target.value;
                void run(async () => {
                  await api(endpoint, 'PATCH', { assignee_id: assignee || null });
                  reload();
                });
              }}
            >
              <option value="">Unassigned</option>
              {messages.data.assignees.map((agent) => (
                <option key={agent.id} value={agent.id}>
                  {agent.email}
                </option>
              ))}
            </select>
          </WaField>
        </div>
      )}

      <WaFeedback loading={messages.loading && !messages.data} error={messages.error} />

      <ol className="max-h-96 space-y-[10px] overflow-y-auto rounded-[18px] border border-newBorder bg-newBgColor p-[16px]">
        {[...(messages.data?.data ?? [])].reverse().map((message) => (
          <li
            key={message.id}
            className={clsx(
              'wa-pop max-w-[86%] rounded-[16px] border p-[12px] shadow-xs',
              message.direction === 'outbound'
                ? 'ml-auto border-emerald-500/25 bg-emerald-500/[0.12]'
                : message.direction === 'internal'
                  ? 'mx-auto border-amber-500/30 bg-amber-500/[0.12]'
                  : 'mr-auto border-newBorder bg-newBgColorInner'
            )}
          >
            {message.direction === 'internal' && (
              <p className="mb-[4px] text-[11px] font-[700] uppercase tracking-wider text-amber-800">
                Internal note
              </p>
            )}
            <p className="whitespace-pre-wrap break-words text-[13.5px] leading-[1.55] text-btnText">
              {message.body || '[' + message.kind + ']'}
            </p>
            {message.media_id && (
              <div className="mt-[8px]">
                <WaButton
                  disabled={busy}
                  onClick={() =>
                    void run(async () => {
                      const response = await fetchApi(
                        '/whatsapp' + endpoint + '/messages/' + message.id + '/media'
                      );
                      if (!response.ok) throw new Error('The attachment is unavailable.');
                      const url = URL.createObjectURL(await response.blob());
                      const anchor = document.createElement('a');
                      anchor.href = url;
                      anchor.download = 'whatsapp-' + message.kind + '-' + message.id;
                      anchor.click();
                      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
                    })
                  }
                >
                  Download attachment
                </WaButton>
              </div>
            )}
            <p className="mt-[6px] text-[11px] text-textItemBlur">
              {date(message.occurred_at)} &middot; {message.status}
              {message.error_code && ' · Meta ' + message.error_code}
            </p>
          </li>
        ))}
      </ol>

      <Pagination page={page} last={messages.data?.last_page ?? 1} change={setPage} />

      {open && (
        <form
          className="grid gap-[10px]"
          onSubmit={(event) => {
            event.preventDefault();
            void run(async () => {
              await api(endpoint + '/messages', 'POST', { text });
              setText('');
              setPage(1);
              reload();
            }, 'Reply submitted to Meta.');
          }}
        >
          <WaField label="Reply">
            <textarea
              className={waFieldClass}
              value={text}
              placeholder="Write your reply message…"
              onChange={(event) => setText(event.target.value)}
              maxLength={4096}
              required
            />
          </WaField>
          <div>
            <WaButton submit variant="primary" disabled={busy || !text.trim()}>
              Send reply
            </WaButton>
          </div>
        </form>
      )}

      {open && (
        <details className={waSubCardClass}>
          <summary className="cursor-pointer text-[13px] font-[700] text-btnText">
            Send an attachment
          </summary>
          <form
            className="mt-[12px] grid gap-[10px]"
            onSubmit={(event) => {
              event.preventDefault();
              const form = event.currentTarget;
              const data = new FormData(form);
              void run(async () => {
                await api(endpoint + '/media', 'POST', data);
                form.reset();
                reload();
              }, 'Attachment submitted to Meta.');
            }}
          >
            <WaField label="JPEG, PNG, PDF or MP4">
              <input
                type="file"
                name="file"
                className={waFieldClass}
                accept="image/jpeg,image/png,application/pdf,video/mp4"
                required
              />
            </WaField>
            <WaField label="Caption">
              <input name="caption" className={waFieldClass} maxLength={1024} />
            </WaField>
            <div>
              <WaButton submit disabled={busy}>
                Send attachment
              </WaButton>
            </div>
          </form>
        </details>
      )}

      {!open && !contact.opted_out_at && (
        <div className="flex flex-wrap items-center justify-between gap-[10px] rounded-[14px] border border-amber-500/25 bg-amber-500/[0.06] px-[14px] py-[10px] text-[12.5px]">
          <span className="text-amber-900">
            No inbound customer reply in the last 24h. Send an approved template or compose a
            direct message.
          </span>
          <WaButton
            variant="primary"
            className="px-[12px] py-[6px] text-[12px]"
            onClick={() =>
              onCompose({
                numberId: contact.number_id,
                recipient: '+' + contact.recipient,
                name: contact.name ?? undefined,
              })
            }
          >
            Compose message
          </WaButton>
        </div>
      )}

      {contact.opted_in_at && !contact.opted_out_at && (
        <WaButton onClick={() => setShowTemplates(!showTemplates)}>
          {showTemplates ? 'Hide templates' : 'Send approved template'}
        </WaButton>
      )}

      {showTemplates && contact.opted_in_at && !contact.opted_out_at && (
        <div className={waSubCardClass}>
          <TemplateSender
            numberId={contact.number_id}
            contactId={contact.id}
            {...{ api, busy, run, reload }}
          />
        </div>
      )}

      <details className={waSubCardClass}>
        <summary className="cursor-pointer text-[13px] font-[700] text-btnText">
          Add internal note
        </summary>
        <form
          className="mt-[12px] grid gap-[10px]"
          onSubmit={(event) => {
            event.preventDefault();
            const form = event.currentTarget;
            const note = new FormData(form).get('text');
            void run(async () => {
              await api(endpoint + '/notes', 'POST', { text: note });
              form.reset();
              setPage(1);
              reload();
            }, 'Internal note saved.');
          }}
        >
          <WaField label="Note">
            <textarea name="text" className={waFieldClass} required maxLength={4096} />
          </WaField>
          <div>
            <WaButton submit disabled={busy}>
              Save internal note
            </WaButton>
          </div>
        </form>
      </details>
    </section>
  );
}

function Contacts({
  number,
  manage,
  refresh,
  onCompose,
  api,
  busy,
  run,
  reload,
}: Actions & {
  number: Phone;
  manage: boolean;
  refresh: number;
  onCompose: (target?: ComposeTarget) => void;
}) {
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Contact>();
  const load = useCallback(
    () => api<Page<Contact>>('/contacts?number_id=' + number.id + '&page=' + page),
    [api, number.id, page]
  );
  const contacts = useLoad(load, refresh);

  return (
    <section className={waPanelClass + ' space-y-[18px]'}>
      <div className="flex flex-wrap items-center justify-between gap-[12px] border-b border-newBorder pb-[12px]">
        <div>
          <h2 className="text-[18px] font-[800] text-btnText">Contacts and consent</h2>
          <p className="text-[12.5px] text-textItemBlur">
            Manage opt-in consent or send a direct WhatsApp message to any contact.
          </p>
        </div>
        {number.enabled && (
          <WaButton variant="brand" onClick={() => onCompose({ numberId: number.id })}>
            + Send message
          </WaButton>
        )}
      </div>

      {manage && (
        <div className={waSubCardClass}>
          <ContactForm
            key={editing?.id ?? 'new'}
            numberId={number.id}
            editing={editing}
            clear={() => setEditing(undefined)}
            {...{ api, busy, run, reload }}
          />
        </div>
      )}

      <WaFeedback loading={contacts.loading && !contacts.data} error={contacts.error} />
      {contacts.data?.data.length === 0 && (
        <p className="rounded-[14px] border border-dashed border-newBorder bg-newBgColor p-[24px] text-center text-[13px] text-textItemBlur">
          No contacts for this number.
        </p>
      )}

      <div className="space-y-[8px]">
        {contacts.data?.data.map((row) => (
          <div
            key={row.id}
            className="wa-card-hover flex flex-wrap items-center justify-between gap-[10px] rounded-[14px] border border-newBorder bg-newBgColor/60 px-[16px] py-[12px] text-[13.5px]"
          >
            <div className="flex flex-wrap items-center gap-[10px]">
              <strong className="text-btnText">{row.name || '+' + row.recipient}</strong>
              <WaBadge
                tone={
                  row.opted_out_at ? 'rose' : row.opted_in_at ? 'emerald' : 'neutral'
                }
              >
                {row.opted_out_at
                  ? 'Opted out'
                  : row.opted_in_at
                    ? 'Opted in'
                    : 'Consent unrecorded'}
              </WaBadge>
            </div>
            <div className="flex flex-wrap items-center gap-[8px]">
              {number.enabled && !row.opted_out_at && (
                <WaButton
                  variant="primary"
                  onClick={() =>
                    onCompose({
                      numberId: number.id,
                      recipient: '+' + row.recipient,
                      name: row.name ?? undefined,
                    })
                  }
                >
                  Send message
                </WaButton>
              )}
              {manage && <WaButton onClick={() => setEditing(row)}>Edit consent</WaButton>}
            </div>

            +          </div>
        ))}
      </div>

      <Pagination page={page} last={contacts.data?.last_page ?? 1} change={setPage} />
    </section>
  );
}

function ContactForm({
  numberId,
  editing,
  clear,
  api,
  busy,
  run,
  reload,
}: Actions & { numberId: string; editing?: Contact; clear: () => void }) {
  const [consent, setConsent] = useState('unchanged');
  return (
    <form
      className="grid gap-[14px] sm:grid-cols-2"
      onSubmit={(event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const values = Object.fromEntries(new FormData(form));
        void run(async () => {
          await api('/contacts', 'POST', { ...values, number_id: numberId, consent });
          form.reset();
          setConsent('unchanged');
          clear();
          reload();
        }, 'Contact saved.');
      }}
    >
      <WaField label="Phone number">
        <input
          className={waFieldClass}
          name="recipient"
          type="tel"
          defaultValue={editing?.recipient ? '+' + editing.recipient : ''}
          placeholder="+919876543210"
          required
        />
      </WaField>
      <WaField label="Name">
        <input className={waFieldClass} name="name" defaultValue={editing?.name ?? ''} />
      </WaField>
      <WaField label="Messaging consent">
        <select
          className={waFieldClass}
          value={consent}
          onChange={(event) => setConsent(event.target.value)}
        >
          <option value="unchanged">Keep current consent</option>
          <option value="opt_in">Record opt-in</option>
          <option value="opt_out">Record opt-out</option>
        </select>
      </WaField>
      {consent === 'opt_in' && (
        <WaField label="Consent source">
          <input
            name="consent_source"
            className={waFieldClass}
            required
            placeholder="Checkout form or support request"
          />
        </WaField>
      )}
      <div className="flex gap-[8px] sm:col-span-2">
        <WaButton submit variant="primary" disabled={busy}>
          Save contact
        </WaButton>
        {editing && <WaButton onClick={clear}>Cancel</WaButton>}
      </div>
    </form>
  );
}

function useTemplates(api: Api, numberId: string, refresh = 0, enabled = true) {
  const load = useCallback(
    () =>
      enabled
        ? api<{ templates: Template[] }>('/numbers/' + numberId + '/templates')
        : Promise.resolve({ templates: [] }),
    [api, numberId, enabled]
  );
  return useLoad(load, refresh);
}

function TemplateSelect({
  templates,
  id,
  onChange,
}: {
  templates: Template[];
  id: string;
  onChange: (id: string) => void;
}) {
  return (
    <WaField label="Approved template">
      <select
        className={waFieldClass}
        value={id}
        onChange={(event) => onChange(event.target.value)}
        required
      >
        <option value="">Select a template</option>
        {templates
          .filter((item) => item.status === 'APPROVED')
          .map((item) => (
            <option key={item.id} value={item.id}>
              {item.name} &middot; {item.language}
            </option>
          ))}
      </select>
    </WaField>
  );
}

function templateVariables(template?: Template) {
  const body = template?.components?.find((component) => component.type === 'BODY')?.text ?? '';
  const variables = [
    ...new Set(Array.from(body.matchAll(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g), (match) => match[1])),
  ];
  return variables.every((variable) => /^\d+$/.test(variable))
    ? variables.sort((a, b) => Number(a) - Number(b))
    : variables;
}

function TemplateSender({
  numberId,
  contactId,
  api,
  busy,
  run,
  reload,
  choices,
}: Actions & { numberId: string; contactId?: string; choices?: Contact[] }) {
  const [id, setId] = useState('');
  const state = useTemplates(api, numberId);
  const template = state.data?.templates.find((item) => item.id === id);
  const variables = templateVariables(template);

  return (
    <form
      className="grid gap-[12px]"
      onSubmit={(event) => {
        event.preventDefault();
        if (!template) return;
        const form = new FormData(event.currentTarget);
        const target = contactId ?? form.get('contact');
        const parameters = variables.map((variable) => form.get(variable));
        void run(async () => {
          await api('/contacts/' + target + '/messages', 'POST', {
            template: template.name,
            language: template.language,
            parameters,
          });
          reload();
        }, 'Template submitted. Check the conversation for delivery.');
      }}
    >
      <WaFeedback loading={state.loading} error={state.error} />
      {!contactId && (
        <WaField label="Test recipient">
          <select name="contact" className={waFieldClass} required>
            <option value="">Select an opted-in contact</option>
            {choices?.map((row) => (
              <option key={row.id} value={row.id}>
                {row.name || '+' + row.recipient}
              </option>
            ))}
          </select>
        </WaField>
      )}
      <TemplateSelect templates={state.data?.templates ?? []} id={id} onChange={setId} />
      <div key={id} className="grid gap-[10px]">
        {variables.map((variable) => (
          <WaField key={variable} label={'Template variable ' + variable}>
            <input name={variable} className={waFieldClass} required />
          </WaField>
        ))}
      </div>
      <div>
        <WaButton submit variant="primary" disabled={busy || !template}>
          Send template
        </WaButton>
      </div>
    </form>
  );
}

function Templates({
  number,
  manage,
  refresh,
  ...actions
}: Actions & { number: Phone; manage: boolean; refresh: number }) {
  const { api, busy, run, reload } = actions;
  const templates = useTemplates(api, number.id, refresh, number.enabled);
  const load = useCallback(
    () => api<Page<Contact>>('/contacts?consented=1&number_id=' + number.id),
    [api, number.id]
  );
  const contacts = useLoad(load, refresh);

  return (
    <section className={waPanelClass + ' space-y-[16px]'}>
      <div className="border-b border-newBorder pb-[12px]">
        <h2 className="text-[18px] font-[800] text-btnText">Message templates</h2>
        <p className="text-[12.5px] text-textItemBlur">
          Browse Meta-approved templates, submit new ones, or dispatch test template sends.
        </p>
      </div>

      {!number.enabled && (
        <p className="rounded-[12px] border border-amber-500/25 bg-amber-500/10 p-[12px] text-[13px] font-[600] text-amber-800">
          Reconnect this number to load its templates.
        </p>
      )}

      <WaFeedback loading={templates.loading} error={templates.error} />

      <div className="space-y-[8px]">
        {templates.data?.templates.map((template) => (
          <details key={template.id} className={waSubCardClass}>
            <summary className="flex cursor-pointer flex-wrap items-center justify-between gap-[8px] text-[13.5px] font-[700] text-btnText">
              <span>
                {template.name}{' '}
                <span className="font-[500] text-textItemBlur">
                  &middot; {template.language} &middot; {template.category}
                </span>
              </span>
              <WaBadge
                tone={
                  template.status === 'APPROVED'
                    ? 'emerald'
                    : template.status === 'REJECTED'
                      ? 'rose'
                      : 'amber'
                }
              >
                {template.status}
              </WaBadge>
            </summary>
            <p className="mt-[10px] rounded-[12px] border border-newBorder bg-newBgColorInner p-[12px] whitespace-pre-wrap text-[13px] text-btnText">
              {template.components?.find((component) => component.type === 'BODY')?.text}
            </p>
          </details>
        ))}
      </div>

      {number.enabled && manage && (
        <details className={waSubCardClass}>
          <summary className="cursor-pointer text-[13.5px] font-[700] text-btnText">
            + Create a text template
          </summary>
          <form
            className="mt-[14px] grid gap-[12px] sm:grid-cols-2"
            onSubmit={(event) => {
              event.preventDefault();
              const form = event.currentTarget;
              const data = Object.fromEntries(new FormData(form));
              void run(async () => {
                await api('/numbers/' + number.id + '/templates', 'POST', data);
                form.reset();
                reload();
              }, 'Template submitted for Meta review.');
            }}
          >
            <WaField label="Template name">
              <input name="name" className={waFieldClass} required pattern="[a-z0-9_]+" />
            </WaField>
            <WaField label="Language code">
              <input name="language" className={waFieldClass} defaultValue="en_US" required />
            </WaField>
            <WaField label="Category">
              <select name="category" className={waFieldClass}>
                <option>UTILITY</option>
                <option>MARKETING</option>
              </select>
            </WaField>
            <WaField label="Message body">
              <textarea name="body" className={waFieldClass} required maxLength={1024} />
            </WaField>
            <div className="sm:col-span-2">
              <WaButton submit variant="primary" disabled={busy}>
                Submit to Meta
              </WaButton>
            </div>
          </form>
        </details>
      )}

      {number.enabled && (
        <details className={waSubCardClass}>
          <summary className="cursor-pointer text-[13.5px] font-[700] text-btnText">
            Send a test message
          </summary>
          <div className="mt-[12px] space-y-[10px]">
            <WaFeedback error={contacts.error} />
            <TemplateSender numberId={number.id} choices={contacts.data?.data} {...actions} />
          </div>
        </details>
      )}
    </section>
  );
}

function OperationsPanel({
  tab,
  number,
  manage,
  refresh,
  ...actions
}: Actions & {
  tab: 'Campaigns' | 'Automations' | 'Analytics';
  number: Phone;
  manage: boolean;
  refresh: number;
}) {
  const { api, busy, run, reload } = actions;
  const base = '/numbers/' + number.id;
  const load = useCallback(() => api<Operations>(base + '/operations'), [api, base]);
  const state = useLoad(load, refresh);

  return (
    <section className={waPanelClass + ' space-y-[18px]'}>
      <div className="border-b border-newBorder pb-[12px]">
        <h2 className="text-[18px] font-[800] text-btnText">{tab}</h2>
      </div>
      <WaFeedback loading={state.loading && !state.data} error={state.error} />

      {tab === 'Analytics' && (
        <div className="grid gap-[16px] sm:grid-cols-2">
          <div className={waSubCardClass + ' space-y-[10px]'}>
            <h3 className="text-[14px] font-[800] text-btnText">Message status</h3>
            <Counts counts={state.data?.counts ?? {}} />
          </div>
          <div className={waSubCardClass + ' space-y-[10px]'}>
            <h3 className="text-[14px] font-[800] text-btnText">
              Meta-reported billable messages
            </h3>
            <Counts counts={state.data?.billable ?? {}} />
          </div>
        </div>
      )}

      {tab === 'Campaigns' && (
        <>
          {manage && number.enabled && (
            <div className={waSubCardClass}>
              <CampaignForm numberId={number.id} refresh={refresh} {...actions} />
            </div>
          )}
          {state.data?.campaigns.length === 0 && (
            <p className="rounded-[14px] border border-dashed border-newBorder bg-newBgColor p-[22px] text-center text-[13px] text-textItemBlur">
              No campaigns for this number.
            </p>
          )}
          <div className="space-y-[10px]">
            {state.data?.campaigns.map((campaign) => (
              <div
                key={campaign.id}
                className={waSubCardClass + ' wa-card-hover flex flex-wrap items-center justify-between gap-[12px]'}
              >
                <div className="space-y-[6px]">
                  <div className="flex flex-wrap items-center gap-[8px]">
                    <strong className="text-[14.5px] text-btnText">{campaign.name}</strong>
                    <WaBadge
                      tone={
                        campaign.paused
                          ? 'amber'
                          : campaign.counts.pending || campaign.counts.processing
                            ? 'brand'
                            : 'emerald'
                      }
                    >
                      {campaign.paused
                        ? 'Paused'
                        : campaign.counts.pending || campaign.counts.processing
                          ? 'Scheduled'
                          : 'Processed'}
                    </WaBadge>
                  </div>
                  <p className="text-[12px] text-textItemBlur">{date(campaign.scheduled_at)}</p>
                  <Counts counts={campaign.counts} />
                </div>
                {manage && (
                  <WaButton
                    disabled={busy}
                    onClick={() =>
                      void run(async () => {
                        await api('/campaigns/' + campaign.id, 'PATCH', { paused: !campaign.paused });
                        reload();
                      })
                    }
                  >
                    {campaign.paused ? 'Resume' : 'Pause'}
                  </WaButton>
                )}
              </div>
            ))}
          </div>
        </>
      )}

      {tab === 'Automations' && (
        <>
          {manage && (
            <form
              className={waSubCardClass + ' grid gap-[14px] sm:grid-cols-2'}
              onSubmit={(event) => {
                event.preventDefault();
                const form = event.currentTarget;
                const values = Object.fromEntries(new FormData(form));
                void run(async () => {
                  await api(base + '/automations', 'POST', { ...values, enabled: true });
                  form.reset();
                  reload();
                }, 'Keyword reply saved.');
              }}
            >
              <WaField label="Incoming keyword">
                <input name="keyword" className={waFieldClass} placeholder="e.g. PRICE" required maxLength={100} />
              </WaField>
              <WaField label="Automatic reply">
                <textarea name="reply" className={waFieldClass} placeholder="Instant auto-reply message…" required maxLength={4096} />
              </WaField>
              <div className="sm:col-span-2">
                <WaButton submit variant="primary" disabled={busy}>
                  Save keyword reply
                </WaButton>
              </div>
            </form>
          )}
          {state.data?.automations.length === 0 && (
            <p className="rounded-[14px] border border-dashed border-newBorder bg-newBgColor p-[22px] text-center text-[13px] text-textItemBlur">
              No keyword replies for this number.
            </p>
          )}
          <div className="space-y-[10px]">
            {state.data?.automations.map((rule) => (
              <div
                key={rule.id}
                className={waSubCardClass + ' wa-card-hover flex flex-wrap items-center justify-between gap-[12px] text-[13.5px]'}
              >
                <div className="space-y-[6px]">
                  <div className="flex flex-wrap items-center gap-[8px]">
                    <code className="rounded-[8px] border border-[#10B981]/30 bg-emerald-500/10 px-[10px] py-[2px] font-mono text-[12px] font-[700] text-emerald-700">
                      {rule.keyword}
                    </code>
                    <WaBadge tone={rule.enabled ? 'emerald' : 'neutral'}>
                      {rule.enabled ? 'Enabled' : 'Disabled'}
                    </WaBadge>
                  </div>
                  <p className="text-[13px] text-textItemBlur">{rule.reply}</p>
                </div>
                {manage && (
                  <div className="flex gap-[8px]">
                    <WaButton
                      disabled={busy}
                      onClick={() =>
                        void run(async () => {
                          await api(base + '/automations', 'POST', {
                            keyword: rule.keyword,
                            reply: rule.reply,
                            enabled: !rule.enabled,
                          });
                          reload();
                        })
                      }
                    >
                      {rule.enabled ? 'Disable' : 'Enable'}
                    </WaButton>
                    <WaButton
                      disabled={busy}
                      onClick={() => {
                        if (window.confirm('Delete this keyword reply?')) {
                          void run(async () => {
                            await api('/automations/' + rule.id, 'DELETE');
                            reload();
                          });
                        }
                      }}
                    >
                      Delete
                    </WaButton>
                  </div>
                )}
              </div>
            ))}
          </div>
        </>
      )}
    </section>
  );
}

function Counts({ counts }: { counts: Record<string, number> }) {
  const entries = Object.entries(counts);
  if (!entries.length) {
    return <p className="text-[13px] text-textItemBlur">No message activity yet.</p>;
  }
  return (
    <div className="flex flex-wrap gap-[8px]">
      {entries.map(([status, count]) => (
        <div
          key={status}
          className="rounded-[12px] border border-newBorder bg-newBgColorInner px-[12px] py-[7px] text-[12px]"
        >
          <span className="capitalize text-textItemBlur">{status}: </span>
          <strong className="font-[800] text-btnText tabular-nums">{count}</strong>
        </div>
      ))}
    </div>
  );
}

function CampaignForm({
  numberId,
  refresh,
  api,
  busy,
  run,
  reload,
}: Actions & { numberId: string; refresh: number }) {
  const [templateId, setTemplateId] = useState('');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<string[]>([]);
  const templates = useTemplates(api, numberId, refresh);
  const load = useCallback(
    () => api<Page<Contact>>('/contacts?consented=1&number_id=' + numberId + '&page=' + page),
    [api, numberId, page]
  );
  const contacts = useLoad(load, refresh);
  const options =
    templates.data?.templates.filter((item) => item.category !== 'AUTHENTICATION') ?? [];
  const template = options.find((item) => item.id === templateId);
  const variables = templateVariables(template);

  return (
    <form
      className="space-y-[14px]"
      onSubmit={(event) => {
        event.preventDefault();
        if (!template || !selected.length) return;
        const form = event.currentTarget;
        const values = new FormData(form);
        const scheduled = new Date(String(values.get('scheduled_at'))).toISOString();
        void run(async () => {
          await api('/numbers/' + numberId + '/campaigns', 'POST', {
            name: values.get('name'),
            scheduled_at: scheduled,
            contacts: selected,
            template: template.name,
            language: template.language,
            parameters: variables.map((variable) => values.get(variable)),
          });
          form.reset();
          setSelected([]);
          setTemplateId('');
          reload();
        }, 'Campaign scheduled.');
      }}
    >
      <div className="grid gap-[12px] sm:grid-cols-2">
        <WaField label="Campaign name">
          <input name="name" className={waFieldClass} required maxLength={120} />
        </WaField>
        <WaField label="Schedule (your local time)">
          <input name="scheduled_at" type="datetime-local" className={waFieldClass} required />
        </WaField>
        <TemplateSelect templates={options} id={templateId} onChange={setTemplateId} />
      </div>

      {template && (
        <p className="rounded-[12px] border border-newBorder bg-newBgColorInner p-[12px] whitespace-pre-wrap text-[13px] text-btnText">
          {template.components?.find((component) => component.type === 'BODY')?.text}
        </p>
      )}

      <div key={templateId} className="grid gap-[10px] sm:grid-cols-2">
        {variables.map((variable) => (
          <WaField key={variable} label={'Shared value for ' + variable}>
            <input name={variable} className={waFieldClass} required />
          </WaField>
        ))}
      </div>

      <WaFeedback
        loading={contacts.loading && !contacts.data}
        error={contacts.error || templates.error}
      />

      <fieldset className="space-y-[8px]">
        <legend className="text-[12px] font-[700] uppercase tracking-[0.06em] text-textItemBlur">
          Opted-in contacts ({selected.length} selected)
        </legend>
        {contacts.data?.data.length === 0 && (
          <p className="text-[13px] text-textItemBlur">
            Record consent for a contact before scheduling.
          </p>
        )}
        <div className="grid gap-[6px] sm:grid-cols-2">
          {contacts.data?.data.map((row) => (
            <label
              key={row.id}
              className="flex items-center gap-[8px] rounded-[10px] border border-newBorder bg-newBgColorInner px-[12px] py-[8px] text-[13px] cursor-pointer"
            >
              <input
                type="checkbox"
                className="accent-[#10B981]"
                checked={selected.includes(row.id)}
                disabled={selected.length >= 500 && !selected.includes(row.id)}
                onChange={(event) =>
                  setSelected(
                    event.target.checked
                      ? [...selected, row.id]
                      : selected.filter((item) => item !== row.id)
                  )
                }
              />
              {row.name || '+' + row.recipient}
            </label>
          ))}
        </div>
      </fieldset>

      <Pagination page={page} last={contacts.data?.last_page ?? 1} change={setPage} />
      <WaButton submit variant="primary" disabled={busy || !selected.length || !template}>
        Schedule campaign
      </WaButton>
    </form>
  );
}
