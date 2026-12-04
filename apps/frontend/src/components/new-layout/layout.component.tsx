import React, { lazy, Suspense, ReactNode, useCallback, useEffect } from 'react';
import { Link, useLocation, useSearchParams } from 'react-router-dom';
import { LogoTextComponent } from '@/components/ui/logo-text.component';
import { LogoutComponent } from '@/components/layout/logout.component';
import { jakartaSans } from '@/fonts/plus-jakarta-sans/plus.jakarta.sans.font';
const ModeComponent = lazy(() => import('@/components/layout/mode.component'));

import clsx from 'clsx';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useVariables } from '@gitroom/react/helpers/variable.context';
import useSWR from 'swr';
import { CheckPayment } from '@/components/layout/check.payment';
import { ToolTip } from '@/components/layout/top.tip';
import { ShowMediaBoxModal } from '@/components/media/media.component';
import { ShowLinkedinCompany } from '@/components/launches/helpers/linkedin.component';
import { MediaSettingsLayout } from '@/components/launches/helpers/media.settings.component';
import { Toaster } from '@gitroom/react/toaster/toaster';
import { ShowPostSelector } from '@/components/post-url-selector/post.url.selector';
import { NewSubscription } from '@/components/layout/new.subscription';
import { Support } from '@/components/layout/support';
import { ContinueProvider } from '@/components/layout/continue.provider';
import { ContextWrapper } from '@/components/layout/user.context';
import { AppCopilot } from '@/components/agents/app.copilot';
import { MantineWrapper } from '@gitroom/react/helpers/mantine.wrapper';
import { Impersonate } from '@/components/layout/impersonate';
import { AnnouncementBanner } from '@/components/layout/announcement.banner';
import { Title } from '@/components/layout/title';
import { TopMenu } from '@/components/layout/top.menu';
import { LanguageComponent } from '@/components/layout/language.component';
import { ChromeExtensionComponent } from '@/components/layout/chrome.extension.component';
import NotificationComponent from '@/components/notifications/notification.component';
import { OrganizationSelector } from '@/components/layout/organization.selector';
import { InvoicesComponent } from '@/components/layout/invoices.component';
import { StreakComponent } from '@/components/layout/streak.component';
import { PreConditionComponent } from '@/components/layout/pre-condition.component';
import { AttachToFeedbackIcon } from '@/components/new-layout/sentry.feedback.component';
import { FirstBillingComponent } from '@/components/billing/first.billing.component';
import { RazorpayBilling } from '@/components/billing/razorpay.billing';
import { TrialTracker } from '@/components/layout/gtm.component';
import { setSentryUser } from '@gitroom/react/sentry/initialize.sentry.client';
import { setUserTimezone } from '@/components/layout/set.timezone';
import { useAppDispatch, useAppSelector } from '../../state/hooks';
import { closeNavigation, openNavigation } from '../../state/dashboardUiSlice';

