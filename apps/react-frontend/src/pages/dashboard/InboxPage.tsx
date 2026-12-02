import { useCallback, useEffect, useState } from 'react';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useToaster } from '@gitroom/react/toaster/toaster';

interface GmailAccount {
  id: string;
  email: string;
  name: string;
  picture?: string;
  messages_count: number;
  last_synced_at?: string;
}

interface GmailMessageItem {
  id: string;
  gmail_account_id: string;
  account_email?: string;
  thread_id?: string;
  from_email?: string;
  from_name?: string;
  to_email?: string;
  subject?: string;
  snippet?: string;
  body_html?: string;
  body_text?: string;
  is_read: boolean;
  has_attachments: boolean;
  received_at?: string;
}

export default function InboxPage() {
  const fetchApi = useFetch();
  const toaster = useToaster();

  const [accounts, setAccounts] = useState<GmailAccount[]>([]);
  const [selectedAccountId, setSelectedAccountId] = useState<string>('');
  const [messages, setMessages] = useState<GmailMessageItem[]>([]);
  const [activeMessage, setActiveMessage] = useState<GmailMessageItem | null>(null);
  const [search, setSearch] = useState('');
  const [unreadOnly, setUnreadOnly] = useState(false);
  const [loading, setLoading] = useState(true);
  const [syncing, setSyncing] = useState(false);
  const [connecting, setConnecting] = useState(false);

  const [composeOpen, setComposeOpen] = useState(false);
  const [composeAccountId, setComposeAccountId] = useState('');
  const [composeTo, setComposeTo] = useState('');
  const [composeSubject, setComposeSubject] = useState('');
  const [composeBody, setComposeBody] = useState('');
  const [sending, setSending] = useState(false);

  const loadAccounts = useCallback(async () => {
    const res = await fetchApi('/gmail/accounts');
    if (res.ok) {
      const data = await res.json();
      const list = data.accounts || [];
      setAccounts(list);
      if (list.length > 0 && !composeAccountId) {
        setComposeAccountId(list[0].id);
      }
    }
  }, [fetchApi, composeAccountId]);

  const loadMessages = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      if (selectedAccountId) params.set('account_id', selectedAccountId);
      if (search.trim()) params.set('search', search.trim());
      if (unreadOnly) params.set('unread', '1');
      const res = await fetchApi(`/gmail/messages?${params.toString()}`);
      if (res.ok) {
        const data = await res.json();
        setMessages(data.messages || []);
      }
    } finally {
      setLoading(false);
    }
  }, [fetchApi, selectedAccountId, search, unreadOnly]);

  useEffect(() => {
    loadAccounts();
  }, []);

  useEffect(() => {
    loadMessages();
  }, [selectedAccountId, unreadOnly]);

  const openMessage = async (id: string) => {
    const res = await fetchApi(`/gmail/messages/${id}`);
    if (res.ok) {
      const full = await res.json();
      setActiveMessage(full);
    }
  };

  const handleConnect = async () => {
    setConnecting(true);
    try {
      const res = await fetchApi('/gmail/connect');
      const data = await res.json();
      if (!res.ok) {
        toaster.show(data.message || 'Failed to start Gmail OAuth', 'warning');
        return;
      }
      if (data.url) {
        window.location.href = data.url;
      }
    } finally {
      setConnecting(false);
    }
  };

  const handleSync = async () => {
    setSyncing(true);
    try {
      const res = await fetchApi('/gmail/sync', {
        method: 'POST',
        body: JSON.stringify(selectedAccountId ? { account_id: selectedAccountId } : {}),
      });
      const data = await res.json();
      if (!res.ok) {
        toaster.show(data.message || 'Sync failed', 'warning');
        return;
      }
      toaster.show(`Synced ${data.synced ?? 0} Gmail messages`, 'success');
      await loadAccounts();
      await loadMessages();
    } finally {
      setSyncing(false);
    }
  };

  const handleDisconnect = async (id: string) => {
    const res = await fetchApi(`/gmail/accounts/${id}`, { method: 'DELETE' });
    if (res.ok) {
      toaster.show('Gmail account disconnected', 'success');
      if (selectedAccountId === id) setSelectedAccountId('');
      if (activeMessage?.gmail_account_id === id) setActiveMessage(null);
      await loadAccounts();
      await loadMessages();
    }
  };

  const handleReply = () => {
    if (!activeMessage) return;
    setComposeAccountId(activeMessage.gmail_account_id);
    setComposeTo(activeMessage.from_email || '');
    const subj = activeMessage.subject || '';
    setComposeSubject(subj.toLowerCase().startsWith('re:') ? subj : `Re: ${subj}`);
    setComposeBody('');
    setComposeOpen(true);
  };

  const handleSend = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!composeAccountId || !composeTo || !composeSubject || !composeBody) return;
    setSending(true);
    try {
      const res = await fetchApi('/gmail/send', {
        method: 'POST',
        body: JSON.stringify({
          account_id: composeAccountId,
          to: composeTo,
          subject: composeSubject,
          body: composeBody,
          thread_id: activeMessage?.thread_id || undefined,
        }),
      });
      const data = await res.json();
      if (!res.ok) {
        toaster.show(data.message || 'Failed to send email', 'warning');
        return;
      }
      toaster.show('Email sent successfully', 'success');
      setComposeOpen(false);
      setComposeTo('');
      setComposeSubject('');
      setComposeBody('');
      await loadMessages();
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="flex flex-col gap-[16px] flex-1 min-h-0">
      {/* Header */}
      <div className="bg-newBgColorInner border border-newBorder rounded-[20px] p-[20px] shadow-card flex flex-wrap items-center justify-between gap-[12px]">
        <div>
          <h1 className="text-[20px] font-[700] text-btnText">Gmail Inbox</h1>
          <p className="text-[13px] text-textItemBlur mt-[2px]">
            Sync and manage connected Google Mail accounts directly inside your workspace.
          </p>
        </div>
        <div className="flex items-center gap-[10px] flex-wrap">
          {accounts.length > 0 && (
            <>
              <button
                type="button"
                onClick={() => {
                  setComposeAccountId(selectedAccountId || accounts[0].id);
                  setComposeTo('');
                  setComposeSubject('');
                  setComposeBody('');
                  setComposeOpen(true);
                }}
                className="px-[16px] h-[40px] rounded-full border border-newBorder bg-newBgColor text-btnText text-[13px] font-[600] hover:border-[#FF5B1F] transition-colors cursor-pointer"
              >
                Compose
              </button>
              <button
                type="button"
                onClick={handleSync}
                disabled={syncing}
                className="px-[16px] h-[40px] rounded-full border border-newBorder bg-newBgColor text-btnText text-[13px] font-[600] hover:border-[#FF5B1F] transition-colors cursor-pointer disabled:opacity-50"
              >
                {syncing ? 'Syncing...' : 'Sync Now'}
              </button>
            </>
          )}
          <button
            type="button"
            onClick={handleConnect}
            disabled={connecting}
            className="px-[18px] h-[40px] rounded-full bg-[#FF5B1F] hover:bg-[#E84B14] text-white text-[13px] font-[600] transition-colors cursor-pointer disabled:opacity-50 shadow-[0_4px_12px_-3px_rgba(255,91,31,0.45)]"
          >
            {connecting ? 'Connecting...' : '+ Connect Gmail'}
          </button>
        </div>
      </div>

      {/* Connected Accounts & Filters */}
      {accounts.length > 0 && (
        <div className="bg-newBgColorInner border border-newBorder rounded-[16px] p-[14px] flex flex-wrap items-center justify-between gap-[12px]">
          <div className="flex items-center gap-[8px] flex-wrap">
            <button
              type="button"
              onClick={() => setSelectedAccountId('')}
              className={`px-[12px] py-[6px] rounded-full text-[12px] font-[600] border transition-colors cursor-pointer ${
                selectedAccountId === ''
                  ? 'bg-boxFocused text-[#FF5B1F] border-[#FF5B1F]/30'
                  : 'bg-newBgColor text-textItemBlur border-newBorder hover:text-btnText'
              }`}
            >
              All Accounts ({accounts.reduce((acc, a) => acc + (a.messages_count || 0), 0)})
            </button>
            {accounts.map((acc) => (
              <div
                key={acc.id}
                className={`inline-flex items-center gap-[8px] px-[12px] py-[6px] rounded-full text-[12px] font-[600] border transition-colors ${
                  selectedAccountId === acc.id
                    ? 'bg-boxFocused text-[#FF5B1F] border-[#FF5B1F]/30'
                    : 'bg-newBgColor text-textItemBlur border-newBorder'
                }`}
              >
                <button
                  type="button"
                  onClick={() => setSelectedAccountId(acc.id)}
                  className="cursor-pointer hover:text-btnText"
                >
                  {acc.email} ({acc.messages_count || 0})
                </button>
                <button
                  type="button"
                  onClick={() => handleDisconnect(acc.id)}
                  title="Disconnect"
                  className="text-textItemBlur hover:text-red-500 cursor-pointer font-[700]"
                >
                  ×
                </button>
              </div>
            ))}
          </div>

          <form
            onSubmit={(e) => {
              e.preventDefault();
              loadMessages();
            }}
            className="flex items-center gap-[8px]"
          >
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search subject, sender..."
              className="h-[36px] px-[14px] rounded-full border border-newBorder bg-newBgColor text-[13px] text-btnText outline-none focus:border-[#FF5B1F] w-[220px]"
            />
            <button
              type="button"
              onClick={() => setUnreadOnly(!unreadOnly)}
              className={`h-[36px] px-[12px] rounded-full text-[12px] font-[600] border cursor-pointer ${
                unreadOnly
                  ? 'bg-boxFocused text-[#FF5B1F] border-[#FF5B1F]/30'
                  : 'bg-newBgColor text-textItemBlur border-newBorder'
              }`}
            >
              Unread
            </button>
            <button
              type="submit"
              className="h-[36px] px-[14px] rounded-full bg-btnText text-white text-[12px] font-[600] cursor-pointer"
            >
              Search
            </button>
          </form>
        </div>
      )}

      {/* Main Split Pane */}
      {accounts.length === 0 && !loading ? (
        <div className="bg-newBgColorInner border border-newBorder rounded-[20px] p-[48px] shadow-card flex flex-col items-center justify-center text-center">
          <div className="w-[56px] h-[56px] rounded-full bg-boxFocused text-[#FF5B1F] flex items-center justify-center text-[24px] font-[700] mb-[16px]">
            M
          </div>
          <h2 className="text-[18px] font-[700] text-btnText">No Gmail Accounts Connected</h2>
          <p className="text-[13px] text-textItemBlur max-w-[420px] mt-[6px] mb-[20px]">
            Connect your Google Mail account to sync emails, search messages, and reply directly from your Socialite dashboard.
          </p>
          <button
            type="button"
            onClick={handleConnect}
            disabled={connecting}
            className="px-[22px] h-[42px] rounded-full bg-[#FF5B1F] hover:bg-[#E84B14] text-white text-[14px] font-[600] cursor-pointer shadow-[0_4px_12px_-3px_rgba(255,91,31,0.45)]"
          >
            {connecting ? 'Connecting...' : 'Connect Google Mail'}
          </button>
        </div>
      ) : (
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-[16px] flex-1 min-h-[520px]">
          {/* Email List */}
          <div className="lg:col-span-5 bg-newBgColorInner border border-newBorder rounded-[20px] shadow-card overflow-hidden flex flex-col">
            <div className="px-[16px] py-[12px] border-b border-newBorder text-[13px] font-[700] text-btnText">
              Messages ({messages.length})
            </div>
            <div className="flex-1 overflow-y-auto divide-y divide-newBorder/60 max-h-[600px]">
              {loading ? (
                <div className="p-[24px] text-center text-[13px] text-textItemBlur">Loading messages...</div>
              ) : messages.length === 0 ? (
                <div className="p-[24px] text-center text-[13px] text-textItemBlur">No messages found. Click "Sync Now" to fetch latest emails.</div>
              ) : (
                messages.map((m) => (
                  <button
                    key={m.id}
                    type="button"
                    onClick={() => openMessage(m.id)}
                    className={`w-full text-left p-[14px] hover:bg-boxHover transition-colors cursor-pointer flex flex-col gap-[4px] ${
                      activeMessage?.id === m.id ? 'bg-boxFocused' : ''
                    }`}
                  >
                    <div className="flex items-center justify-between gap-[8px]">
                      <div className="flex items-center gap-[6px] min-w-0">
                        {!m.is_read && <span className="w-[7px] h-[7px] rounded-full bg-[#FF5B1F] shrink-0" />}
                        <span className="text-[13px] font-[700] text-btnText truncate">
                          {m.from_name || m.from_email || 'Unknown'}
                        </span>
                      </div>
                      <span className="text-[11px] text-textItemBlur shrink-0">
                        {m.received_at ? new Date(m.received_at).toLocaleDateString() : ''}
                      </span>
                    </div>
                    <div className="text-[13px] font-[600] text-btnText truncate">
                      {m.subject || '(No Subject)'}
                    </div>
                    <div className="text-[12px] text-textItemBlur line-clamp-2">
                      {m.snippet}
                    </div>
                  </button>
                ))
              )}
            </div>
          </div>

          {/* Email Reader */}
          <div className="lg:col-span-7 bg-newBgColorInner border border-newBorder rounded-[20px] shadow-card overflow-hidden flex flex-col">
            {activeMessage ? (
              <>
                <div className="p-[20px] border-b border-newBorder flex items-start justify-between gap-[12px]">
                  <div className="min-w-0">
                    <h2 className="text-[17px] font-[700] text-btnText">{activeMessage.subject || '(No Subject)'}</h2>
                    <div className="text-[12px] text-textItemBlur mt-[4px]">
                      From: <span className="text-btnText font-[600]">{activeMessage.from_name ? `${activeMessage.from_name} <${activeMessage.from_email}>` : activeMessage.from_email}</span>
                    </div>
                    <div className="text-[12px] text-textItemBlur">
                      To: {activeMessage.to_email || activeMessage.account_email}
                      {activeMessage.received_at && ` · ${new Date(activeMessage.received_at).toLocaleString()}`}
                    </div>
                  </div>
                  <button
                    type="button"
                    onClick={handleReply}
                    className="px-[14px] h-[34px] rounded-full bg-[#FF5B1F] text-white text-[12px] font-[600] cursor-pointer shrink-0"
                  >
                    Reply
                  </button>
                </div>
                <div className="p-[20px] flex-1 overflow-auto bg-white">
                  {activeMessage.body_html ? (
                    <iframe
                      title="Email Body"
                      sandbox=""
                      srcDoc={activeMessage.body_html}
                      className="w-full min-h-[420px] border-0"
                    />
                  ) : (
                    <pre className="whitespace-pre-wrap font-sans text-[13.5px] text-btnText leading-relaxed">
                      {activeMessage.body_text || activeMessage.snippet || '(Empty message)'}
                    </pre>
                  )}
                </div>
              </>
            ) : (
              <div className="flex-1 flex items-center justify-center p-[32px] text-[13px] text-textItemBlur">
                Select an email from the left list to read its contents.
              </div>
            )}
          </div>
        </div>
      )}

      {/* Compose / Reply Modal */}
      {composeOpen && (
        <div className="fixed inset-0 z-[200] bg-black/40 backdrop-blur-sm flex items-center justify-center p-[16px]">
          <form
            onSubmit={handleSend}
            className="bg-newBgColorInner border border-newBorder rounded-[24px] p-[24px] w-full max-w-[520px] shadow-card flex flex-col gap-[14px]"
          >
            <div className="flex items-center justify-between">
              <h3 className="text-[17px] font-[700] text-btnText">Send Email</h3>
              <button
                type="button"
                onClick={() => setComposeOpen(false)}
                className="text-textItemBlur hover:text-btnText text-[18px] cursor-pointer"
              >
                ×
              </button>
            </div>
            <select
              value={composeAccountId}
              onChange={(e) => setComposeAccountId(e.target.value)}
              className="h-[40px] px-[12px] rounded-[12px] border border-newBorder bg-newBgColor text-[13px] text-btnText"
              required
            >
              {accounts.map((a) => (
                <option key={a.id} value={a.id}>From: {a.email}</option>
              ))}
            </select>
            <input
              type="email"
              value={composeTo}
              onChange={(e) => setComposeTo(e.target.value)}
              placeholder="To email"
              className="h-[40px] px-[12px] rounded-[12px] border border-newBorder bg-newBgColor text-[13px] text-btnText"
              required
            />
            <input
              type="text"
              value={composeSubject}
              onChange={(e) => setComposeSubject(e.target.value)}
              placeholder="Subject"
              className="h-[40px] px-[12px] rounded-[12px] border border-newBorder bg-newBgColor text-[13px] text-btnText"
              required
            />
            <textarea
              value={composeBody}
              onChange={(e) => setComposeBody(e.target.value)}
              placeholder="Write your message..."
              rows={6}
              className="p-[12px] rounded-[12px] border border-newBorder bg-newBgColor text-[13px] text-btnText resize-y"
              required
            />
            <div className="flex justify-end gap-[10px]">
              <button
                type="button"
                onClick={() => setComposeOpen(false)}
                className="px-[16px] h-[40px] rounded-full border border-newBorder text-[13px] font-[600] text-btnText cursor-pointer"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={sending}
                className="px-[20px] h-[40px] rounded-full bg-[#FF5B1F] text-white text-[13px] font-[600] cursor-pointer disabled:opacity-50"
              >
                {sending ? 'Sending...' : 'Send Email'}
              </button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
}
