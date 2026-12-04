import { useCallback, useState } from 'react';
import useSWR from 'swr';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useToaster } from '@gitroom/react/toaster/toaster';
import { GoogleCalendarEvents } from './GoogleCalendarEvents';

interface GoogleWorkspaceAccount {
  id: string;
  email: string;
  name?: string;
  picture?: string;
  calendar_enabled: boolean;
  sheets_enabled: boolean;
  spreadsheet_url?: string;
  last_error?: string;
  last_synced_at?: string;
}

interface GoogleWorkspaceAccountsResponse {
  accounts: GoogleWorkspaceAccount[];
  reminder_minutes: number;
}

const useGoogleWorkspaceAccounts = () => {
  const fetchApi = useFetch();
  const load = useCallback(async () => {
    const res = await fetchApi('/google-workspace/accounts');
    if (!res.ok) {
      throw new Error('Failed to load Google accounts');
    }
    return (await res.json()) as GoogleWorkspaceAccountsResponse;
  }, [fetchApi]);

  return useSWR<GoogleWorkspaceAccountsResponse>('google-workspace-accounts', load);
};

const Toggle = ({
  label,
  checked,
  disabled,
  onChange,
}: {
  label: string;
  checked: boolean;
  disabled?: boolean;
  onChange: (value: boolean) => void;
}) => (
  <button
    type="button"
    disabled={disabled}
    onClick={() => onChange(!checked)}
    className={`inline-flex items-center gap-[8px] px-[12px] py-[6px] rounded-full text-[12px] font-[600] border transition-colors cursor-pointer disabled:opacity-50 ${
      checked
        ? 'bg-boxFocused text-[#FF5B1F] border-[#FF5B1F]/30'
        : 'bg-newBgColor text-textItemBlur border-newBorder hover:text-btnText'
    }`}
  >
    <span
      className={`w-[8px] h-[8px] rounded-full ${checked ? 'bg-[#FF5B1F]' : 'bg-newBorder'}`}
    />
    {label}
  </button>
);

