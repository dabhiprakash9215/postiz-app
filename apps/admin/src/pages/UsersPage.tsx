import { useState, type FormEvent } from 'react';
import { useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { Eye, Search, Shield, UserPlus, X } from 'lucide-react';
import {
  buttonClass,
  DataTable,
  fieldClass,
  Pagination,
  panelClass,
  primaryButtonClass,
  QueryState,
} from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { api, getApiErrorMessage } from '@/lib/api';
import { formatDate, type Page, useConsoleQuery } from '@/lib/console';

interface UserRow {
  id: string;
  name: string;
  email: string;
  status: string;
  role: string;
  createdAt: string | null;
  workspaces: { id: string; name: string; role: string }[];
}

interface SupportView {
  workspace: string;
  user: string;
  role: string;
  channels: number;
  posts: Record<string, number>;
}

function getUserInitials(name: string, email: string) {
  const source = (name || email || 'U').trim();
  const parts = source.split(/[\s@._-]+/).filter(Boolean);
  return parts.length >= 2 ? (parts[0][0] + parts[1][0]).toUpperCase() : source.slice(0, 2).toUpperCase();
}

function UserSearch({ initialSearch }: { initialSearch: string }) {
  const [, setParams] = useSearchParams();
  const [search, setSearch] = useState(initialSearch);
  const [status, setStatus] = useState('all');
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<UserRow>();
  const [inviteOpen, setInviteOpen] = useState(false);
  const [invitePending, setInvitePending] = useState(false);
  const query = useConsoleQuery<Page<UserRow>>('users', { q: initialSearch, status, page });

  async function sendInvitation(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const email = String(new FormData(event.currentTarget).get('email') ?? '').trim();
    setInvitePending(true);
    try {
      await api.post('/console/invitations', { email });
      toast.success('Console invitation sent');
      setInviteOpen(false);
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Could not send the invitation'));
    } finally {
      setInvitePending(false);
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        badge="Directory"
        title="Users & Workspaces"
        description="Find accounts, inspect memberships, and manage operator access."
        actions={
          <button
            className={primaryButtonClass}
            onClick={() => setInviteOpen(!inviteOpen)}
          >
            <UserPlus size={15} /> Invite operator
          </button>
        }
      />

      {inviteOpen && (
        <form
          className={panelClass + ' space-y-4 border-brand/25 p-5'}
          onSubmit={(event) => void sendInvitation(event)}
        >
          <div className="flex items-start justify-between gap-3">
            <div>
              <h2 className="text-sm font-extrabold text-ink">Send Console Invitation</h2>
              <p className="mt-0.5 text-xs text-muted">
                The recipient must have an active local Socialite account. The one-time link expires
                in 24 hours.
              </p>
            </div>
            <button
              type="button"
              onClick={() => setInviteOpen(false)}
              className="rounded-lg p-1 text-muted hover:bg-canvas"
              aria-label="Close invitation form"
            >
              <X size={16} />
            </button>
          </div>
          <label className="block max-w-lg space-y-1.5 text-xs font-bold uppercase tracking-wider text-muted">
            Existing account email
            <input
              className={fieldClass}
              type="email"
              placeholder="teammate@socialite.app"
              required
              maxLength={254}
              name="email"
            />
          </label>
          <div className="flex gap-2">
            <button className={primaryButtonClass} disabled={invitePending}>
              {invitePending ? 'Sending…' : 'Send invitation'}
            </button>
            <button
              type="button"
              className={buttonClass}
              disabled={invitePending}
              onClick={() => setInviteOpen(false)}
            >
              Cancel
            </button>
          </div>
        </form>
      )}

      {/* Search & Filter Toolbar */}
      <form
        className={panelClass + ' flex flex-wrap items-center gap-3 p-4'}
        onSubmit={(event) => {
          event.preventDefault();
          setPage(1);
          setParams(search.trim() ? { q: search.trim() } : {});
        }}
      >
        <div className="relative flex-1 min-w-[220px] max-w-sm">
          <Search
            size={15}
            className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted"
          />
          <input
            className={fieldClass + ' pl-9'}
            placeholder="Name, email, or workspace"
            aria-label="Search accounts"
            maxLength={120}
            value={search}
            onChange={(event) => setSearch(event.target.value)}
          />
        </div>
        <select
          className={fieldClass + ' w-auto min-w-[160px] font-semibold'}
          aria-label="Account status"
          value={status}
          onChange={(event) => {
            setStatus(event.target.value);
            setPage(1);
          }}
        >
          <option value="all">All statuses</option>
          <option value="active">Active</option>
          <option value="pending">Pending</option>
        </select>
        <button className={buttonClass}>Search</button>
      </form>

      <QueryState query={query}>
        {query.data && (
          <>
            <DataTable
              columns={['Account', 'Workspaces', 'Status', 'Console role', 'Created', 'Details']}
              empty="No users match these filters."
              rows={query.data.items.map((row) => ({
                id: row.id,
                cells: [
                  <div className="flex items-center gap-3">
                    <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand/10 text-xs font-extrabold text-brand">
                      {getUserInitials(row.name, row.email)}
                    </div>
                    <div>
                      <strong className="text-ink">{row.name || row.email}</strong>
                      <p className="text-xs text-muted">{row.email}</p>
                    </div>
                  </div>,
                  <span className="font-medium text-ink">
                    {row.workspaces.map((workspace) => workspace.name).join(', ') || '—'}
                  </span>,
                  <StatusBadge dot tone={row.status === 'Active' ? 'success' : 'warning'}>
                    {row.status}
                  </StatusBadge>,
                  <StatusBadge tone={row.role === 'Super Admin' ? 'brand' : 'neutral'}>
                    {row.role}
                  </StatusBadge>,
                  <span className="text-xs text-muted">{formatDate(row.createdAt)}</span>,
                  <button className={buttonClass} onClick={() => setSelected(row)}>
                    <Eye size={13} /> View
                  </button>,
                ],
              }))}
            />
            <Pagination page={query.data.page} pages={query.data.pages} onChange={setPage} />
          </>
        )}
      </QueryState>

      {selected && (
        <UserDetails
          key={selected.id}
          user={selected}
          close={() => setSelected(undefined)}
          onUpdated={async () => {
            setSelected(undefined);
            await query.refetch();
          }}
        />
      )}
    </div>
  );
}

function UserDetails({
  user,
  close,
  onUpdated,
}: {
  user: UserRow;
  close: () => void;
  onUpdated: () => Promise<void>;
}) {
  const [busy, setBusy] = useState(false);
  const [view, setView] = useState<SupportView>();
  const [revoke, setRevoke] = useState(false);

  async function openWorkspace(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const fields = new FormData(form);
    setView(undefined);
    setBusy(true);
    try {
      const { data } = await api.post<SupportView>(
        '/console/workspaces/' + encodeURIComponent(String(fields.get('workspace'))) + '/support-view',
        {
          userId: user.id,
          password: fields.get('password'),
          reason: fields.get('reason'),
        }
      );
      setView(data);
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Could not open the workspace'));
    } finally {
      form.reset();
      setBusy(false);
    }
  }

  async function revokeAccess() {
    setBusy(true);
    try {
      await api.delete('/console/operators/' + encodeURIComponent(user.id));
      toast.success('Operator access revoked');
      await onUpdated();
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Could not revoke operator access'));
    } finally {
      setBusy(false);
    }
  }

  return (
    <section
      className={panelClass + ' space-y-5 border-brand/25 p-6'}
      aria-label="Account details"
    >
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-line pb-4">
        <div className="flex items-center gap-3">
          <div className="flex h-11 w-11 items-center justify-center rounded-full bg-brand text-sm font-extrabold text-white">
            {getUserInitials(user.name, user.email)}
          </div>
          <div>
            <h2 className="text-lg font-extrabold text-ink">{user.name || user.email}</h2>
            <p className="text-xs text-muted">
              {user.email} &middot; {user.role}
            </p>
          </div>
        </div>
        <button className={buttonClass} onClick={close}>
          <X size={14} /> Close
        </button>
      </div>

      <div className="flex flex-wrap gap-2">
        {user.workspaces.map((workspace) => (
          <div
            key={workspace.id}
            className="rounded-xl border border-line bg-canvas px-3.5 py-2 text-xs font-semibold text-ink"
          >
            {workspace.name}{' '}
            <span className="ml-1 text-muted">&middot; {workspace.role}</span>
          </div>
        ))}
      </div>

      {user.status === 'Active' && user.role !== 'Super Admin' && user.workspaces.length > 0 && (
        <form
          className="space-y-3 border-t border-line pt-4"
          onSubmit={(event) => void openWorkspace(event)}
        >
          <div className="flex items-center gap-2">
            <Shield size={15} className="text-brand" />
            <h3 className="text-sm font-bold text-ink">Open read-only workspace support view</h3>
          </div>
          <div className="grid gap-3 sm:grid-cols-3">
            <select name="workspace" className={fieldClass} aria-label="Workspace">
              {user.workspaces.map((workspace) => (
                <option value={workspace.id} key={workspace.id}>
                  {workspace.name}
                </option>
              ))}
            </select>
            <input
              className={fieldClass}
              name="reason"
              aria-label="Support reason"
              placeholder="Support reason"
              required
              minLength={8}
              maxLength={500}
            />
            <input
              className={fieldClass}
              name="password"
              type="password"
              aria-label="Confirm password"
              placeholder="Confirm your password"
              autoComplete="current-password"
              required
              maxLength={72}
            />
          </div>
          <button className={primaryButtonClass} disabled={busy}>
            Open support view
          </button>
        </form>
      )}

      {view && (
        <div className="space-y-3 rounded-2xl border border-line bg-canvas p-4 text-sm">
          <div className="flex items-center justify-between">
            <h3 className="font-extrabold text-ink">{view.workspace}</h3>
            <StatusBadge tone="brand">{view.channels} enabled channels</StatusBadge>
          </div>
          <p className="text-xs text-muted">
            {view.user} &middot; {view.role}
          </p>
          <ul className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {Object.entries(view.posts).map(([state, count]) => (
              <li
                key={state}
                className="rounded-xl border border-line bg-surface px-3 py-2 text-xs font-semibold"
              >
                <span className="text-muted">{state}</span>
                <div className="mt-0.5 text-base font-extrabold text-ink">{count}</div>
              </li>
            ))}
          </ul>
        </div>
      )}

      {user.role === 'Console Operator' && (
        <div className="flex flex-wrap items-center gap-2 border-t border-line pt-4">
          {revoke ? (
            <>
              <p className="text-xs font-semibold text-rose-600">
                Revoke access and sign this operator out?
              </p>
              <button
                className={primaryButtonClass}
                disabled={busy}
                onClick={() => void revokeAccess()}
              >
                Confirm revoke
              </button>
              <button className={buttonClass} onClick={() => setRevoke(false)}>
                Cancel
              </button>
            </>
          ) : (
            <button className={buttonClass} onClick={() => setRevoke(true)}>
              Revoke operator access
            </button>
          )}
        </div>
      )}
    </section>
  );
}

export default function UsersPage() {
  const [params] = useSearchParams();
  const initialSearch = params.get('q') ?? '';
  return <UserSearch key={initialSearch} initialSearch={initialSearch} />;
}
