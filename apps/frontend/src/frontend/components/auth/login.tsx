'use client';

import { useForm, SubmitHandler, FormProvider } from 'react-hook-form';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import Link from 'next/link';
import { Button } from '@gitroom/react/form/button';
import { Input } from '@gitroom/react/form/input';
import { useMemo, useState } from 'react';
import { classValidatorResolver } from '@hookform/resolvers/class-validator';
import { LoginUserDto } from '@gitroom/nestjs-libraries/dtos/auth/login.user.dto';
import { GithubProvider } from '@gitroom/frontend/components/auth/providers/github.provider';
import { OauthProvider } from '@gitroom/frontend/components/auth/providers/oauth.provider';
import { GoogleProvider } from '@gitroom/frontend/components/auth/providers/google.provider';
import { AppleProvider } from '@gitroom/frontend/components/auth/providers/apple.provider';
import { useVariables } from '@gitroom/react/helpers/variable.context';
import { FarcasterProvider } from '@gitroom/frontend/components/auth/providers/farcaster.provider';
import WalletProvider from '@gitroom/frontend/components/auth/providers/wallet.provider';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
type Inputs = {
  email: string;
  password: string;
  providerToken: '';
  provider: 'LOCAL';
};
export function Login() {
  const t = useT();
  const [loading, setLoading] = useState(false);
  const [notActivated, setNotActivated] = useState(false);
  const {
    isGeneral,
    neynarClientId,
    appleClientId,
    billingEnabled,
    genericOauth,
  } = useVariables();
  const resolver = useMemo(() => {
    return classValidatorResolver(LoginUserDto);
  }, []);
  const form = useForm<Inputs>({
    resolver,
    defaultValues: {
      providerToken: '',
      provider: 'LOCAL',
    },
  });
  const fetchData = useFetch();
  const onSubmit: SubmitHandler<Inputs> = async (data) => {
    setLoading(true);
    setNotActivated(false);
    try {
      const login = await fetchData('/auth/login', {
        method: 'POST',
        body: JSON.stringify({
          ...data,
          provider: 'LOCAL',
        }),
      });
      if (!login.ok) {
        let errorMessage = 'Unable to sign in. Please check your credentials.';
        const raw = await login.text();
        if (raw) {
          try {
            const parsed = JSON.parse(raw) as { message?: string };
            errorMessage = parsed.message || raw;
          } catch {
            errorMessage = raw;
          }
        }
        if (errorMessage === 'User is not activated') {
          setNotActivated(true);
        } else {
          form.setError('email', {
            message: errorMessage,
          });
        }
        setLoading(false);
      }
    } catch {
      form.setError('email', {
        message: 'Could not reach the server. Please try again.',
      });
      setLoading(false);
    }
  };
  return (
    <FormProvider {...form}>
      <form className="flex-1 flex" onSubmit={form.handleSubmit(onSubmit)}>
        <div className="flex flex-col flex-1">
          <div className="mb-[8px]">
            <h1 className="text-[28px] font-[700] tracking-[-0.02em] text-btnText text-start">
              {t('sign_in', 'Sign In')}
            </h1>
            <p className="text-[13px] text-textItemBlur mt-[4px]">
              Welcome back — enter your credentials to continue.
            </p>
          </div>
          <div className="text-[13px] font-[500] text-textItemBlur mt-[20px] mb-[10px]">
            {t('continue_with', 'Continue With')}
          </div>
          <div className="flex flex-col">
            {isGeneral && genericOauth ? (
              <OauthProvider />
            ) : !isGeneral ? (
              <GithubProvider />
            ) : (
              <div className="gap-[8px] flex">
                <GoogleProvider />
                {!!appleClientId && <AppleProvider />}
                {!!neynarClientId && <FarcasterProvider />}
                {billingEnabled && <WalletProvider />}
              </div>
            )}
            <div className="flex items-center gap-[12px] my-[20px]">
              <div className="flex-1 h-[1px] bg-newBorder" />
              <span className="text-[12px] font-[500] uppercase tracking-wider text-textItemBlur">
                {t('or', 'or')}
              </span>
              <div className="flex-1 h-[1px] bg-newBorder" />
            </div>
            <div className="flex flex-col gap-[8px]">
              <div className="text-textColor">
                <Input
                  label="Email"
                  translationKey="label_email"
                  {...form.register('email')}
                  type="email"
                  placeholder={t('email_address', 'Email Address')}
                />
                <Input
                  label="Password"
                  translationKey="label_password"
                  {...form.register('password')}
                  autoComplete="off"
                  type="password"
                  placeholder={t('label_password', 'Password')}
                />
              </div>
              {notActivated && (
                <div className="bg-amber-500/10 border border-amber-500/30 rounded-[12px] p-4 mb-2">
                  <p className="text-amber-700 dark:text-amber-300 text-sm mb-2">
                    {t(
                      'account_not_activated',
                      'Your account is not activated yet. Please check your email for the activation link.'
                    )}
                  </p>
                  <Link
                    href="/auth/activate"
                    className="text-[#FF5B1F] font-[600] hover:underline text-sm"
                  >
                    {t('resend_activation_email', 'Resend Activation Email')}
                  </Link>
                </div>
              )}
              <div className="text-center mt-4">
                <div className="w-full flex">
                  <Button
                    type="submit"
                    className="flex-1 !rounded-full !h-[48px] text-[15px]"
                    loading={loading}
                  >
                    {t('sign_in_1', 'Sign in')}
                  </Button>
                </div>
                <p className="mt-5 text-[13px] text-textItemBlur">
                  {t('don_t_have_an_account', "Don't Have An Account?")}&nbsp;
                  <Link
                    href="/auth"
                    className="text-[#FF5B1F] hover:text-[#E84B14] font-[600] hover:underline cursor-pointer"
                  >
                    {t('sign_up', 'Sign Up')}
                  </Link>
                </p>
                <p className="mt-2 text-[13px]">
                  <Link
                    href="/auth/forgot"
                    className="text-textItemBlur hover:text-[#FF5B1F] hover:underline cursor-pointer transition-colors"
                  >
                    {t('forgot_password', 'Forgot password')}
                  </Link>
                </p>
              </div>
            </div>
          </div>
        </div>
      </form>
    </FormProvider>
  );
}
