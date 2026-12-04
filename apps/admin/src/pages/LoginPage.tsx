import { zodResolver } from '@hookform/resolvers/zod';
import { ArrowLeft, Lock, Mail, ShieldCheck } from 'lucide-react';
import { useForm } from 'react-hook-form';
import { Link, useNavigate } from 'react-router-dom';
import { toast } from 'sonner';
import { z } from 'zod';
import { Logo } from '@/components/Logo';

const loginSchema = z.object({
  email: z.string().email('Enter a valid email address'),
  password: z.string().min(6, 'Password must be at least 6 characters'),
});

type LoginFormValues = z.infer<typeof loginSchema>;

export default function LoginPage() {
  const navigate = useNavigate();

  const {
    register,
    handleSubmit,
    formState: { errors },
  } = useForm<LoginFormValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: {
      email: 'admin@socialite.app',
      password: 'password123',
    },
  });

  const onSubmit = () => {
    toast.success('Signed in to Socialite Admin (Design Preview)');
    navigate('/');
  };

  return (
    <div className="grid min-h-screen bg-canvas lg:grid-cols-12">
      {/* Left Login Card */}
      <div className="flex items-center justify-center px-6 py-12 lg:col-span-5">
        <div className="w-full max-w-md rounded-3xl border border-line bg-surface p-8 shadow-sm">
          <div className="mb-6 flex items-center justify-between">
            <Logo />
            <Link
              to="/"
              className="inline-flex items-center gap-1 text-xs font-bold text-brand hover:underline"
            >
              <ArrowLeft className="h-3.5 w-3.5" />
              Dashboard
            </Link>
          </div>

          <h1 className="text-2xl font-extrabold tracking-tight text-ink">
            Welcome back, Operator
          </h1>
          <p className="mt-1 text-sm text-muted">
            Sign in to monitor publishing health, workspaces, and queues.
          </p>

          <form onSubmit={handleSubmit(onSubmit)} className="mt-6 space-y-4">
            <div>
              <label className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-muted">
                Email Address
              </label>
              <div className="relative">
                <Mail className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
                <input
                  type="email"
                  {...register('email')}
                  className="w-full rounded-xl border border-line bg-canvas py-2.5 pl-10 pr-3.5 text-sm text-ink outline-none focus:border-brand focus:bg-surface"
                />
              </div>
              {errors.email && (
                <p className="mt-1 text-xs text-rose-600">{errors.email.message}</p>
              )}
            </div>

            <div>
              <label className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-muted">
                Password
              </label>
              <div className="relative">
                <Lock className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted" />
                <input
                  type="password"
                  {...register('password')}
                  className="w-full rounded-xl border border-line bg-canvas py-2.5 pl-10 pr-3.5 text-sm text-ink outline-none focus:border-brand focus:bg-surface"
                />
              </div>
              {errors.password && (
                <p className="mt-1 text-xs text-rose-600">{errors.password.message}</p>
              )}
            </div>

            <button
              type="submit"
              className="mt-2 flex h-11 w-full items-center justify-center rounded-full bg-brand text-sm font-bold text-white shadow-sm transition-colors hover:bg-brand-hover"
            >
              Sign In to Console
            </button>
          </form>
        </div>
      </div>

      {/* Right Executive Showcase Panel */}
      <div className="hidden flex-col justify-between bg-[#141417] p-12 text-white lg:col-span-7 lg:flex">
        <div className="inline-flex w-fit items-center gap-2 rounded-full border border-white/15 bg-white/5 px-3.5 py-1.5 text-xs font-semibold text-[#ff8c61]">
          <ShieldCheck className="h-4 w-4" />
          Socialite Operations Control Center
        </div>

        <div className="max-w-xl space-y-6">
          <h2 className="text-4xl font-extrabold leading-tight tracking-tight">
            One unified console for <span className="text-brand">multi-channel</span> reliability.
          </h2>
          <p className="text-base leading-relaxed text-white/70">
            Track scheduled post throughput, Meta Graph OAuth health, billing revenue, and
            background worker queues in real time.
          </p>
          <div className="grid grid-cols-3 gap-4 pt-2">
            {[
              ['99.98%', 'API Uptime'],
              ['74.8K', 'Posts / 30d'],
              ['60s', 'Cron Precision'],
            ].map(([val, label]) => (
              <div key={label} className="rounded-2xl border border-white/10 bg-white/5 p-4">
                <div className="text-2xl font-extrabold text-white">{val}</div>
                <div className="mt-1 text-xs text-white/60">{label}</div>
              </div>
            ))}
          </div>
        </div>

        <div className="text-xs text-white/40">
          Socialite Admin UI &middot; Tailwind CSS v4 + React 19
        </div>
      </div>
    </div>
  );
}
