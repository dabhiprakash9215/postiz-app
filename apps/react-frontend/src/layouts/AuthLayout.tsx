import { Link, Outlet } from 'react-router-dom';
import { MantineWrapper } from '@gitroom/react/helpers/mantine.wrapper';
import { Toaster } from '@gitroom/react/toaster/toaster';
import { LogoTextComponent } from '@gitroom/frontend/components/ui/logo-text.component';
import { TestimonialComponent } from '@gitroom/frontend/components/auth/testimonial.component';
import { AttributionComponent } from '@gitroom/frontend/components/auth/attribution.component';
import ReturnUrlComponent from '@gitroom/frontend/app/(app)/auth/return.url.component';

export default function AuthLayout() {
  return (
    <MantineWrapper>
      <Toaster />
      <div className="bg-newBgColor flex flex-1 p-[16px] lg:p-[24px] gap-[24px] min-h-screen w-full text-btnText">
        <ReturnUrlComponent />
        <AttributionComponent />
        <div className="flex flex-col py-[36px] px-[24px] lg:px-[44px] flex-1 lg:w-[540px] lg:flex-none rounded-[24px] text-btnText bg-newBgColorInner border border-newBorder shadow-card">
          <div className="w-full max-w-[420px] mx-auto justify-between gap-[24px] h-full flex flex-col">
            <div className="my-auto flex flex-col gap-[24px]">
              <Link to="/home" className="w-fit">
                <LogoTextComponent />
              </Link>
              <div className="flex"><Outlet /></div>
            </div>
            <div className="pt-[16px] border-t border-newBorder flex flex-wrap items-center justify-center gap-x-[16px] gap-y-[6px] text-[12px] text-textItemBlur">
              <Link to="/home" className="hover:text-[#FF5B1F] transition-colors">
                Home
              </Link>
              <Link to="/privacy-policy" className="hover:text-[#FF5B1F] transition-colors">
                Privacy Policy
              </Link>
              <Link to="/terms" className="hover:text-[#FF5B1F] transition-colors">
                Terms of Service
              </Link>
              <Link to="/data-deletion" className="hover:text-[#FF5B1F] transition-colors">
                Data Deletion
              </Link>
            </div>
          </div>
        </div>
        <div className="flex-1 pt-[56px] px-[24px] hidden lg:flex flex-col items-center">
          <div className="inline-flex items-center gap-[8px] px-[14px] py-[6px] rounded-full bg-boxFocused border border-[#FF5B1F]/20 text-[12px] font-[600] text-[#FF5B1F] mb-[16px]">
            <span className="w-[6px] h-[6px] rounded-full bg-[#FF5B1F]" />
            Social Operations Command Center
          </div>
          <div className="text-center text-[34px] xl:text-[38px] leading-[1.2] font-[700] tracking-[-0.025em] text-btnText max-w-[660px]">
            Over <span className="text-[#FF5B1F]">20,000+</span> Entrepreneurs use
            <br />
            Socialite To Grow Their Social Presence
          </div>
          <TestimonialComponent />
        </div>
      </div>
    </MantineWrapper>
  );
}
