import { useCallback, useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import WhatsAppChatbotBuilder from './WhatsAppChatbotBuilder';

type Api = <T>(path: string, method?: string, body?: object) => Promise<T>;
type Phone = { id: string; phone_number_id: string; display_number: string; label: string | null; enabled: boolean; last_event_at: string | null; members: string[] };
type Account = { id: string; name: string; waba_id: string; verified_at: string | null; connected: boolean; webhook_url: string | null; verify_token: string | null; numbers: Phone[] };
type Member = { id: string; email: string };
type Connections = { accounts: Account[]; can_manage: boolean; members: Member[] };
type MetaNumber = { id: string; display_phone_number: string; verified_name: string };
type Contact = { id: string; number_id: string; recipient: string; name: string | null; label: string | null; account_name: string; display_number: string; last_inbound_at: string | null; resolved: boolean; opted_in_at: string | null; opted_out_at: string | null; assignee_id: string | null; assignee: string | null; unread: number; chatbot_handoff: boolean | null };
type Message = { id: string; kind: string; body: string | null; direction: string; status: string; error_code: string | null; occurred_at: string; media_id: string | null };
type Template = { id: string; name: string; language: string; status: string; category: string; components?: { type: string; text?: string }[] };
type Page<T> = { data: T[]; current_page: number; last_page: number };
type MessagePage = Page<Message> & { assignees: Member[]; can_assign: boolean; chatbot_handoff: boolean };
type Campaign = { id: string; name: string; paused: boolean; scheduled_at: string; counts: Record<string, number> };
type Automation = { id: string; keyword: string; reply: string; enabled: boolean };
type Operations = { campaigns: Campaign[]; automations: Automation[]; counts: Record<string, number>; billable: Record<string, number> };

const field = 'min-w-0 rounded-md border border-current/20 bg-transparent px-3 py-2 text-sm';
const panel = 'space-y-4 rounded-lg border border-current/20 p-4';
const buttonClass = 'rounded-md border border-current/25 px-3 py-2 text-sm font-medium hover:bg-current/5 disabled:opacity-50';
const tabs = ['Connections', 'Inbox', 'Contacts', 'Templates', 'Campaigns', 'Automations', 'Chatbots', 'Analytics'] as const;
type Tab = typeof tabs[number];

function Button({ children, onClick, disabled, submit = false }: { children: ReactNode; onClick?: () => void; disabled?: boolean; submit?: boolean }) {
  return <button type={submit ? 'submit' : 'button'} className={buttonClass} onClick={onClick} disabled={disabled}>{children}</button>;
}

function Field({ label, children }: { label: string; children: ReactNode }) {
  return <label className="grid gap-1.5 text-sm font-medium">{label}{children}</label>;
}

function utcDate(value: string) {
  const normalized = value.replace(' ', 'T');
  return new Date(/Z$|[+-]\d{2}:\d{2}$/.test(normalized) ? normalized : normalized + 'Z');
}

function date(value: string) {
  return utcDate(value).toLocaleString();
}

function useLoad<T>(load: () => Promise<T>, refresh = 0) {
  const [state, setState] = useState<{ data?: T; error?: string; loading: boolean }>({ loading: true });
  useEffect(() => {
    let active = true;
    setState((previous) => ({ ...previous, error: undefined, loading: true }));
    load().then(
      (data) => { if (active) setState({ data, loading: false }); },
      (error: unknown) => { if (active) setState({ error: String(error instanceof Error ? error.message : error), loading: false }); },
    );
    return () => { active = false; };
  }, [load, refresh]);
  return state;
}

function Feedback({ loading, error }: { loading?: boolean; error?: string }) {
  if (error) return <p role="alert" className="text-sm text-red-500">{error}</p>;
  if (loading) return <p role="status" className="text-sm opacity-70">Loading…</p>;
  return null;
}

export default function WhatsAppPage() {
  const fetchApi = useFetch();
  const [tab, setTab] = useState<Tab>('Connections');
  const [numberId, setNumberId] = useState('');
  const [refresh, setRefresh] = useState(0);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const api: Api = useCallback(async <T,>(path: string, method = 'GET', body?: object) => {
    const response = await fetchApi('/whatsapp' + path, { method, ...(body ? { body: body instanceof FormData ? body : JSON.stringify(body) } : {}) });
    const data = await response.json();
    if (!response.ok) {
      throw new Error(Object.values(data.errors ?? {}).flat().join(' ') || data.message || 'WhatsApp request failed.');
    }
    return data as T;
  }, [fetchApi]);
  const load = useCallback(() => api<Connections>('/accounts'), [api]);
  const connections = useLoad(load, refresh);
  const numbers = connections.data?.accounts.flatMap((account) => account.numbers.map((number) => ({ ...number, account: account.name }))) ?? [];
  const number = numbers.find((item) => item.id === numberId) ?? (tab === 'Inbox' ? undefined : numbers.find((item) => item.enabled) ?? numbers[0]);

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

  return <main className="mx-auto w-full max-w-6xl space-y-5 p-4 sm:p-8">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <h1 className="text-2xl font-semibold">WhatsApp Business</h1>
      <Button onClick={reload}>Refresh</Button>
    </div>
    <nav aria-label="WhatsApp sections" className="flex flex-wrap gap-2">
      {tabs.filter((item) => item !== 'Chatbots' || connections.data?.can_manage).map((item) => <button type="button" key={item} aria-current={tab === item ? 'page' : undefined}
        className={buttonClass + (tab === item ? ' border-emerald-500 text-emerald-600' : '')}
        onClick={() => { setTab(item); setError(''); setNotice(''); }}>{item}</button>)}
    </nav>
    <Feedback loading={connections.loading && !connections.data} error={connections.error || error} />
    {notice && <p role="status" className="text-sm text-emerald-600">{notice}</p>}
    {connections.data && (tab === 'Connections' ? <ConnectionsPanel accounts={connections.data.accounts} manage={connections.data.can_manage} members={connections.data.members} {...actions} /> : <>
      {numbers.length ? <Field label="Business number"><select className={field} value={number?.id ?? ''} onChange={(event) => setNumberId(event.target.value)}>
        {tab === 'Inbox' && <option value="">All numbers</option>}
        {numbers.map((item) => <option key={item.id} value={item.id}>{item.account} · {item.label || item.display_number}{item.enabled ? '' : ' (disconnected)'}</option>)}
      </select></Field> : <p>Connect a business number to get started.</p>}
      {numbers.length > 0 && tab === 'Inbox' && <Inbox key={number?.id ?? 'all'} numberId={number?.id} refresh={refresh} {...actions} />}
      {number && tab === 'Contacts' && <Contacts key={number.id} number={number} manage={connections.data.can_manage} refresh={refresh} {...actions} />}
      {number && tab === 'Templates' && <Templates key={number.id} number={number} manage={connections.data.can_manage} refresh={refresh} {...actions} />}
      {number && tab === 'Chatbots' && connections.data.can_manage && <WhatsAppChatbotBuilder key={number.id} numberId={number.id} enabled={number.enabled} {...actions} />}
      {number && (tab === 'Campaigns' || tab === 'Automations' || tab === 'Analytics') && <OperationsPanel key={number.id + tab}
        tab={tab} number={number} manage={connections.data.can_manage} refresh={refresh} {...actions} />}
    </>)}
  </main>;
}

type Actions = { api: Api; busy: boolean; run: (work: () => Promise<unknown>, message?: string) => Promise<void>; reload: () => void };

function ConnectionsPanel({ accounts, manage, members, api, busy, run, reload }: Actions & { accounts: Account[]; manage: boolean; members: Member[] }) {
  const [edit, setEdit] = useState<Account>();
  const [showForm, setShowForm] = useState(false);
  return <div className="space-y-4">
    {manage && <Button onClick={() => { setEdit(undefined); setShowForm(true); }}>Add WhatsApp account</Button>}
    {manage && showForm && <ConnectionForm key={edit?.id ?? 'new'} account={edit} api={api} busy={busy} run={run} reload={reload} close={() => setShowForm(false)} />}
    {accounts.length === 0 && <p>No WhatsApp accounts connected.</p>}
    {accounts.map((account) => <AccountCard key={account.id} account={account} manage={manage} members={members} api={api} busy={busy} run={run} reload={reload}
      edit={() => { setEdit(account); setShowForm(true); }} />)}
  </div>;
}

function ConnectionForm({ account, api, busy, run, reload, close }: Actions & { account?: Account; close: () => void }) {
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
      const result = await api<{ numbers: MetaNumber[] }>('/accounts/discover', 'POST', { waba_id: waba, access_token: token });
      setFound(result.numbers);
      setSelected(result.numbers.filter((item) => account?.numbers.some((existing) => existing.enabled && existing.phone_number_id === item.id)).map((item) => item.id));
      setDiscovered(true);
    });
  }

  return <form className={panel} onSubmit={discover}>
    <h2 className="text-lg font-semibold">{account ? 'Update account credentials' : 'Connect your Meta account'}</h2>
    <div className="grid gap-3 sm:grid-cols-2">
      <Field label="Account label"><input className={field} value={name} onChange={(event) => setName(event.target.value)} maxLength={120} required /></Field>
      <Field label="WhatsApp Business Account ID"><input className={field} value={waba} readOnly={!!account} onChange={(event) => { setWaba(event.target.value); setDiscovered(false); }} inputMode="numeric" pattern="[0-9]+" required /></Field>
      <Field label="Meta access token"><input className={field} type="password" autoComplete="new-password" value={token} onChange={(event) => { setToken(event.target.value); setDiscovered(false); }} required /></Field>
      <Field label={account?.webhook_url ? 'New Meta App Secret (optional)' : 'Meta App Secret'}>
        <input className={field} type="password" autoComplete="new-password" value={secret} onChange={(event) => setSecret(event.target.value)} required={!account?.webhook_url} />
      </Field>
    </div>
    <div className="flex flex-wrap gap-2"><Button submit disabled={busy}>Find numbers</Button><Button onClick={close}>Cancel</Button></div>
    {discovered && <fieldset className="space-y-2">
      <legend className="font-medium">Select business numbers</legend>
      {!found.length && <p>Meta returned no eligible numbers for this account.</p>}
      {found.map((item) => <label className="flex items-center gap-2 text-sm" key={item.id}>
        <input type="checkbox" checked={selected.includes(item.id)} onChange={(event) => setSelected(event.target.checked ? [...selected, item.id] : selected.filter((id) => id !== item.id))} />
        {item.display_phone_number} · {item.verified_name || item.id}
      </label>)}
      <Button disabled={busy || !selected.length || !name.trim() || (!secret && !account?.webhook_url)} onClick={() => void run(async () => {
        await api('/accounts', 'POST', { waba_id: waba, name, access_token: token, app_secret: secret || null, numbers: selected });
        close(); reload();
      }, 'WhatsApp account saved.')}>Verify and connect</Button>
    </fieldset>}
  </form>;
}

