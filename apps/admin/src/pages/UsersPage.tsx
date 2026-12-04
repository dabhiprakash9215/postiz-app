import { useState } from 'react';
import { Eye, Plus, Search, Shield, X } from 'lucide-react';
import { useSearchParams } from 'react-router-dom';
import { toast } from 'sonner';
import { PageHeader } from '@/components/PageHeader';
import { StatusBadge } from '@/components/StatusBadge';
import { MOCK_USERS, type AdminUserRecord } from '@/data/mockAdminData';
import { cn } from '@/lib/utils';

export default function UsersPage() {
  const [searchParams] = useSearchParams();
  const [search, setSearch] = useState(searchParams.get('q') ?? '');
  const [statusFilter, setStatusFilter] = useState<string>('All');
  const [selectedUser, setSelectedUser] = useState<AdminUserRecord | null>(null);
  const [inviteOpen, setInviteOpen] = useState(false);
  const [inviteEmail, setInviteEmail] = useState('');

  const filtered = MOCK_USERS.filter((u) => {
    const matchesStatus = statusFilter === 'All' || u.status === statusFilter;
    const q = search.trim().toLowerCase();
    const matchesQuery =
      !q ||
      u.name.toLowerCase().includes(q) ||
      u.email.toLowerCase().includes(q) ||
      u.workspace.toLowerCase().includes(q);
    return matchesStatus && matchesQuery;
  });

  const handleInvite = (e: React.FormEvent) => {
    e.preventDefault();
    if (!inviteEmail.trim()) return;
    toast.success(`Admin invitation prepared for ${inviteEmail.trim()}`);
    setInviteEmail('');
    setInviteOpen(false);
  };

  return (
    <div className="mx-auto max-w-7xl space-y-6">
      <PageHeader
        badge="Directory"
        title="Users & Workspaces"
        description="Browse registered accounts, organization plans, and channel activity."
        actions={
          <button
            type="button"
            onClick={() => setInviteOpen(true)}
            className="inline-flex items-center gap-1.5 rounded-full bg-brand px-4 py-2 text-xs font-bold text-white shadow-xs transition-colors hover:bg-brand-hover"
          >
            <Plus className="h-4 w-4" />
            Invite Admin
          </button>
        }
      />

      {/* Filter Toolbar */}
      <div className="flex flex-col gap-3 rounded-2xl border border-line bg-surface p-4 sm:flex-row sm:items-center sm:justify-between">
        <div className="relative flex-1 max-w-sm">
          <Search className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search name, email, or workspace..."
            className="h-9 w-full rounded-xl border border-line bg-canvas pl-9 pr-3 text-xs font-medium text-ink outline-none focus:border-brand"
          />
        </div>

        <div className="flex flex-wrap gap-1.5">
          {['All', 'Active', 'Trialing', 'Suspended'].map((status) => (
            <button
              key={status}
              type="button"
              onClick={() => setStatusFilter(status)}
              className={cn(
                'rounded-full border px-3.5 py-1 text-xs font-bold transition-colors',
                statusFilter === status
                  ? 'border-brand bg-brand text-white'
                  : 'border-line bg-canvas text-muted hover:text-ink'
              )}
            >
              {status}
            </button>
          ))}
        </div>
      </div>

      {/* Directory Table */}
      <div className="overflow-hidden rounded-2xl border border-line bg-surface shadow-xs">
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-left text-sm">
            <thead>
              <tr className="border-b border-line bg-canvas text-[11px] font-bold uppercase tracking-wider text-muted">
                <th className="px-5 py-3.5">User</th>
                <th className="px-5 py-3.5">Workspace</th>
                <th className="px-5 py-3.5">Plan / Role</th>
                <th className="px-5 py-3.5">Channels</th>
                <th className="px-5 py-3.5">Status</th>
                <th className="px-5 py-3.5 text-right">Inspect</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-line">
              {filtered.map((user) => (
                <tr key={user.id} className="transition-colors hover:bg-canvas/60">
                  <td className="px-5 py-4">
                    <div className="flex items-center gap-3">
                      <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-brand/10 text-xs font-extrabold text-brand">
                        {user.name
                          .split(' ')
                          .map((n) => n[0])
                          .join('')}
                      </div>
                      <div>
                        <div className="font-bold text-ink">{user.name}</div>
                        <div className="text-xs text-muted">{user.email}</div>
                      </div>
                    </div>
                  </td>
                  <td className="px-5 py-4 text-xs font-semibold text-ink">{user.workspace}</td>
                  <td className="px-5 py-4">
                    <div className="flex items-center gap-1.5">
                      <StatusBadge tone="brand">{user.plan}</StatusBadge>
                      <span className="text-xs text-muted">{user.role}</span>
                    </div>
                  </td>
                  <td className="px-5 py-4 text-xs font-bold text-ink">
                    {user.channels} connected
                    <div className="text-[11px] font-normal text-muted">
                      {user.posts30d} posts / 30d
                    </div>
                  </td>
                  <td className="px-5 py-4">
                    <StatusBadge
                      dot
                      tone={
                        user.status === 'Active'
                          ? 'success'
                          : user.status === 'Trialing'
                          ? 'info'
                          : 'danger'
                      }
                    >
                      {user.status}
                    </StatusBadge>
                  </td>
                  <td className="px-5 py-4 text-right">
                    <button
                      type="button"
                      onClick={() => setSelectedUser(user)}
                      className="inline-flex items-center gap-1 rounded-full border border-line bg-canvas px-3 py-1.5 text-xs font-semibold text-ink hover:border-brand/40 hover:text-brand"
                    >
                      <Eye className="h-3.5 w-3.5" />
                      Details
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* User Slide-over Drawer */}
      {selectedUser && (
        <div className="fixed inset-0 z-50 flex justify-end">
          <div
            className="fixed inset-0 bg-ink/40 backdrop-blur-xs"
            onClick={() => setSelectedUser(null)}
          />
          <div className="relative z-10 flex h-full w-full max-w-md flex-col justify-between border-l border-line bg-surface p-6 shadow-2xl">
            <div className="space-y-5">
              <div className="flex items-start justify-between border-b border-line pb-4">
                <div>
                  <h2 className="text-lg font-extrabold text-ink">{selectedUser.name}</h2>
                  <p className="text-xs text-muted">{selectedUser.email}</p>
                </div>
                <button
                  type="button"
                  onClick={() => setSelectedUser(null)}
                  className="rounded-lg p-1.5 text-muted hover:bg-canvas"
                >
                  <X className="h-5 w-5" />
                </button>
              </div>

              <div className="grid grid-cols-2 gap-3">
                <div className="rounded-xl border border-line bg-canvas p-3.5">
                  <div className="text-[11px] font-bold uppercase text-muted">Workspace</div>
                  <div className="mt-1 text-sm font-bold text-ink">{selectedUser.workspace}</div>
                </div>
                <div className="rounded-xl border border-line bg-canvas p-3.5">
                  <div className="text-[11px] font-bold uppercase text-muted">Last Active</div>
                  <div className="mt-1 text-sm font-bold text-ink">{selectedUser.lastActive}</div>
                </div>
                <div className="rounded-xl border border-line bg-canvas p-3.5">
                  <div className="text-[11px] font-bold uppercase text-muted">Channels</div>
                  <div className="mt-1 text-lg font-extrabold text-brand">
                    {selectedUser.channels}
                  </div>
                </div>
                <div className="rounded-xl border border-line bg-canvas p-3.5">
                  <div className="text-[11px] font-bold uppercase text-muted">30d Volume</div>
                  <div className="mt-1 text-lg font-extrabold text-ink">
                    {selectedUser.posts30d} posts
                  </div>
                </div>
              </div>

              <div className="rounded-2xl border border-line bg-canvas p-4 text-xs text-muted space-y-2">
                <div className="flex items-center gap-2 font-bold text-ink">
                  <Shield className="h-4 w-4 text-brand" />
                  Access Controls Preview
                </div>
                <p>
                  Role: <strong className="text-ink">{selectedUser.role}</strong> &middot; Plan:{' '}
                  <strong className="text-ink">{selectedUser.plan}</strong>
                </p>
              </div>
            </div>

            <div className="flex gap-2 border-t border-line pt-4">
              <button
                type="button"
                onClick={() => {
                  toast.success(`Impersonation preview opened for ${selectedUser.workspace}`);
                  setSelectedUser(null);
                }}
                className="flex-1 rounded-full bg-brand py-2.5 text-xs font-bold text-white hover:bg-brand-hover"
              >
                Impersonate Workspace
              </button>
              <button
                type="button"
                onClick={() => setSelectedUser(null)}
                className="rounded-full border border-line px-5 py-2.5 text-xs font-bold text-ink hover:bg-canvas"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Invite Modal */}
      {inviteOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div
            className="fixed inset-0 bg-ink/45 backdrop-blur-xs"
            onClick={() => setInviteOpen(false)}
          />
          <form
            onSubmit={handleInvite}
            className="relative z-10 w-full max-w-md rounded-2xl border border-line bg-surface p-6 shadow-2xl space-y-4"
          >
            <div className="flex items-center justify-between">
              <h3 className="text-base font-extrabold text-ink">Invite Console Operator</h3>
              <button
                type="button"
                onClick={() => setInviteOpen(false)}
                className="rounded-lg p-1 text-muted hover:bg-canvas"
              >
                <X className="h-4 w-4" />
              </button>
            </div>
            <input
              type="email"
              required
              value={inviteEmail}
              onChange={(e) => setInviteEmail(e.target.value)}
              placeholder="teammate@company.com"
              className="w-full rounded-xl border border-line bg-canvas px-3.5 py-2.5 text-sm text-ink outline-none focus:border-brand"
            />
            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setInviteOpen(false)}
                className="rounded-full border border-line px-4 py-2 text-xs font-bold text-ink"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="rounded-full bg-brand px-5 py-2 text-xs font-bold text-white hover:bg-brand-hover"
              >
                Send Invite
              </button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
}