export default function GoogleWorkspacePage() {
  const fetchApi = useFetch();
  const toaster = useToaster();
  const { data, isLoading, mutate } = useGoogleWorkspaceAccounts();
  const [connecting, setConnecting] = useState(false);
  const [busyId, setBusyId] = useState('');

  const accounts = data?.accounts || [];
  const calendarAccounts = accounts.filter((account) => account.calendar_enabled);
  const reminderMinutes = data?.reminder_minutes ?? 15;

  const handleConnect = async () => {
    setConnecting(true);
    try {
      const res = await fetchApi('/google-workspace/connect');
      const body = await res.json();
      if (!res.ok) {
        toaster.show(body.message || 'Failed to start Google OAuth', 'warning');
        return;
      }
      if (body.url) {
        window.location.href = body.url;
      }
    } finally {
      setConnecting(false);
    }
  };

  const handleUpdate = async (
    account: GoogleWorkspaceAccount,
    values: Partial<Pick<GoogleWorkspaceAccount, 'calendar_enabled' | 'sheets_enabled'>>
  ) => {
    setBusyId(account.id);
    try {
      const res = await fetchApi(`/google-workspace/accounts/${account.id}`, {
        method: 'PUT',
        body: JSON.stringify(values),
      });
      if (!res.ok) {
        const body = await res.json();
        toaster.show(body.message || 'Failed to update the account', 'warning');
        return;
      }
      await mutate();
    } finally {
      setBusyId('');
    }
  };

  const handleSync = async (account: GoogleWorkspaceAccount) => {
    setBusyId(account.id);
    try {
      const res = await fetchApi(`/google-workspace/accounts/${account.id}/sync`, {
        method: 'POST',
      });
      const body = await res.json();
      if (!res.ok) {
        toaster.show(body.message || 'Sync failed', 'warning');
        return;
      }
      toaster.show(
        `Sync started (${body.queued ?? 0} upcoming posts sent to Google Calendar)`,
        'success'
      );
      await mutate();
    } finally {
      setBusyId('');
    }
  };

  const handleDisconnect = async (account: GoogleWorkspaceAccount) => {
    if (!window.confirm(`Disconnect ${account.email}?`)) return;
    setBusyId(account.id);
    try {
      const res = await fetchApi(`/google-workspace/accounts/${account.id}`, {
        method: 'DELETE',
      });
      if (res.ok) {
        toaster.show('Google account disconnected', 'success');
        await mutate();
      }
    } finally {
      setBusyId('');
    }
  };

  return (
    <div className="flex flex-col gap-[16px] flex-1 min-h-0">
      <div className="bg-newBgColorInner border border-newBorder rounded-[20px] p-[20px] shadow-card flex flex-wrap items-center justify-between gap-[12px]">
        <div>
          <h1 className="text-[20px] font-[700] text-btnText">Google Calendar &amp; Sheets</h1>
          <p className="text-[13px] text-textItemBlur mt-[2px]">
            Every post you schedule is added to your Google Calendar with a {reminderMinutes}-minute
            reminder, and logged in your Google Sheet. Only your own posts are synced, and the
            Google accounts you connect are private: only you can see and manage them.
          </p>
        </div>
        <button
          type="button"
          onClick={handleConnect}
          disabled={connecting}
          className="px-[18px] h-[40px] rounded-full bg-[#FF5B1F] hover:bg-[#E84B14] text-white text-[13px] font-[600] transition-colors cursor-pointer disabled:opacity-50 shadow-[0_4px_12px_-3px_rgba(255,91,31,0.45)]"
        >
          {connecting ? 'Connecting...' : '+ Connect Google'}
        </button>
      </div>

      {isLoading ? (
        <div className="flex items-center justify-center p-[48px]">
          <div className="w-8 h-8 border-4 border-[#FF5B1F] border-t-transparent rounded-full animate-spin" />
        </div>
      ) : accounts.length === 0 ? (
        <div className="bg-newBgColorInner border border-newBorder rounded-[20px] p-[48px] shadow-card flex flex-col items-center justify-center text-center">
          <div className="w-[56px] h-[56px] rounded-full bg-boxFocused text-[#FF5B1F] flex items-center justify-center text-[24px] font-[700] mb-[16px]">
            G
          </div>
          <h2 className="text-[18px] font-[700] text-btnText">No Google Account Connected</h2>
          <p className="text-[13px] text-textItemBlur max-w-[460px] mt-[6px] mb-[20px]">
            Connect a Google account to see the posts you schedule in Google Calendar, get a
            reminder {reminderMinutes} minutes before each of them is published, and keep a live
            list of your own posts in Google Sheets.
          </p>
          <button
            type="button"
            onClick={handleConnect}
            disabled={connecting}
            className="px-[18px] h-[40px] rounded-full bg-[#FF5B1F] hover:bg-[#E84B14] text-white text-[13px] font-[600] transition-colors cursor-pointer disabled:opacity-50"
          >
            Connect Google
          </button>
        </div>
      ) : (
        <div className="flex flex-col gap-[12px]">
          {accounts.map((account) => {
            const busy = busyId === account.id;
            return (
              <div
                key={account.id}
                className="bg-newBgColorInner border border-newBorder rounded-[16px] p-[16px] flex flex-col gap-[12px]"
              >
                <div className="flex flex-wrap items-center justify-between gap-[12px]">
                  <div className="flex items-center gap-[12px] min-w-0">
                    {account.picture ? (
                      <img
                        src={account.picture}
                        alt=""
                        referrerPolicy="no-referrer"
                        className="w-[40px] h-[40px] rounded-full"
                      />
                    ) : (
                      <div className="w-[40px] h-[40px] rounded-full bg-boxFocused text-[#FF5B1F] flex items-center justify-center font-[700]">
                        {account.email.charAt(0).toUpperCase()}
                      </div>
                    )}
                    <div className="min-w-0">
                      <div className="text-[14px] font-[700] text-btnText truncate">
                        {account.name || account.email}
                      </div>
                      <div className="text-[12px] text-textItemBlur truncate">{account.email}</div>
                    </div>
                  </div>
                  <div className="flex items-center gap-[8px] flex-wrap">
                    <button
                      type="button"
                      onClick={() => handleSync(account)}
                      disabled={busy}
                      className="px-[16px] h-[36px] rounded-full border border-newBorder bg-newBgColor text-btnText text-[13px] font-[600] hover:border-[#FF5B1F] transition-colors cursor-pointer disabled:opacity-50"
                    >
                      Sync Now
                    </button>
                    <button
                      type="button"
                      onClick={() => handleDisconnect(account)}
                      disabled={busy}
                      className="px-[16px] h-[36px] rounded-full border border-newBorder bg-newBgColor text-textItemBlur text-[13px] font-[600] hover:text-red-500 hover:border-red-500 transition-colors cursor-pointer disabled:opacity-50"
                    >
                      Disconnect
                    </button>
                  </div>
                </div>

                <div className="flex flex-wrap items-center gap-[8px]">
                  <Toggle
                    label={`Google Calendar (${reminderMinutes} min reminder)`}
                    checked={account.calendar_enabled}
                    disabled={busy}
                    onChange={(value) => handleUpdate(account, { calendar_enabled: value })}
                  />
                  <Toggle
                    label="Google Sheets"
                    checked={account.sheets_enabled}
                    disabled={busy}
                    onChange={(value) => handleUpdate(account, { sheets_enabled: value })}
                  />
                  {account.sheets_enabled && account.spreadsheet_url && (
                    <a
                      href={account.spreadsheet_url}
                      target="_blank"
                      rel="noopener noreferrer"
                      className="text-[12px] font-[600] text-[#FF5B1F] hover:underline"
                    >
                      Open spreadsheet ↗
                    </a>
                  )}
                  <a
                    href="https://calendar.google.com/calendar/r"
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-[12px] font-[600] text-[#FF5B1F] hover:underline"
                  >
                    Open calendar ↗
                  </a>
                </div>

                <div className="text-[12px] text-textItemBlur">
                  {account.last_synced_at
                    ? `Sheet last synced ${new Date(account.last_synced_at).toLocaleString()}`
                    : 'Not synced yet'}
                </div>
                {account.last_error && (
                  <div className="text-[12px] text-red-500 bg-red-500/10 border border-red-500/20 rounded-[10px] px-[12px] py-[8px]">
                    {account.last_error}
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}

      {calendarAccounts.length > 0 && <GoogleCalendarEvents accounts={calendarAccounts} />}
    </div>
  );
}