function AccountCard({ account, manage, members, api, busy, run, reload, edit }: Actions & { account: Account; manage: boolean; members: Member[]; edit: () => void }) {
  const [available, setAvailable] = useState<MetaNumber[]>();
  const endpoint = '/accounts/' + account.id;
  return <section className={panel}>
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div><h2 className="text-lg font-semibold">{account.name}</h2><p className="text-sm opacity-70">Account {account.waba_id} · {account.connected ? 'Credentials saved' : 'Disconnected'}</p></div>
      {manage && <div className="flex flex-wrap gap-2">
        <Button disabled={busy} onClick={edit}>{account.connected ? 'Replace credentials' : 'Reconnect'}</Button>
        {account.connected && <><Button disabled={busy} onClick={() => void run(async () => setAvailable((await api<{ numbers: MetaNumber[] }>(endpoint + '/numbers')).numbers))}>Add number</Button>
          <Button disabled={busy} onClick={() => { if (window.confirm('Disconnect all numbers on this WhatsApp account?')) void run(async () => { await api(endpoint, 'DELETE'); reload(); }, 'Account disconnected.'); }}>Disconnect account</Button></>}
      </div>}
    </div>
    {account.webhook_url && <details open={!account.verified_at}>
      <summary className="cursor-pointer font-medium">Webhook {account.verified_at ? 'verified' : 'setup required'}</summary>
      <div className="mt-3 grid gap-3">
        <p className="text-sm">In Meta’s WhatsApp configuration, set this callback and token, then subscribe to the messages field and the WABA.</p>
        <Field label="Callback URL"><input className={field} value={account.webhook_url} readOnly onFocus={(event) => event.target.select()} /></Field>
        <Field label="Verify token"><input className={field} value={account.verify_token ?? ''} readOnly onFocus={(event) => event.target.select()} /></Field>
      </div>
    </details>}
    {available && <div className="flex flex-wrap items-center gap-2">
      {available.filter((item) => !account.numbers.some((current) => current.enabled && current.phone_number_id === item.id)).map((item) => <Button key={item.id} disabled={busy} onClick={() => void run(async () => {
        await api(endpoint + '/numbers', 'POST', { phone_number_id: item.id }); reload();
      }, 'Number connected.')}>Add {item.display_phone_number}</Button>)}
      {!available.some((item) => !account.numbers.some((current) => current.enabled && current.phone_number_id === item.id)) && <p>No additional numbers available.</p>}
      <Button onClick={() => setAvailable(undefined)}>Done</Button>
    </div>}
    <ul className="space-y-2">
      {account.numbers.map((number) => <li key={number.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
        <div><strong>{number.label || number.display_number}</strong> · {number.enabled ? 'Enabled' : 'Disconnected'}{number.last_event_at && ' · Webhook event ' + date(number.last_event_at)}</div>
        {manage && <form className="flex flex-wrap gap-2" key={number.members.join(',')} onSubmit={(event) => {
          event.preventDefault();
          const values = new FormData(event.currentTarget);
          void run(async () => { await api('/numbers/' + number.id, 'PATCH', { label: values.get('label'), members: values.getAll('members') }); reload(); });
        }}>
          <input aria-label={'Label for ' + number.display_number} name="label" className={field} defaultValue={number.label ?? ''} placeholder="Number label" maxLength={120} />
          {members.length > 0 && <details className="rounded border border-current/20 px-2 py-1">
            <summary className="cursor-pointer">Agent access</summary>
            {members.map((member) => <label key={member.id} className="flex items-center gap-2">
              <input name="members" type="checkbox" value={member.id} defaultChecked={number.members.includes(member.id)} />{member.email}
            </label>)}
          </details>}
          <Button disabled={busy} submit>Save number settings</Button>
          {number.enabled && <Button disabled={busy} onClick={() => { if (window.confirm('Disconnect this number? Its history will be kept.')) void run(async () => {
            await api('/numbers/' + number.id, 'PATCH', { enabled: false }); reload();
          }, 'Number disconnected.'); }}>Disconnect number</Button>}
        </form>}
      </li>)}
    </ul>
  </section>;
}

function Pagination({ page, last, change }: { page: number; last: number; change: (page: number) => void }) {
  return last > 1 ? <div className="flex items-center gap-2 text-sm">
    <Button disabled={page <= 1} onClick={() => change(page - 1)}>Previous</Button>
    <span>{page} / {last}</span>
    <Button disabled={page >= last} onClick={() => change(page + 1)}>Next</Button>
  </div> : null;
}

function Inbox({ numberId, refresh, ...actions }: Actions & { numberId?: string; refresh: number }) {
  const { api } = actions;
  const [contact, setContact] = useState<Contact>();
  const [page, setPage] = useState(1);
  const [poll, setPoll] = useState(0);
  useEffect(() => {
    const timer = window.setInterval(() => { if (!document.hidden) setPoll((value) => value + 1); }, 15000);
    return () => window.clearInterval(timer);
  }, []);
  const load = useCallback(() => api<Page<Contact>>('/contacts?page=' + page + (numberId ? '&number_id=' + numberId : '') + '&inbox=1'), [api, numberId, page]);
  const threads = useLoad(load, refresh + poll);
  const current = threads.data?.data.find((row) => row.id === contact?.id) ?? contact;
  return <div className="grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
    <section className={panel} aria-label="Conversations">
      <Feedback loading={threads.loading && !threads.data} error={threads.error} />
      {threads.data?.data.length === 0 && <p>No conversations for the selected numbers.</p>}
      {threads.data?.data.map((row) => <button type="button" key={row.id} className={'block w-full rounded p-2 text-left text-sm hover:bg-current/5 ' + (current?.id === row.id ? 'border border-emerald-500' : '')} onClick={() => setContact(row)}>
        <strong>{row.name || '+' + row.recipient}</strong>
        <span className="block opacity-70">{row.account_name} · {row.label || row.display_number} · {row.resolved ? 'Resolved' : 'Open'}
          {row.unread > 0 && ' · ' + row.unread + ' unread'}{row.assignee && ' · ' + row.assignee}{row.chatbot_handoff ? ' · Team handling' : ''}</span>
      </button>)}
      <Pagination page={page} last={threads.data?.last_page ?? 1} change={setPage} />
    </section>
    {current ? <Conversation key={current.id} contact={current} refresh={refresh + poll} {...actions} /> : <p className={panel}>Select a conversation.</p>}
  </div>;
}

function Conversation({ contact, refresh, api, busy, run, reload }: Actions & { contact: Contact; refresh: number }) {
  const fetchApi = useFetch();
  const [page, setPage] = useState(1);
  const [text, setText] = useState('');
  const [showTemplates, setShowTemplates] = useState(false);
  const endpoint = '/contacts/' + contact.id;
  const load = useCallback(() => api<MessagePage>(endpoint + '/messages?page=' + page), [api, endpoint, page]);
  const messages = useLoad(load, refresh);
  const expires = contact.last_inbound_at ? utcDate(contact.last_inbound_at).getTime() + 86400000 : 0;
  const open = expires > Date.now();
  const handoff = messages.data?.chatbot_handoff ?? !!contact.chatbot_handoff;
  return <section className={panel}>
    <div className="flex flex-wrap items-start justify-between gap-2">
      <div><h2 className="font-semibold">{contact.name || '+' + contact.recipient}</h2><p className="text-sm opacity-75">Via {contact.label || contact.display_number} · {open ? 'Replies open until ' + new Date(expires).toLocaleString() : 'Template required'}</p></div>
      <Button disabled={busy} onClick={() => void run(async () => { await api(endpoint, 'PATCH', { resolved: !contact.resolved }); reload(); })}>{contact.resolved ? 'Reopen' : 'Resolve'}</Button>
      {contact.unread > 0 && <Button disabled={busy} onClick={() => void run(async () => { await api(endpoint, 'PATCH', { mark_read: true }); reload(); })}>Mark read</Button>}
      <Button disabled={busy} onClick={() => void run(async () => {
        await api(endpoint + '/chatbot', 'PATCH', { handoff: !handoff }); reload();
      }, handoff ? 'Automation can start again on the next keyword.' : 'Team handoff enabled for this conversation.')}>{handoff ? 'Return to automation' : 'Take over chat'}</Button>
    </div>
    {messages.data?.can_assign && <Field label="Assigned to"><select className={field} value={contact.assignee_id ?? ''} disabled={busy}
      onChange={(event) => {
        const assignee = event.target.value;
        void run(async () => { await api(endpoint, 'PATCH', { assignee_id: assignee || null }); reload(); });
      }}>
      <option value="">Unassigned</option>
      {messages.data.assignees.map((agent) => <option key={agent.id} value={agent.id}>{agent.email}</option>)}
    </select></Field>}
    <Feedback loading={messages.loading && !messages.data} error={messages.error} />
    <ol className="max-h-96 space-y-2 overflow-y-auto">
      {[...(messages.data?.data ?? [])].reverse().map((message) => <li key={message.id} className={'max-w-[90%] rounded-md border border-current/10 p-2 ' + (message.direction === 'outbound' ? 'ml-auto bg-emerald-500/10' : message.direction === 'internal' ? 'mx-auto bg-amber-500/10' : 'mr-auto')}>
        {message.direction === 'internal' && <p className="text-xs font-medium">Internal note</p>}
        <p className="whitespace-pre-wrap break-words text-sm">{message.body || '[' + message.kind + ']'}</p>
        {message.media_id && <Button disabled={busy} onClick={() => void run(async () => {
          const response = await fetchApi('/whatsapp' + endpoint + '/messages/' + message.id + '/media');
          if (!response.ok) throw new Error('The attachment is unavailable.');
          const url = URL.createObjectURL(await response.blob());
          const anchor = document.createElement('a');
          anchor.href = url;
          anchor.download = 'whatsapp-' + message.kind + '-' + message.id;
          anchor.click();
          window.setTimeout(() => URL.revokeObjectURL(url), 1000);
        })}>Download attachment</Button>}
        <p className="text-xs opacity-70">{date(message.occurred_at)} · {message.status}{message.error_code && ' · Meta ' + message.error_code}</p>
      </li>)}
    </ol>
    <Pagination page={page} last={messages.data?.last_page ?? 1} change={setPage} />
    {open && <form className="grid gap-2" onSubmit={(event) => {
      event.preventDefault();
      void run(async () => { await api(endpoint + '/messages', 'POST', { text }); setText(''); setPage(1); reload(); }, 'Reply submitted to Meta.');
    }}>
      <Field label="Reply"><textarea className={field} value={text} onChange={(event) => setText(event.target.value)} maxLength={4096} required /></Field>
      <div><Button submit disabled={busy || !text.trim()}>Send reply</Button></div>
    </form>}
    {open && <details><summary className="cursor-pointer text-sm font-medium">Send an attachment</summary>
      <form className="mt-2 grid gap-2" onSubmit={(event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const data = new FormData(form);
        void run(async () => { await api(endpoint + '/media', 'POST', data); form.reset(); reload(); }, 'Attachment submitted to Meta.');
      }}>
        <Field label="JPEG, PNG, PDF or MP4"><input type="file" name="file" className={field} accept="image/jpeg,image/png,application/pdf,video/mp4" required /></Field>
        <Field label="Caption"><input name="caption" className={field} maxLength={1024} /></Field>
        <div><Button submit disabled={busy}>Send attachment</Button></div>
      </form>
    </details>}
    {contact.opted_in_at && !contact.opted_out_at && <Button onClick={() => setShowTemplates(!showTemplates)}>{showTemplates ? 'Hide templates' : 'Send approved template'}</Button>}
    {showTemplates && contact.opted_in_at && !contact.opted_out_at && <TemplateSender numberId={contact.number_id} contactId={contact.id} {...{ api, busy, run, reload }} />}
    <details><summary className="cursor-pointer text-sm font-medium">Add internal note</summary>
      <form className="mt-2 grid gap-2" onSubmit={(event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const note = new FormData(form).get('text');
        void run(async () => { await api(endpoint + '/notes', 'POST', { text: note }); form.reset(); setPage(1); reload(); }, 'Internal note saved.');
      }}>
        <Field label="Note"><textarea name="text" className={field} required maxLength={4096} /></Field>
        <div><Button submit disabled={busy}>Save internal note</Button></div>
      </form>
    </details>
  </section>;
}

function Contacts({ number, manage, refresh, api, busy, run, reload }: Actions & { number: Phone; manage: boolean; refresh: number }) {
  const [page, setPage] = useState(1);
  const [editing, setEditing] = useState<Contact>();
  const load = useCallback(() => api<Page<Contact>>('/contacts?number_id=' + number.id + '&page=' + page), [api, number.id, page]);
  const contacts = useLoad(load, refresh);
  return <section className={panel}>
    <h2 className="text-lg font-semibold">Contacts and consent</h2>
    {manage && <ContactForm key={editing?.id ?? 'new'} numberId={number.id} editing={editing} clear={() => setEditing(undefined)} {...{ api, busy, run, reload }} />}
    <Feedback loading={contacts.loading && !contacts.data} error={contacts.error} />
    {contacts.data?.data.length === 0 && <p>No contacts for this number.</p>}
    {contacts.data?.data.map((row) => <div key={row.id} className="flex flex-wrap items-center justify-between gap-2 border-t border-current/10 pt-2 text-sm">
      <span>{row.name || '+' + row.recipient} · {row.opted_out_at ? 'Opted out' : row.opted_in_at ? 'Opted in' : 'Consent unrecorded'}</span>
      {manage && <Button onClick={() => setEditing(row)}>Edit consent</Button>}
    </div>)}
    <Pagination page={page} last={contacts.data?.last_page ?? 1} change={setPage} />
  </section>;
}

function ContactForm({ numberId, editing, clear, api, busy, run, reload }: Actions & { numberId: string; editing?: Contact; clear: () => void }) {
  const [consent, setConsent] = useState('unchanged');
  return <form className="grid gap-3 sm:grid-cols-2" onSubmit={(event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const values = Object.fromEntries(new FormData(form));
    void run(async () => {
      await api('/contacts', 'POST', { ...values, number_id: numberId, consent });
      form.reset(); setConsent('unchanged'); clear(); reload();
    }, 'Contact saved.');
  }}>
    <Field label="Phone number"><input className={field} name="recipient" type="tel" defaultValue={editing?.recipient ? '+' + editing.recipient : ''} placeholder="+919876543210" required /></Field>
    <Field label="Name"><input className={field} name="name" defaultValue={editing?.name ?? ''} /></Field>
    <Field label="Messaging consent"><select className={field} value={consent} onChange={(event) => setConsent(event.target.value)}>
      <option value="unchanged">Keep current consent</option><option value="opt_in">Record opt-in</option><option value="opt_out">Record opt-out</option>
    </select></Field>
    {consent === 'opt_in' && <Field label="Consent source"><input name="consent_source" className={field} required placeholder="Checkout form or support request" /></Field>}
    <div className="flex gap-2 sm:col-span-2"><Button submit disabled={busy}>Save contact</Button>{editing && <Button onClick={clear}>Cancel</Button>}</div>
  </form>;
}

function useTemplates(api: Api, numberId: string, refresh = 0, enabled = true) {
  const load = useCallback(() => enabled ? api<{ templates: Template[] }>('/numbers/' + numberId + '/templates') : Promise.resolve({ templates: [] }), [api, numberId, enabled]);
  return useLoad(load, refresh);
}

function TemplateSelect({ templates, id, onChange }: { templates: Template[]; id: string; onChange: (id: string) => void }) {
  return <Field label="Approved template"><select className={field} value={id} onChange={(event) => onChange(event.target.value)} required>
    <option value="">Select a template</option>
    {templates.filter((item) => item.status === 'APPROVED').map((item) => <option key={item.id} value={item.id}>{item.name} · {item.language}</option>)}
  </select></Field>;
}

function templateVariables(template?: Template) {
  const body = template?.components?.find((component) => component.type === 'BODY')?.text ?? '';
  const variables = [...new Set(Array.from(body.matchAll(/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/g), (match) => match[1]))];
  return variables.every((variable) => /^\d+$/.test(variable)) ? variables.sort((a, b) => Number(a) - Number(b)) : variables;
}

function TemplateSender({ numberId, contactId, api, busy, run, reload, choices }: Actions & { numberId: string; contactId?: string; choices?: Contact[] }) {
  const [id, setId] = useState('');
  const state = useTemplates(api, numberId);
  const template = state.data?.templates.find((item) => item.id === id);
  const variables = templateVariables(template);
  return <form className="grid gap-2" onSubmit={(event) => {
    event.preventDefault();
    if (!template) return;
    const form = new FormData(event.currentTarget);
    const target = contactId ?? form.get('contact');
    const parameters = variables.map((variable) => form.get(variable));
    void run(async () => {
      await api('/contacts/' + target + '/messages', 'POST', { template: template.name, language: template.language, parameters }); reload();
    }, 'Template submitted. Check the conversation for delivery.');
  }}>
    <Feedback loading={state.loading} error={state.error} />
    {!contactId && <Field label="Test recipient"><select name="contact" className={field} required><option value="">Select an opted-in contact</option>
      {choices?.map((row) => <option key={row.id} value={row.id}>{row.name || '+' + row.recipient}</option>)}
    </select></Field>}
    <TemplateSelect templates={state.data?.templates ?? []} id={id} onChange={setId} />
    <div key={id} className="grid gap-2">{variables.map((variable) => <Field key={variable} label={'Template variable ' + variable}><input name={variable} className={field} required /></Field>)}</div>
    <div><Button submit disabled={busy || !template}>Send template</Button></div>
  </form>;
}

function Templates({ number, manage, refresh, ...actions }: Actions & { number: Phone; manage: boolean; refresh: number }) {
  const { api, busy, run, reload } = actions;
  const templates = useTemplates(api, number.id, refresh, number.enabled);
  const load = useCallback(() => api<Page<Contact>>('/contacts?consented=1&number_id=' + number.id), [api, number.id]);
  const contacts = useLoad(load, refresh);
  return <section className={panel}>
    <h2 className="text-lg font-semibold">Message templates</h2>
    {!number.enabled && <p>Reconnect this number to load its templates.</p>}
    <Feedback loading={templates.loading} error={templates.error} />
    {templates.data?.templates.map((template) => <details key={template.id} className="border-t border-current/10 pt-2 text-sm">
      <summary className="cursor-pointer">{template.name} · {template.language} · {template.category} · {template.status}</summary>
      <p className="mt-2 whitespace-pre-wrap">{template.components?.find((component) => component.type === 'BODY')?.text}</p>
    </details>)}
    {number.enabled && manage && <details className="space-y-3"><summary className="cursor-pointer font-medium">Create a text template</summary>
      <form className="grid gap-3 sm:grid-cols-2" onSubmit={(event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const data = Object.fromEntries(new FormData(form));
        void run(async () => { await api('/numbers/' + number.id + '/templates', 'POST', data); form.reset(); reload(); }, 'Template submitted for Meta review.');
      }}>
        <Field label="Template name"><input name="name" className={field} required pattern="[a-z0-9_]+" /></Field>
        <Field label="Language code"><input name="language" className={field} defaultValue="en_US" required /></Field>
        <Field label="Category"><select name="category" className={field}><option>UTILITY</option><option>MARKETING</option></select></Field>
        <Field label="Message body"><textarea name="body" className={field} required maxLength={1024} /></Field>
        <div><Button submit disabled={busy}>Submit to Meta</Button></div>
      </form>
    </details>}
    {number.enabled && <details className="space-y-3"><summary className="cursor-pointer font-medium">Send a test message</summary>
      <Feedback error={contacts.error} />
      <TemplateSender numberId={number.id} choices={contacts.data?.data} {...actions} />
    </details>}
  </section>;
}

function OperationsPanel({ tab, number, manage, refresh, ...actions }: Actions & { tab: 'Campaigns' | 'Automations' | 'Analytics'; number: Phone; manage: boolean; refresh: number }) {
  const { api, busy, run, reload } = actions;
  const base = '/numbers/' + number.id;
  const load = useCallback(() => api<Operations>(base + '/operations'), [api, base]);
  const state = useLoad(load, refresh);
  return <section className={panel}>
    <h2 className="text-lg font-semibold">{tab}</h2>
    <Feedback loading={state.loading && !state.data} error={state.error} />
    {tab === 'Analytics' && <div className="grid gap-3 sm:grid-cols-2">
      <div><h3 className="font-medium">Message status</h3><Counts counts={state.data?.counts ?? {}} /></div>
      <div><h3 className="font-medium">Meta-reported billable messages</h3><Counts counts={state.data?.billable ?? {}} /></div>
    </div>}
    {tab === 'Campaigns' && <>
      {manage && number.enabled && <CampaignForm numberId={number.id} refresh={refresh} {...actions} />}
      {state.data?.campaigns.length === 0 && <p>No campaigns for this number.</p>}
      {state.data?.campaigns.map((campaign) => <div key={campaign.id} className="flex flex-wrap items-center justify-between gap-2 border-t border-current/10 pt-2">
        <div><strong>{campaign.name}</strong><p className="text-sm">{date(campaign.scheduled_at)} · {campaign.paused ? 'Paused' : (campaign.counts.pending || campaign.counts.processing) ? 'Scheduled' : 'Processed'}</p><Counts counts={campaign.counts} /></div>
        {manage && <Button disabled={busy} onClick={() => void run(async () => {
          await api('/campaigns/' + campaign.id, 'PATCH', { paused: !campaign.paused }); reload();
        })}>{campaign.paused ? 'Resume' : 'Pause'}</Button>}
      </div>)}
    </>}
    {tab === 'Automations' && <>
      {manage && <form className="grid gap-3 sm:grid-cols-2" onSubmit={(event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const values = Object.fromEntries(new FormData(form));
        void run(async () => { await api(base + '/automations', 'POST', { ...values, enabled: true }); form.reset(); reload(); }, 'Keyword reply saved.');
      }}>
        <Field label="Incoming keyword"><input name="keyword" className={field} required maxLength={100} /></Field>
        <Field label="Automatic reply"><textarea name="reply" className={field} required maxLength={4096} /></Field>
        <div><Button submit disabled={busy}>Save keyword reply</Button></div>
      </form>}
      {state.data?.automations.length === 0 && <p>No keyword replies for this number.</p>}
      {state.data?.automations.map((rule) => <div key={rule.id} className="flex flex-wrap items-center justify-between gap-2 border-t border-current/10 pt-2 text-sm">
        <p><strong>{rule.keyword}</strong> · {rule.enabled ? 'Enabled' : 'Disabled'}<br />{rule.reply}</p>
        {manage && <div className="flex gap-2">
          <Button disabled={busy} onClick={() => void run(async () => {
            await api(base + '/automations', 'POST', { keyword: rule.keyword, reply: rule.reply, enabled: !rule.enabled }); reload();
          })}>{rule.enabled ? 'Disable' : 'Enable'}</Button>
          <Button disabled={busy} onClick={() => { if (window.confirm('Delete this keyword reply?')) void run(async () => {
            await api('/automations/' + rule.id, 'DELETE'); reload();
          }); }}>Delete</Button>
        </div>}
      </div>)}
    </>}
  </section>;
}

function Counts({ counts }: { counts: Record<string, number> }) {
  return <p className="text-sm opacity-75">{Object.entries(counts).map(([status, count]) => status + ': ' + count).join(' · ') || 'No message activity yet.'}</p>;
}

function CampaignForm({ numberId, refresh, api, busy, run, reload }: Actions & { numberId: string; refresh: number }) {
  const [templateId, setTemplateId] = useState('');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<string[]>([]);
  const templates = useTemplates(api, numberId, refresh);
  const load = useCallback(() => api<Page<Contact>>('/contacts?consented=1&number_id=' + numberId + '&page=' + page), [api, numberId, page]);
  const contacts = useLoad(load, refresh);
  const options = templates.data?.templates.filter((item) => item.category !== 'AUTHENTICATION') ?? [];
  const template = options.find((item) => item.id === templateId);
  const variables = templateVariables(template);
  return <form className="space-y-3" onSubmit={(event) => {
    event.preventDefault();
    if (!template || !selected.length) return;
    const form = event.currentTarget;
    const values = new FormData(form);
    const scheduled = new Date(String(values.get('scheduled_at'))).toISOString();
    void run(async () => {
      await api('/numbers/' + numberId + '/campaigns', 'POST', {
        name: values.get('name'), scheduled_at: scheduled, contacts: selected, template: template.name, language: template.language,
        parameters: variables.map((variable) => values.get(variable)),
      });
      form.reset(); setSelected([]); setTemplateId(''); reload();
    }, 'Campaign scheduled.');
  }}>
    <div className="grid gap-3 sm:grid-cols-2">
      <Field label="Campaign name"><input name="name" className={field} required maxLength={120} /></Field>
      <Field label="Schedule (your local time)"><input name="scheduled_at" type="datetime-local" className={field} required /></Field>
      <TemplateSelect templates={options} id={templateId} onChange={setTemplateId} />
    </div>
    {template && <p className="whitespace-pre-wrap text-sm">{template.components?.find((component) => component.type === 'BODY')?.text}</p>}
    <div key={templateId} className="grid gap-2 sm:grid-cols-2">
      {variables.map((variable) => <Field key={variable} label={'Shared value for ' + variable}><input name={variable} className={field} required /></Field>)}
    </div>
    <Feedback loading={contacts.loading && !contacts.data} error={contacts.error || templates.error} />
    <fieldset className="space-y-1">
      <legend className="text-sm font-medium">Opted-in contacts ({selected.length} selected)</legend>
      {contacts.data?.data.length === 0 && <p className="text-sm">Record consent for a contact before scheduling.</p>}
      {contacts.data?.data.map((row) => <label key={row.id} className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={selected.includes(row.id)} disabled={selected.length >= 500 && !selected.includes(row.id)}
          onChange={(event) => setSelected(event.target.checked ? [...selected, row.id] : selected.filter((item) => item !== row.id))} />
        {row.name || '+' + row.recipient}
      </label>)}
    </fieldset>
    <Pagination page={page} last={contacts.data?.last_page ?? 1} change={setPage} />
    <Button submit disabled={busy || !selected.length || !template}>Schedule campaign</Button>
  </form>;
}