export const LayoutComponent = ({ children }: { children: ReactNode }) => {
  const fetch = useFetch();

  const { billingEnabled, isGeneral } = useVariables();

  // Feedback icon component attaches Sentry feedback to a top-bar icon when DSN is present
  const [searchParams] = useSearchParams();
  const { pathname } = useLocation();
  const dispatch = useAppDispatch();
  const menuOpen = useAppSelector((state) => state.dashboardUi.navigationOpen);
  useEffect(() => {
    dispatch(closeNavigation());
  }, [dispatch, pathname]);
  const load = useCallback(async (path: string) => {
    return await (await fetch(path)).json();
  }, []);
  const { data: user, mutate } = useSWR('/user/self', load, {
    // set before anything renders a date in the user's timezone
    onSuccess: (data) => setUserTimezone(data?.timezoneName),
    revalidateOnFocus: false,
    revalidateOnReconnect: false,
    revalidateIfStale: false,
    refreshWhenOffline: false,
    refreshWhenHidden: false,
    refreshInterval: (data) => data?.billingProvider === 'razorpay' && !data.requiresPayment ? 60000 : 0,
  });
  const refreshAccess = useCallback(() => { void mutate(); }, [mutate]);

  useEffect(() => {
    if (!user?.billingAccessUntil) return;
    const delay = Math.max(0, Date.parse(user.billingAccessUntil) - Date.now());
    if (delay > 2147483647) return;
    const timer = window.setTimeout(refreshAccess, delay + 1000);
    return () => window.clearTimeout(timer);
  }, [user?.billingAccessUntil, refreshAccess]);

  useEffect(() => {
    setSentryUser(
      user ? { id: user.id, email: user.email, orgId: user.orgId } : null
    );
  }, [user]);

  if (!user) return null;

  if (user.requiresPayment) {
    return (
      <ContextWrapper user={user}>
        <MantineWrapper>
          <main className="min-h-screen bg-newBgColor px-[20px] py-[28px] text-newTextColor">
            <div className="mx-auto flex max-w-[960px] flex-wrap items-center justify-between gap-[12px]">
              <LogoTextComponent />
              <div className="flex items-center gap-[12px]">
                <OrganizationSelector />
                <LogoutComponent variant="sidebar" />
              </div>
            </div>
            <div className="mt-[65px] flex justify-center">
              <RazorpayBilling key={user.orgId} onActivated={refreshAccess} />
            </div>
          </main>
        </MantineWrapper>
      </ContextWrapper>
    );
  }

  return (
    <ContextWrapper user={user}>
      <AppCopilot>
        <MantineWrapper>
          <ToolTip />
          <Toaster />
          <TrialTracker />
          <CheckPayment
            check={user.billingProvider === 'razorpay' ? '' : searchParams.get('check') || ''}
            mutate={mutate}
          >
            <ShowMediaBoxModal />
            <ShowLinkedinCompany />
            <MediaSettingsLayout />
            <ShowPostSelector />
            <PreConditionComponent />
            <NewSubscription />
            <ContinueProvider />
            <div
              className={clsx(
                'flex flex-col min-h-screen min-w-screen text-newTextColor',
                jakartaSans.className
              )}
            >
              <div>{user?.admin ? <Impersonate /> : <div />}</div>
              {user.tier === 'FREE' && isGeneral && billingEnabled ? (
                <FirstBillingComponent />
              ) : (
                <>
                  <AnnouncementBanner />
                  <div className="flex-1 flex">
                    <Support />
                    {menuOpen && (
                      <div
                        className="hidden mobile:block fixed inset-0 bg-newBackdrop opacity-50 backdrop-blur-[2px] z-[490]"
                        onClick={() => dispatch(closeNavigation())}
                      />
                    )}
                    <aside
                      className={clsx(
                        'flex flex-col bg-newBgColorInner border-e border-newBorder w-[244px] shrink-0 sticky top-0 h-screen mobile:fixed mobile:top-0 mobile:bottom-0 mobile:start-0 mobile:z-[491] mobile:w-[264px] mobile:shadow-menu',
                        !menuOpen && 'mobile:hidden'
                      )}
                    >
                      <div className="px-[18px] pt-[20px] pb-[16px] border-b border-newBorder/70 flex items-center justify-between gap-[8px]">
                        <Link
                          to="/launches"
                          onClick={() => dispatch(closeNavigation())}
                          className="flex items-center"
                        >
                          <LogoTextComponent />
                        </Link>
                        <span className="px-[10px] py-[3px] rounded-full bg-boxFocused text-[#FF5B1F] text-[11px] font-[700] tracking-[0.01em] shrink-0">
                          {user?.role === 'SUPERADMIN' || user?.role === 'ADMIN'
                            ? 'Admin'
                            : 'Workspace'}
                        </span>
                      </div>

                      <div
                        id="left-menu"
                        className="flex-1 flex flex-col px-[12px] py-[16px] overflow-y-auto"
                        onClick={() => dispatch(closeNavigation())}
                      >
                        <TopMenu />
                      </div>

                      <div className="px-[12px] pb-[16px] pt-[12px] border-t border-newBorder/70">
                        <div className="rounded-[16px] bg-newBgColor border border-newBorder p-[12px] flex flex-col gap-[10px]">
                          <div className="flex items-center gap-[10px] min-w-0">
                            <div className="w-[36px] h-[36px] rounded-full bg-[#FF5B1F] text-white text-[13px] font-[700] flex items-center justify-center shrink-0 shadow-[0_4px_12px_-3px_rgba(255,91,31,0.45)]">
                              {(user?.email || 'PZ')
                                .replace(/[^a-zA-Z0-9]/g, '')
                                .slice(0, 2)
                                .toUpperCase()}
                            </div>
                            <div className="min-w-0 flex-1">
                              <div className="text-[13px] font-[700] text-btnText truncate">
                                {user?.email || 'Workspace User'}
                              </div>
                              <div className="text-[11px] font-[500] text-textItemBlur truncate">
                                {user?.role === 'SUPERADMIN'
                                  ? 'Super Admin'
                                  : user?.role === 'ADMIN'
                                  ? 'Workspace Admin'
                                  : 'Team Member'}
                              </div>
                            </div>
                          </div>
                          <LogoutComponent variant="sidebar" />
                        </div>
                      </div>
                    </aside>

                    <div className="flex-1 min-w-0 flex flex-col blurMe">
                      {/* relative: the notifications popup spans this bar on phones */}
                      <header className="relative flex items-center justify-between gap-[16px] px-[28px] pt-[20px] pb-[14px] mobile:px-[14px] mobile:py-[12px]">
                        <div className="flex items-center gap-[12px] flex-1 min-w-0">
                          <button
                            className="hidden mobile:flex items-center justify-center w-[38px] h-[38px] rounded-full bg-newBgColorInner border border-newBorder text-textItemBlur hover:text-btnText hover:border-[#FF5B1F]/40 shadow-sm shrink-0"
                            onClick={() => dispatch(openNavigation())}
                            aria-label="Open menu"
                          >
                            <svg
                              xmlns="http://www.w3.org/2000/svg"
                              width="18"
                              height="18"
                              viewBox="0 0 24 24"
                              fill="none"
                            >
                              <path
                                d="M3 6H21M3 12H21M3 18H21"
                                stroke="currentColor"
                                strokeWidth="1.8"
                                strokeLinecap="round"
                              />
                            </svg>
                          </button>
                          <Title />
                        </div>
                        <div className="flex items-center gap-[10px] mobile:gap-[8px] text-textItemBlur shrink-0">
                          <StreakComponent />
                          <OrganizationSelector />
                          <InvoicesComponent />
                          <Suspense fallback={null}>
                            <ModeComponent />
                          </Suspense>
                          <LanguageComponent />
                          <div className="contents mobile:hidden">
                            <ChromeExtensionComponent />
                          </div>
                          <div className="contents mobile:hidden">
                            <AttachToFeedbackIcon />
                          </div>
                          <NotificationComponent />
                        </div>
                      </header>
                      <main className="flex flex-1 min-w-0 px-[28px] pb-[24px] mobile:px-[12px] mobile:pb-[16px] mobile:flex-col">
                        {children}
                      </main>
                    </div>
                  </div>
                </>
              )}
            </div>
          </CheckPayment>
        </MantineWrapper>
      </AppCopilot>
    </ContextWrapper>
  );
};
