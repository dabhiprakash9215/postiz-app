import { zodResolver } from '@hookform/resolvers/zod';
import { useState, type FormEvent } from 'react';
import {
  Activity,
  ArrowRight,
  CheckCircle2,
  Eye,
  EyeOff,
  KeyRound,
  Lock,
  Mail,
  ShieldCheck,
  Sparkles,
} from 'lucide-react';
import { useForm } from 'react-hook-form';
import { Navigate } from 'react-router-dom';
import { z } from 'zod';
import { Logo } from '@/components/Logo';
import { signIn, useAdminAuth, verifySignIn } from '@/hooks/useAdminAuth';
import { api, getApiErrorMessage } from '@/lib/api';

const loginSchema = z.object({
  email: z.string().trim().email('Enter a valid email address').max(254),
  password: z.string().min(1, 'Enter your password').max(72),
});

type LoginFormValues = z.infer<typeof loginSchema>;

export default function LoginPage() {
  const { user } = useAdminAuth();
  const [invite, setInvite] = useState(() => new URLSearchParams(window.location.hash.slice(1)).get('invite'));
  const [challenge, setChallenge] = useState<string>();
  const [verificationError, setVerificationError] = useState('');
  const [verifying, setVerifying] = useState(false);
  const [showPassword, setShowPassword] = useState(false);

  const {
    register,
    handleSubmit,
    resetField,
    setError,
    formState: { errors, isSubmitting },
  } = useForm<LoginFormValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: { email: '', password: '' },
  });

  const onSubmit = async ({ email, password }: LoginFormValues) => {
    try {
      if (invite) {
        await api.post('/console/invitations/accept', { email, password, token: invite });
        window.history.replaceState(null, '', window.location.pathname);
        setInvite(null);
      }
      const pendingChallenge = await signIn(email, password);
      if (pendingChallenge) {
        resetField('password');
        setChallenge(pendingChallenge);
      }
    } catch (error) {
      resetField('password');
      setError('root', { message: getApiErrorMessage(error, 'Could not sign in') });
    }
  };

  async function confirm(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!challenge) return;
    const form = event.currentTarget;
    const code = String(new FormData(form).get('code'));
    setVerifying(true);
    setVerificationError('');
    try {
      await verifySignIn(challenge, code);
    } catch (error) {
      form.reset();
      setVerificationError(getApiErrorMessage(error, 'Verification failed'));
    } finally {
      setVerifying(false);
    }
  }

  if (user) return <Navigate to="/" replace />;

  return (
    <div className="grid min-h-screen bg-canvas lg:grid-cols-12">
      {/* Left Auth Column */}
      <div className="relative flex flex-col justify-center overflow-hidden px-6 py-10 sm:px-10 lg:col-span-5 xl:px-14">
        {/* Soft warm ambient backdrop */}
        <div
          aria-hidden="true"
          className="pointer-events-none absolute -top-32 -left-32 h-96 w-96 rounded-full bg-brand/10 blur-[110px]"
        />

        <div className="relative mx-auto w-full max-w-[430px]">
          <div className="rounded-[28px] border border-line bg-surface p-8 shadow-[0_24px_60px_-20px_rgba(19,19,22,0.12)] sm:p-9">
            <div className="mb-7 flex items-center justify-between gap-3">
              <Logo />
              <span className="inline-flex items-center gap-1 rounded-full border border-emerald-500/20 bg-emerald-500/10 px-2.5 py-1 text-[10.5px] font-bold text-emerald-700">
                <Lock className="h-3 w-3" />
                Protected
              </span>
            </div>

            <div className="space-y-1.5">
              <h1 className="text-[26px] font-extrabold tracking-[-0.03em] text-ink">
                {challenge
                  ? 'Verify your sign-in'
                  : invite
                  ? 'Accept console invitation'
                  : 'Sign in to Socialite Admin'}
              </h1>
              <p className="text-sm leading-relaxed text-muted">
                {challenge
                  ? 'Enter the six-digit verification code sent to your email address.'
                  : 'Monitor publishing velocity, Meta OAuth connections, cron workers, and billing.'}
              </p>
            </div>

            {challenge ? (
              <form onSubmit={(event) => void confirm(event)} className="mt-7 space-y-5">
                <div>
                  <label
                    htmlFor="otp-code"
                    className="mb-2 block text-[11px] font-bold uppercase tracking-[0.08em] text-muted"
                  >
                    6-Digit Verification Code
                  </label>
                  <div className="relative">
                    <KeyRound className="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
                    <input
                      id="otp-code"
                      type="text"
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      name="code"
                      pattern="[0-9]{6}"
                      placeholder="000000"
                      required
                      maxLength={6}
                      className="h-12 w-full rounded-xl border border-line bg-canvas pl-11 pr-4 font-mono text-base font-bold tracking-[0.35em] text-ink outline-none transition-all focus:border-brand focus:bg-surface focus:ring-4 focus:ring-brand/10"
                    />
                  </div>
                </div>

                {verificationError && (
                  <p
                    role="alert"
                    className="rounded-xl border border-rose-500/25 bg-rose-500/10 px-3.5 py-2.5 text-xs font-semibold text-rose-700"
                  >
                    {verificationError}
                  </p>
                )}

                <button
                  type="submit"
                  className="flex h-12 w-full items-center justify-center gap-2 rounded-full bg-brand text-sm font-bold text-white shadow-[0_10px_24px_-6px_rgba(255,91,31,0.55)] transition-all hover:bg-brand-hover disabled:opacity-60"
                  disabled={verifying}
                >
                  {verifying ? 'Verifying code…' : 'Verify & Open Console'}
                  {!verifying && <ArrowRight className="h-4 w-4" />}
                </button>

                <button
                  type="button"
                  className="w-full text-center text-xs font-bold text-muted transition-colors hover:text-brand"
                  disabled={verifying}
                  onClick={() => {
                    setChallenge(undefined);
                    setVerificationError('');
                  }}
                >
                  &larr; Start sign-in again
                </button>
              </form>
            ) : (
              <form onSubmit={handleSubmit(onSubmit)} className="mt-7 space-y-5">
                <div>
                  <label
                    htmlFor="admin-email"
                    className="mb-2 block text-[11px] font-bold uppercase tracking-[0.08em] text-muted"
                  >
                    Operator Email
                  </label>
                  <div className="relative">
                    <Mail className="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
                    <input
                      id="admin-email"
                      type="email"
                      autoComplete="username"
                      placeholder="operator@socialite.app"
                      {...register('email')}
                      className="h-12 w-full rounded-xl border border-line bg-canvas pl-11 pr-4 text-sm font-medium text-ink placeholder:text-muted/60 outline-none transition-all focus:border-brand focus:bg-surface focus:ring-4 focus:ring-brand/10"
                    />
                  </div>
                  {errors.email && (
                    <p className="mt-1.5 text-xs font-semibold text-rose-600">{errors.email.message}</p>
                  )}
                </div>

                <div>
                  <label
                    htmlFor="admin-password"
                    className="mb-2 block text-[11px] font-bold uppercase tracking-[0.08em] text-muted"
                  >
                    Password
                  </label>
                  <div className="relative">
                    <Lock className="pointer-events-none absolute left-4 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
                    <input
                      id="admin-password"
                      type={showPassword ? 'text' : 'password'}
                      autoComplete="current-password"
                      placeholder="Enter your password"
                      {...register('password')}
                      className="h-12 w-full rounded-xl border border-line bg-canvas pl-11 pr-11 text-sm font-medium text-ink placeholder:text-muted/60 outline-none transition-all focus:border-brand focus:bg-surface focus:ring-4 focus:ring-brand/10"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword((prev) => !prev)}
                      aria-label={showPassword ? 'Hide password' : 'Show password'}
                      className="absolute right-3.5 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-muted transition-colors hover:text-ink"
                    >
                      {showPassword ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
                    </button>
                  </div>
                  {errors.password && (
                    <p className="mt-1.5 text-xs font-semibold text-rose-600">
                      {errors.password.message}
                    </p>
                  )}
                </div>

                {errors.root && (
                  <p
                    role="alert"
                    className="rounded-xl border border-rose-500/25 bg-rose-500/10 px-3.5 py-2.5 text-xs font-semibold text-rose-700"
                  >
                    {errors.root.message}
                  </p>
                )}

                <button
                  type="submit"
                  disabled={isSubmitting}
                  className="mt-1 flex h-12 w-full items-center justify-center gap-2 rounded-full bg-brand text-sm font-bold text-white shadow-[0_12px_28px_-6px_rgba(255,91,31,0.55)] transition-all hover:bg-brand-hover active:scale-[0.99] disabled:opacity-60"
                >
                  <span>{isSubmitting ? 'Authenticating…' : 'Sign In to Console'}</span>
                  {!isSubmitting && <ArrowRight className="h-4 w-4" />}
                </button>
              </form>
            )}

            <div className="mt-7 flex items-center justify-between border-t border-line pt-4 text-[11.5px] text-muted">
              <span className="inline-flex items-center gap-1.5">
                <ShieldCheck className="h-3.5 w-3.5 text-brand" />
                Session-secured console access
              </span>
              <span className="font-semibold text-ink/70">v2.0</span>
            </div>
          </div>
        </div>
      </div>

      {/* Right Executive Showcase Canvas */}
      <div className="relative hidden flex-col justify-between overflow-hidden bg-[#0d0d10] p-10 text-white lg:col-span-7 lg:flex xl:p-14">
        {/* Atmospheric Coral & Indigo Glow Mesh */}
        <div
          aria-hidden="true"
          className="pointer-events-none absolute -top-24 right-[-60px] h-[440px] w-[440px] rounded-full bg-[#FF5B1F]/22 blur-[130px]"
        />
        <div
          aria-hidden="true"
          className="pointer-events-none absolute -bottom-28 left-[-40px] h-[380px] w-[380px] rounded-full bg-[#FF8458]/14 blur-[120px]"
        />
        <div
          aria-hidden="true"
          className="pointer-events-none absolute inset-0 opacity-[0.22]"
          style={{
            backgroundImage: 'radial-gradient(rgba(255,255,255,0.2) 1px, transparent 1px)',
            backgroundSize: '24px 24px',
          }}
        />

        {/* Top Badge Row */}
        <div className="relative flex items-center justify-between">
          <div className="inline-flex items-center gap-2 rounded-full border border-white/12 bg-white/[0.06] px-4 py-1.5 text-xs font-semibold text-[#ff9369] backdrop-blur-md">
            <ShieldCheck className="h-4 w-4 text-[#FF5B1F]" />
            Socialite Operations Control Center
          </div>
          <div className="inline-flex items-center gap-2 rounded-full border border-emerald-400/20 bg-emerald-400/10 px-3 py-1 text-[11px] font-bold text-emerald-300">
            <span className="h-1.5 w-1.5 animate-pulse rounded-full bg-emerald-400" />
            All Workers Online
          </div>
        </div>

        {/* Center Rich Telemetry Preview Card */}
        <div className="relative my-8 space-y-6">
          <div className="max-w-xl space-y-3">
            <h2 className="text-4xl font-extrabold leading-[1.12] tracking-[-0.03em] xl:text-[44px]">
              Precision control over{' '}
              <span className="bg-gradient-to-r from-[#FF5B1F] to-[#ff9b73] bg-clip-text text-transparent">
                social publishing
              </span>
              .
            </h2>
            <p className="text-[15.5px] leading-relaxed text-white/65">
              Inspect scheduled queues, Meta Graph API channel health, Laravel orchestrator cron
              jobs, and workspace billing from one command console.
            </p>
          </div>

          {/* Floating Glass Console Preview Widget */}
          <div className="rounded-3xl border border-white/10 bg-white/[0.04] p-6 shadow-2xl backdrop-blur-xl">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 pb-4">
              <div className="flex items-center gap-2.5">
                <div className="flex h-8 w-8 items-center justify-center rounded-xl bg-[#FF5B1F]/20 text-[#FF5B1F]">
                  <Activity className="h-4 w-4" />
                </div>
                <div>
                  <div className="text-xs font-bold text-white">Live Telemetry Snapshot</div>
                  <div className="text-[11px] text-white/50">
                    Orchestrator Cron &middot; Meta Graph v26.0
                  </div>
                </div>
              </div>
              <span className="inline-flex items-center gap-1 rounded-full bg-white/10 px-3 py-1 text-[11px] font-semibold text-white/80">
                <Sparkles className="h-3 w-3 text-[#FF5B1F]" />
                Super Admin Ready
              </span>
            </div>

            <div className="mt-5 grid grid-cols-3 gap-3">
              {[
                { label: 'Scheduler Cadence', value: '60s', note: 'Active loop' },
                { label: 'Channel Health', value: '99.8%', note: 'OAuth verified' },
                { label: 'Billing Sync', value: 'Stripe + RZP', note: 'Live webhooks' },
              ].map((stat) => (
                <div
                  key={stat.label}
                  className="rounded-2xl border border-white/8 bg-white/[0.03] p-4"
                >
                  <div className="text-[11px] font-medium text-white/50">{stat.label}</div>
                  <div className="mt-1.5 text-xl font-extrabold tracking-tight text-white">
                    {stat.value}
                  </div>
                  <div className="mt-1 inline-flex items-center gap-1 text-[11px] font-semibold text-emerald-400">
                    <CheckCircle2 className="h-3 w-3" />
                    {stat.note}
                  </div>
                </div>
              ))}
            </div>

            {/* Mini Publishing Bar Preview */}
            <div className="mt-5 flex items-end gap-2 rounded-2xl border border-white/8 bg-black/25 px-4 py-3.5 h-24">
              {[38, 52, 47, 68, 60, 82, 74, 92, 85, 96, 88, 100].map((height, idx) => (
                <div
                  key={idx}
                  className="flex-1 rounded-t-md bg-gradient-to-t from-[#FF5B1F]/70 to-[#ff8b5e]"
                  style={{ height: `${height}%` }}
                />
              ))}
            </div>
          </div>
        </div>

        {/* Bottom Footer Row */}
        <div className="relative flex items-center justify-between border-t border-white/10 pt-5 text-xs text-white/45">
          <span>Socialite Operations Console &middot; Role-Guarded Access</span>
          <span>Same-Origin &amp; 2FA Protected</span>
        </div>
      </div>
    </div>
  );
}
