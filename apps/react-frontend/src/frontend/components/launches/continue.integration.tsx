'use client';

import { FC, ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { HttpStatusCode } from 'axios';
import { useRouter } from 'next/navigation';
import { Redirect } from '@gitroom/frontend/components/layout/redirect';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { continueProviderList } from '@gitroom/frontend/components/new-launch/providers/continue-provider/list';
import { IntegrationContext } from '@gitroom/frontend/components/launches/helpers/use.integration';
import { newDayjs } from '@gitroom/frontend/components/layout/set.timezone';
import { useVariables } from '@gitroom/react/helpers/variable.context';
import { ToolTip } from '@gitroom/frontend/components/layout/top.tip';
import { LogoTextComponent } from '@gitroom/frontend/components/ui/logo-text.component';
import { PlatformIcon } from '@gitroom/frontend/components/ui/platform.icon.component';

interface TwoStepState {
  integrationId: string;
  onboarding: boolean;
  pages: any[];
  returnURL?: string;
  dashboardOnly?: boolean;
}

interface SuccessState {
  message: string;
}

export const ContinueIntegration: FC<{
  provider: string;
  searchParams: any;
  logged: boolean;
}> = (props) => {
  const { provider, searchParams, logged } = props;
  const { push } = useRouter();
  const t = useT();
  const fetch = useFetch();
  const { extensionId, backendUrl } = useVariables();
  const [error, setError] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [twoStepState, setTwoStepState] = useState<TwoStepState | null>(null);
  const [successState, setSuccessState] = useState<SuccessState | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const callbackStarted = useRef(false);

  // Helper to handle navigation - redirects if logged or returnURL exists, otherwise shows inline
  const navigateOrShow = useCallback(
    (path: string, returnURL: string | undefined, successMessage: string, dashboardOnly = false) => {
      if (returnURL) {
        // If returnURL exists, always redirect to it with the path params
        const params = path.includes('?') ? path.split('?')[1] : '';
        // a returnURL of the public API may carry its own query string
        const separator = returnURL.includes('?') ? '&' : '?';
        push(params ? `${returnURL}${separator}${params}` : returnURL);
      } else if (logged || dashboardOnly) {
        // If logged in without returnURL, use normal navigation
        push(path);
      } else {
        // If not logged in without returnURL, show success inline
        setSuccessState({ message: successMessage });
      }
    },
    [logged, push]
  );
  const modifiedParams = useMemo(() => {
    if (provider === 'mewe') {
      return {
        state: searchParams.state || '',
        code: searchParams.loginRequestToken || '',
        refresh: searchParams.refresh || '',
      };
    }
    if (provider === 'x' && searchParams.oauth_token) {
      return {
        state: searchParams.oauth_token || '',
        code: searchParams.oauth_verifier || '',
        refresh: searchParams.refresh || '',
      };
    }

    if (provider === 'tiktok-business') {
      // The TikTok Business API redirects back with `auth_code` instead of `code`
      return {
        state: searchParams.state || '',
        code: searchParams.auth_code || searchParams.code || '',
        refresh: searchParams.refresh || '',
      };
    }

    if (provider === 'vk') {
      return {
        ...searchParams,
        state: searchParams.state || '',
        code: searchParams.code + '&&&&' + searchParams.device_id,
      };
    }

    if (provider === 'mewe') {
      const hash =
        typeof window !== 'undefined' ? window.location.hash.substring(1) : '';
      const hashParams = new URLSearchParams(hash);
      return {
        state: hashParams.get('state') || searchParams.state || '',
        code: hashParams.get('loginRequestToken') || '',
        refresh: searchParams.refresh || '',
      };
    }

    return searchParams;
  }, []);

  useEffect(() => {
    if (callbackStarted.current) return;
    callbackStarted.current = true;
    (async () => {
      const timezone = String(newDayjs().utcOffset());

      // Try public endpoint first (handles both public and fallback scenarios)
      let data = await fetch(`/integrations/social-connect/${provider}`, {
        method: 'POST',
        body: JSON.stringify({ ...modifiedParams, timezone }),
      });

      // If public endpoint fails with specific errors, try authenticated endpoint
      if (data.status === HttpStatusCode.BadRequest) {
        const errorData = await data.json().catch(() => ({}));
        // "Invalid connection type" means this wasn't started as a public flow
        if (
          errorData.message?.includes('Invalid connection type') ||
          errorData.message?.includes('Invalid or expired state')
        ) {
          data = await fetch(`/integrations/social-connect/${provider}`, {
            method: 'POST',
            body: JSON.stringify({ ...modifiedParams, timezone }),
          });
        }
      }

      if (data.status === HttpStatusCode.PreconditionFailed) {
        const { returnURL } = await data.json().catch(() => ({}));
        navigateOrShow(
          `/launches?precondition=true`,
          returnURL,
          'Precondition failed'
        );
        return;
      }

      if (data.status === HttpStatusCode.NotAcceptable) {
        const { msg, returnURL } = await data.json();
        navigateOrShow(`/launches?msg=${msg}`, returnURL, msg);
        return;
      }

      if (
        data.status !== HttpStatusCode.Ok &&
        data.status !== HttpStatusCode.Created
      ) {
        const errorData = await data.json().catch(() => ({}));
        setErrorMessage(
          errorData.message || errorData.msg || 'Could not add provider'
        );
        setError(true);
        return;
      }

      const {
        inBetweenSteps,
        id,
        onboarding: resOnboarding,
        pages,
        returnURL,
        extensionToken,
        dashboardOnly,
      } = await data.json();
      const onboarding = resOnboarding || searchParams.onboarding === 'true';

      // Store refresh token in extension for background cookie refresh
      if (
        extensionToken &&
        extensionId &&
        typeof chrome !== 'undefined' &&
        chrome?.runtime?.sendMessage
      ) {
        try {
          chrome.runtime.sendMessage(
            extensionId,
            {
              type: 'STORE_REFRESH_TOKEN',
              provider,
              integrationId: id,
              jwt: extensionToken,
              backendUrl,
            },
            () => {
              if (chrome.runtime.lastError) {
                return;
              }
            }
          );
        } catch {
          // Silently ignore — extension may not be available
        }
      }

      // If it's a two-step provider, show the selection UI inline
      if (inBetweenSteps && (dashboardOnly || !searchParams.refresh)) {
        setTwoStepState({
          integrationId: id,
          onboarding,
          pages: pages || [],
          returnURL,
          dashboardOnly,
        });
        return;
      }

      navigateOrShow(
        `/launches?added=${provider}&msg=Channel Updated${
          onboarding ? '&onboarding=true' : ''
        }`,
        returnURL,
        'Channel Updated',
        dashboardOnly
      );
    })();
  }, []);

  const onSave = useCallback(
    async (data: any) => {
      if (!twoStepState) return;

      setIsSaving(true);

      try {
        // Use public or authenticated endpoint based on the flow
        const endpoint = logged || twoStepState.dashboardOnly
          ? `/integrations/provider/${twoStepState.integrationId}/connect`
          : `/integrations/public/provider/${twoStepState.integrationId}/connect`;

        const body = JSON.stringify({ ...modifiedParams, ...data });
        let response = await fetch(endpoint, {
          method: 'POST',
          body,
        });

        // Logged into another organization than the one the channel is added
        // to (a connect link or an invite link): save it by the connection state
        if (logged && !twoStepState.dashboardOnly && response.status === HttpStatusCode.NotFound) {
          response = await fetch(
            `/integrations/public/provider/${twoStepState.integrationId}/connect`,
            {
              method: 'POST',
              body,
            }
          );
        }

        if (
          response.status !== HttpStatusCode.Ok &&
          response.status !== HttpStatusCode.Created
        ) {
          const errorData = await response.json().catch(() => ({}));
          setErrorMessage(
            errorData.message || 'Failed to save channel configuration'
          );
          setError(true);
          return;
        }

        navigateOrShow(
          `/launches?added=${provider}&msg=Channel Added${
            twoStepState.onboarding ? '&onboarding=true' : ''
          }`,
          twoStepState.returnURL,
          'Channel Added',
          twoStepState.dashboardOnly
        );
      } finally {
        setIsSaving(false);
      }
    },
    [twoStepState, fetch, modifiedParams, provider, navigateOrShow]
  );

  const Provider = useMemo(() => {
    return (
      continueProviderList[provider as keyof typeof continueProviderList] ||
      null
    );
  }, [provider]);

  const providerDisplayName = useMemo(() => {
    const names: Record<string, string> = {
      facebook: 'Facebook',
      instagram: 'Instagram',
      'instagram-standalone': 'Instagram',
      'linkedin-page': 'LinkedIn Page',
      linkedin: 'LinkedIn',
      youtube: 'YouTube',
      gmb: 'Google Business',
      tumblr: 'Tumblr',
      'tiktok-business': 'TikTok Business',
      tiktok: 'TikTok',
      threads: 'Threads',
      x: 'X (Twitter)',
      pinterest: 'Pinterest',
      reddit: 'Reddit',
      mastodon: 'Mastodon',
      bluesky: 'Bluesky',
    };
    return (
      names[provider] ||
      (provider ? provider.charAt(0).toUpperCase() + provider.slice(1) : 'Channel')
    );
  }, [provider]);

  const shell = (children: ReactNode, maxWidth = 'max-w-[460px]', withTooltip = false) => (
    <div className="min-h-screen w-full flex flex-col items-center justify-center px-[20px] py-[40px] bg-newBgColor text-btnText relative overflow-hidden">
      {withTooltip && <ToolTip />}
      <div className="absolute inset-0 pointer-events-none overflow-hidden">
        <div className="absolute -top-[120px] left-[12%] w-[360px] h-[360px] bg-[#FF5B1F]/15 rounded-full blur-[120px]" />
        <div className="absolute -bottom-[120px] right-[12%] w-[340px] h-[340px] bg-[#FFB399]/25 rounded-full blur-[120px]" />
      </div>

      <div className={`relative z-10 w-full ${maxWidth} flex flex-col items-center gap-[24px]`}>
        <LogoTextComponent />
        <div className="w-full bg-newBgColorInner border border-newBorder shadow-[0_24px_60px_-15px_rgba(20,20,23,0.12)] rounded-[24px] p-[32px] mobile:p-[24px]">
          {children}
        </div>
      </div>
    </div>
  );

  // Success state for non-logged users without returnURL
  if (successState) {
    return shell(
      <div className="text-center flex flex-col items-center gap-[18px]">
        <div className="inline-flex items-center gap-[8px] px-[12px] py-[5px] rounded-full bg-emerald-500/10 border border-emerald-500/20 text-[12px] font-[600] text-emerald-600 dark:text-emerald-400">
          {provider && <PlatformIcon identifier={provider} size={16} iconClassName="rounded-[4px]" />}
          <span>{providerDisplayName}</span>
        </div>

        <div className="w-[68px] h-[68px] rounded-[20px] bg-emerald-500/12 border border-emerald-500/20 flex items-center justify-center">
          <svg
            className="w-[32px] h-[32px] text-emerald-500"
            fill="currentColor"
            viewBox="0 0 20 20"
          >
            <path
              fillRule="evenodd"
              d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z"
              clipRule="evenodd"
            />
          </svg>
        </div>

        <div className="flex flex-col gap-[8px]">
          <h1 className="text-[24px] font-[700] tracking-[-0.02em] text-btnText">
            {t('channel_connected', 'Channel Connected!')}
          </h1>
          <p className="text-[14px] leading-[1.6] text-textItemBlur max-w-[360px]">
            {successState.message ||
              t(
                'channel_connected_description',
                `Your ${providerDisplayName} channel has been successfully connected. You can close this window now.`
              )}
          </p>
        </div>
      </div>
    );
  }

  // Show the two-step selection UI
  if (twoStepState && Provider) {
    return shell(
      <div className="flex flex-col gap-[24px]">
        <div className="flex flex-col items-center gap-[8px] text-center">
          <div className="inline-flex items-center gap-[8px] px-[12px] py-[5px] rounded-full bg-boxFocused border border-[#FF5B1F]/20 text-[12px] font-[600] text-[#FF5B1F] mb-[4px]">
            {provider && <PlatformIcon identifier={provider} size={16} iconClassName="rounded-[4px]" />}
            <span>{providerDisplayName} Integration</span>
          </div>
          <h1 className="text-[24px] font-[700] tracking-[-0.02em] text-btnText">
            {t('configure_your_channel', 'Configure Your Channel')}
          </h1>
          <p className="text-[13.5px] text-textItemBlur max-w-[380px]">
            {provider === 'instagram'
              ? t('select_instagram_accounts_to_connect', 'Choose one or more Instagram accounts to connect.')
              : t(
                  'select_the_page_or_account',
                  `Select the ${providerDisplayName} page or account you want to connect.`
                )}
          </p>
        </div>

        <IntegrationContext.Provider
          value={{
            date: newDayjs(),
            value: [],
            allIntegrations: [],
            integration: {
              editor: 'normal',
              additionalSettings: '',
              display: '',
              time: [{ time: 0 }],
              id: twoStepState.integrationId,
              type: '',
              name: '',
              picture: '',
              inBetweenSteps: true,
              changeNickName: false,
              changeProfilePicture: false,
              identifier: provider,
            },
          }}
        >
          <Provider
            onSave={onSave}
            existingId={[]}
            initialData={twoStepState.pages}
            isSaving={isSaving}
            onBack={
              logged || twoStepState.dashboardOnly || twoStepState.returnURL
                ? () =>
                    navigateOrShow(
                      '/launches',
                      twoStepState.returnURL,
                      'Channel setup cancelled',
                      twoStepState.dashboardOnly
                    )
                : undefined
            }
          />
        </IntegrationContext.Provider>
      </div>,
      'max-w-[540px]',
      true
    );
  }

  if (error) {
    return shell(
      <div className="text-center flex flex-col items-center gap-[18px]">
        <div className="inline-flex items-center gap-[8px] px-[12px] py-[5px] rounded-full bg-red-500/10 border border-red-500/20 text-[12px] font-[600] text-red-500">
          {provider && <PlatformIcon identifier={provider} size={16} iconClassName="rounded-[4px]" />}
          <span>{providerDisplayName} Integration</span>
        </div>

        <div className="w-[68px] h-[68px] rounded-[20px] bg-red-500/12 border border-red-500/20 flex items-center justify-center">
          <svg
            className="w-[32px] h-[32px] text-red-500"
            fill="currentColor"
            viewBox="0 0 20 20"
          >
            <path
              fillRule="evenodd"
              d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z"
              clipRule="evenodd"
            />
          </svg>
        </div>

        <div className="flex flex-col gap-[8px]">
          <h1 className="text-[24px] font-[700] tracking-[-0.02em] text-btnText">
            {t('could_not_add_provider', 'Could not add provider')}
          </h1>
          <p className="text-[14px] leading-[1.6] text-textItemBlur max-w-[360px]">
            {errorMessage ||
              t(
                'you_are_being_redirected_back',
                'An error occurred. Please try again.'
              )}
          </p>
        </div>

        {logged && (
          <div className="w-full pt-[6px] flex flex-col items-center gap-[10px]">
            <button
              type="button"
              onClick={() => push('/launches')}
              className="w-full h-[42px] rounded-[12px] bg-[#FF5B1F] hover:bg-[#E84B14] text-white text-[14px] font-[600] transition-colors cursor-pointer"
            >
              {t('back_to_launches', 'Back to Launches')}
            </button>
            <span className="text-[12px] text-textItemBlur">
              {t('redirecting_automatically', 'Redirecting automatically in a moment...')}
            </span>
            <Redirect url="/launches" delay={3000} />
          </div>
        )}
      </div>
    );
  }

  // Loading state
  return shell(
    <div className="text-center flex flex-col items-center gap-[20px] py-[8px]">
      <div className="inline-flex items-center gap-[8px] px-[12px] py-[5px] rounded-full bg-boxFocused border border-[#FF5B1F]/20 text-[12px] font-[600] text-[#FF5B1F]">
        <span className="w-[6px] h-[6px] rounded-full bg-[#FF5B1F] animate-pulse" />
        <span>{providerDisplayName} Integration</span>
      </div>

      <div className="relative w-[76px] h-[76px] flex items-center justify-center">
        <div className="absolute inset-0 rounded-full border-[3px] border-[#FF5B1F]/15" />
        <div className="absolute inset-0 rounded-full border-[3px] border-[#FF5B1F] border-t-transparent animate-spin" />
        <div className="w-[50px] h-[50px] rounded-[14px] bg-boxFocused border border-newBorder flex items-center justify-center shadow-sm">
          {provider ? (
            <PlatformIcon identifier={provider} size={28} iconClassName="rounded-[7px]" />
          ) : (
            <div className="w-[20px] h-[20px] rounded-full bg-[#FF5B1F]/20" />
          )}
        </div>
      </div>

      <div className="flex flex-col gap-[8px]">
        <h1 className="text-[24px] font-[700] tracking-[-0.02em] text-btnText">
          {t('adding_channel', 'Adding Channel')}
        </h1>
        <p className="text-[14px] leading-[1.6] text-textItemBlur max-w-[340px]">
          {t('please_wait', 'Please wait while we connect your account...')}
        </p>
      </div>

      <div className="w-full pt-[8px] border-t border-newBorder flex items-center justify-center gap-[8px] text-[12.5px] text-textItemBlur">
        <span className="w-[7px] h-[7px] rounded-full bg-emerald-500 animate-pulse" />
        <span>{t('verifying_permissions', 'Verifying permissions securely with provider')}</span>
      </div>
    </div>
  );
};
