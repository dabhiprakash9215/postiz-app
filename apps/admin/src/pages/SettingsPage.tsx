import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { toast } from 'sonner';
import { z } from 'zod';
import { PageHeader } from '@/components/PageHeader';
import { cn } from '@/lib/utils';

const settingsSchema = z.object({
  appName: z.string().min(2, 'Display name must be at least 2 characters'),
  supportEmail: z.string().email('Enter a valid support email'),
  refreshIntervalSec: z.number().min(5, 'Minimum 5s').max(300, 'Max 300s'),
});

type SettingsForm = z.infer<typeof settingsSchema>;

const TABS = ['General', 'Meta App Review', 'Notifications'] as const;

export default function SettingsPage() {
  const [tab, setTab] = useState<(typeof TABS)[number]>('General');
  const [toggles, setToggles] = useState({
    autoRetry: true,
    tokenAlerts: true,
    strictOrigin: true,
  });

  const {
    register,
    handleSubmit,
    formState: { errors },
  } = useForm<SettingsForm>({
    resolver: zodResolver(settingsSchema),
    defaultValues: {
      appName: 'Socialite Admin',
      supportEmail: 'support@socialite.app',
      refreshIntervalSec: 30,
    },
  });

  const onSave = (data: SettingsForm) => {
    toast.success(`Saved design settings for "${data.appName}"`);
  };

  return (
    <div className="mx-auto max-w-4xl space-y-6">
      <PageHeader
        badge="Configuration"
        title="Console Settings"
        description="Customize branding, Meta App Review endpoints, and notification toggles."
      />

      <div className="flex flex-wrap gap-2">
        {TABS.map((item) => (
          <button
            key={item}
            type="button"
            onClick={() => setTab(item)}
            className={cn(
              'rounded-full border px-4 py-1.5 text-xs font-bold transition-colors',
              tab === item
                ? 'border-brand bg-brand text-white'
                : 'border-line bg-surface text-muted hover:text-ink'
            )}
          >
            {item}
          </button>
        ))}
      </div>

      {tab === 'General' && (
        <form
          onSubmit={handleSubmit(onSave)}
          className="space-y-5 rounded-2xl border border-line bg-surface p-6 shadow-xs"
        >
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <label className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-muted">
                Console Name
              </label>
              <input
                type="text"
                {...register('appName')}
                className="w-full rounded-xl border border-line bg-canvas px-3.5 py-2.5 text-sm text-ink outline-none focus:border-brand"
              />
              {errors.appName && (
                <p className="mt-1 text-xs text-rose-600">{errors.appName.message}</p>
              )}
            </div>

            <div>
              <label className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-muted">
                Support Contact Email
              </label>
              <input
                type="email"
                {...register('supportEmail')}
                className="w-full rounded-xl border border-line bg-canvas px-3.5 py-2.5 text-sm text-ink outline-none focus:border-brand"
              />
              {errors.supportEmail && (
                <p className="mt-1 text-xs text-rose-600">{errors.supportEmail.message}</p>
              )}
            </div>

            <div>
              <label className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-muted">
                Dashboard Refresh (Seconds)
              </label>
              <input
                type="number"
                {...register('refreshIntervalSec', { valueAsNumber: true })}
                className="w-full rounded-xl border border-line bg-canvas px-3.5 py-2.5 text-sm text-ink outline-none focus:border-brand"
              />
              {errors.refreshIntervalSec && (
                <p className="mt-1 text-xs text-rose-600">
                  {errors.refreshIntervalSec.message}
                </p>
              )}
            </div>
          </div>

          <div className="border-t border-line pt-4">
            <button
              type="submit"
              className="rounded-full bg-brand px-6 py-2.5 text-xs font-bold text-white transition-colors hover:bg-brand-hover"
            >
              Save Changes
            </button>
          </div>
        </form>
      )}

      {tab === 'Meta App Review' && (
        <div className="space-y-4 rounded-2xl border border-line bg-surface p-6 shadow-xs">
          <h2 className="text-base font-bold text-ink">Meta Verification Endpoints</h2>
          <div className="grid grid-cols-1 gap-3 text-xs">
            {[
              ['Privacy Policy', 'http://localhost:4200/privacy-policy'],
              ['Terms of Service', 'http://localhost:4200/terms'],
              ['User Data Deletion', 'http://localhost:4200/data-deletion'],
              ['Signed Callback', 'POST /api/integrations/facebook/data-deletion'],
            ].map(([label, url]) => (
              <div
                key={label}
                className="flex flex-col justify-between gap-1 rounded-xl border border-line bg-canvas px-4 py-3 sm:flex-row sm:items-center"
              >
                <span className="font-bold text-ink">{label}</span>
                <code className="font-mono text-brand">{url}</code>
              </div>
            ))}
          </div>
        </div>
      )}

      {tab === 'Notifications' && (
        <div className="space-y-3 rounded-2xl border border-line bg-surface p-6 shadow-xs">
          {(
            [
              ['autoRetry', 'Automatic Rate-Limit Retries', 'Re-queue failed social posts automatically after cooldown.'],
              ['tokenAlerts', 'Expiring Token Digest', 'Send daily alert when OAuth tokens enter 7-day expiry window.'],
              ['strictOrigin', 'Strict Origin Guard', 'Enforce same-origin headers across dashboard POST endpoints.'],
            ] as const
          ).map(([key, title, desc]) => (
            <div
              key={key}
              className="flex items-center justify-between gap-4 rounded-xl border border-line bg-canvas p-4"
            >
              <div>
                <div className="text-sm font-bold text-ink">{title}</div>
                <p className="text-xs text-muted">{desc}</p>
              </div>
              <button
                type="button"
                onClick={() => {
                  setToggles((prev) => ({ ...prev, [key]: !prev[key] }));
                  toast.success(`Updated "${title}"`);
                }}
                className={cn(
                  'relative h-6 w-11 shrink-0 rounded-full transition-colors',
                  toggles[key] ? 'bg-brand' : 'bg-line'
                )}
              >
                <span
                  className={cn(
                    'absolute top-0.5 left-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform',
                    toggles[key] && 'translate-x-5'
                  )}
                />
              </button>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
