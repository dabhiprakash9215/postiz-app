import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { toast } from 'sonner';
import { Copy, ShieldCheck } from 'lucide-react';
import {
  buttonClass,
  fieldClass,
  panelClass,
  primaryButtonClass,
  QueryState,
} from '@/components/ConsoleData';
import { PageHeader } from '@/components/PageHeader';
import { api, getApiErrorMessage } from '@/lib/api';
import { type ConsoleSettings, useConsoleSettings } from '@/lib/console';
import { queryClient } from '@/lib/queryClient';

const switches = [
  {
    key: 'autoRetry',
    title: 'Automatic rate-limit retries',
    description: 'Retry eligible scheduled posts after the provider cooldown.',
  },
  {
    key: 'tokenAlerts',
    title: 'Expiring token digest',
    description:
      'Send a daily summary to the support email when OAuth tokens expire within 7 days.',
  },
  {
    key: 'strictOrigin',
    title: 'Strict dashboard origin checks',
    description:
      'Require same-origin browser writes on the main dashboard. Admin writes always require the admin origin.',
  },
] as const;

function Configuration({
  settings,
  meta,
}: {
  settings: ConsoleSettings;
  meta: Record<string, string>;
}) {
  const [tab, setTab] = useState<'General' | 'Controls' | 'Meta App Review'>('General');
  const {
    register,
    handleSubmit,
    formState: { errors, isSubmitting, isDirty },
    reset,
  } = useForm<ConsoleSettings>({
    defaultValues: { ...settings, supportEmail: settings.supportEmail ?? '' },
  });

  const save = handleSubmit(async (values) => {
    try {
      const result = await api.put<ConsoleSettings>('/console/settings', {
        ...values,
        supportEmail: values.supportEmail || null,
      });
      reset({ ...result.data, supportEmail: result.data.supportEmail ?? '' });
      await queryClient.invalidateQueries({ queryKey: ['console', 'settings'] });
      toast.success('Settings saved');
    } catch (error) {
      toast.error(getApiErrorMessage(error, 'Settings could not be saved'));
    }
  });

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap gap-2" aria-label="Settings sections">
        {(['General', 'Controls', 'Meta App Review'] as const).map((name) => (
          <button
            key={name}
            type="button"
            className={tab === name ? primaryButtonClass : buttonClass}
            onClick={() => setTab(name)}
            aria-pressed={tab === name}
          >
            {name}
          </button>
        ))}
      </div>

      {tab === 'Meta App Review' ? (
        <section className={panelClass + ' space-y-4 p-6'}>
          <div className="flex items-center gap-2.5 border-b border-line pb-3">
            <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-brand/10 text-brand">
              <ShieldCheck size={17} />
            </div>
            <div>
              <h2 className="text-base font-extrabold text-ink">Meta verification endpoints</h2>
              <p className="text-xs text-muted">
                Public compliance URLs configured for Meta App Dashboard
              </p>
            </div>
          </div>
          <dl className="space-y-2.5">
            {Object.entries(meta).map(([label, endpoint]) => (
              <div
                key={label}
                className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-line/80 bg-canvas px-4 py-3"
              >
                <div>
                  <dt className="text-xs font-bold uppercase tracking-wider text-ink">{label}</dt>
                  <dd className="mt-0.5 break-all font-mono text-xs text-brand">{endpoint}</dd>
                </div>
                <button
                  type="button"
                  onClick={() => {
                    void navigator.clipboard?.writeText(endpoint);
                    toast.success(`Copied ${label}`);
                  }}
                  className={buttonClass + ' px-3 py-1.5'}
                >
                  <Copy size={12} /> Copy
                </button>
              </div>
            ))}
          </dl>
        </section>
      ) : (
        <form onSubmit={(event) => void save(event)} className={panelClass + ' space-y-5 p-6'}>
          {tab === 'General' ? (
            <div className="grid gap-5 sm:grid-cols-2">
              <label className="space-y-1.5 text-xs font-bold uppercase tracking-wider text-muted">
                Console name
                <input
                  className={fieldClass}
                  {...register('appName', { required: true, minLength: 2, maxLength: 80 })}
                />
              </label>
              <label className="space-y-1.5 text-xs font-bold uppercase tracking-wider text-muted">
                Support contact email
                <input
                  type="email"
                  maxLength={254}
                  className={fieldClass}
                  {...register('supportEmail')}
                />
              </label>
              <label className="space-y-1.5 text-xs font-bold uppercase tracking-wider text-muted">
                Dashboard refresh interval (seconds)
                <input
                  type="number"
                  min={5}
                  max={300}
                  className={fieldClass}
                  {...register('refreshIntervalSec', {
                    required: true,
                    min: 5,
                    max: 300,
                    valueAsNumber: true,
                  })}
                />
              </label>
            </div>
          ) : (
            <div className="space-y-3">
              {switches.map(({ key, title, description }) => (
                <label
                  key={key}
                  className="flex cursor-pointer items-center justify-between gap-4 rounded-xl border border-line/80 bg-canvas p-4 transition-colors hover:border-brand/35"
                >
                  <span>
                    <strong className="text-sm font-bold text-ink">{title}</strong>
                    <span className="mt-0.5 block text-xs text-muted">{description}</span>
                  </span>
                  <input
                    className="h-5 w-5 shrink-0 accent-brand"
                    type="checkbox"
                    {...register(key)}
                  />
                </label>
              ))}
            </div>
          )}

          {(errors.appName || errors.refreshIntervalSec) && (
            <p role="alert" className="text-xs font-semibold text-rose-600">
              Use a 2–80 character name and an interval between 5 and 300 seconds.
            </p>
          )}

          <div className="flex flex-wrap gap-2 border-t border-line pt-4">
            <button className={primaryButtonClass} disabled={!isDirty || isSubmitting}>
              {isSubmitting ? 'Saving…' : 'Save changes'}
            </button>
            <button
              type="button"
              className={buttonClass}
              disabled={isSubmitting}
              onClick={async () => {
                await queryClient.invalidateQueries({ queryKey: ['console', 'settings'] });
                const current = queryClient.getQueryData<{ settings: ConsoleSettings }>([
                  'console',
                  'settings',
                  undefined,
                ])?.settings;
                if (current) reset({ ...current, supportEmail: current.supportEmail ?? '' });
              }}
            >
              Reload saved settings
            </button>
          </div>
        </form>
      )}
    </div>
  );
}

export default function SettingsPage() {
  const query = useConsoleSettings();
  return (
    <div className="mx-auto max-w-4xl space-y-6">
      <PageHeader
        badge="Configuration"
        title="Console Settings"
        description="Manage console defaults, operational controls, and Meta verification endpoints."
      />
      <QueryState query={query}>
        {query.data && <Configuration settings={query.data.settings} meta={query.data.meta} />}
      </QueryState>
    </div>
  );
}
