import { Link, Outlet, useLocation } from 'react-router-dom';
import { LogoTextComponent } from '@gitroom/frontend/components/ui/logo-text.component';

interface PublicLayoutProps {
  isAuthenticated?: boolean;
}

const NAV_LINKS = [
  { label: 'Home', to: '/home' },
  { label: 'Privacy Policy', to: '/privacy-policy' },
  { label: 'Terms of Service', to: '/terms' },
  { label: 'Data Deletion', to: '/data-deletion' },
];

export default function PublicLayout({ isAuthenticated = false }: PublicLayoutProps) {
  const { pathname } = useLocation();
  const currentYear = new Date().getFullYear();

  const isLinkActive = (to: string) => {
    if (to === '/home') return pathname === '/' || pathname === '/home' || pathname === '/about';
    if (to === '/privacy-policy') return pathname === '/privacy-policy' || pathname === '/privacy';
    if (to === '/terms') return pathname === '/terms' || pathname === '/terms-of-service';
    return pathname === to;
  };

  return (
    <div className="min-h-screen flex flex-col bg-newBgColor text-btnText selection:bg-[#FF5B1F]/20 selection:text-btnText">
      {/* Full-bleed sticky navigation bar */}
      <header className="sticky top-0 z-50 border-b border-newBorder/80 bg-newBgColor/85 backdrop-blur-xl">
        <div className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] h-[74px] flex items-center justify-between gap-[16px]">
          <Link to="/home" className="flex items-center gap-[10px] hover:opacity-90 transition-opacity shrink-0">
            <LogoTextComponent />
          </Link>

          <nav className="hidden md:flex items-center gap-[4px] bg-newBgColorInner/90 border border-newBorder rounded-full p-[4px] shadow-sm">
            {NAV_LINKS.map((item) => {
              const active = isLinkActive(item.to);
              return (
                <Link
                  key={item.to}
                  to={item.to}
                  className={`px-[15px] py-[7px] rounded-full text-[13.5px] font-[500] transition-all ${
                    active
                      ? 'bg-[#FF5B1F] text-white font-[600] shadow-sm'
                      : 'text-textItemBlur hover:text-btnText'
                  }`}
                >
                  {item.label}
                </Link>
              );
            })}
          </nav>

          <div className="flex items-center gap-[10px] shrink-0">
            {isAuthenticated ? (
              <Link
                to="/launches"
                className="inline-flex items-center justify-center px-[20px] h-[42px] rounded-full bg-[#FF5B1F] hover:bg-[#e74f17] text-white text-[13.5px] font-[600] shadow-sm transition-all"
              >
                Open Dashboard &rarr;
              </Link>
            ) : (
              <>
                <Link
                  to="/auth/login"
                  className="inline-flex items-center justify-center px-[18px] h-[40px] rounded-full border border-newBorder bg-newBgColorInner hover:border-[#FF5B1F]/50 text-btnText text-[13.5px] font-[600] transition-all"
                >
                  Sign In
                </Link>
                <Link
                  to="/auth/register"
                  className="inline-flex items-center justify-center px-[20px] h-[40px] rounded-full bg-[#FF5B1F] hover:bg-[#e74f17] text-white text-[13.5px] font-[600] shadow-sm transition-all"
                >
                  Get Started
                </Link>
              </>
            )}
          </div>
        </div>

        {/* Mobile navigation strip */}
        <div className="flex md:hidden items-center gap-[8px] overflow-x-auto px-[20px] pb-[10px]">
          {NAV_LINKS.map((item) => {
            const active = isLinkActive(item.to);
            return (
              <Link
                key={item.to}
                to={item.to}
                className={`whitespace-nowrap px-[13px] py-[6px] rounded-full text-[12.5px] font-[500] border transition-colors ${
                  active
                    ? 'border-[#FF5B1F] bg-[#FF5B1F] text-white font-[600]'
                    : 'border-newBorder bg-newBgColorInner text-textItemBlur'
                }`}
              >
                {item.label}
              </Link>
            );
          })}
        </div>
      </header>

      {/* Main page content */}
      <main className="flex-1 w-full">
        <Outlet />
      </main>

      {/* Full-bleed website footer */}
      <footer className="border-t border-newBorder bg-newBgColorInner">
        <div className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] py-[48px]">
          <div className="grid grid-cols-1 md:grid-cols-12 gap-[36px]">
            <div className="md:col-span-5 flex flex-col gap-[14px]">
              <Link to="/home" className="w-fit">
                <LogoTextComponent />
              </Link>
              <p className="text-[14px] leading-[1.65] text-textItemBlur max-w-[420px]">
                Socialite is a modern social media scheduling, publishing, and analytics platform
                helping creators, teams, and agencies manage Facebook Pages and connected social
                channels with full OAuth security and permission transparency.
              </p>
              <div className="inline-flex items-center gap-[8px] w-fit px-[12px] py-[6px] rounded-full bg-newBgColor border border-newBorder text-[12px] font-[500] text-textItemBlur">
                <span className="w-[7px] h-[7px] rounded-full bg-emerald-500" />
                Official OAuth 2.0 &amp; Meta Graph API Ready
              </div>
            </div>

            <div className="md:col-span-2 flex flex-col gap-[10px]">
              <div className="text-[12px] font-[700] uppercase tracking-[0.07em] text-btnText mb-[2px]">
                Product
              </div>
              <Link to="/home" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                Homepage
              </Link>
              <Link to="/auth/login" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                Sign In
              </Link>
              <Link to="/auth/register" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                Create Account
              </Link>
              {isAuthenticated && (
                <Link to="/launches" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                  Publishing Calendar
                </Link>
              )}
            </div>

            <div className="md:col-span-2 flex flex-col gap-[10px]">
              <div className="text-[12px] font-[700] uppercase tracking-[0.07em] text-btnText mb-[2px]">
                Channels
              </div>
              <span className="text-[13.5px] text-textItemBlur">Facebook Pages</span>
              <span className="text-[13.5px] text-textItemBlur">Instagram</span>
              <span className="text-[13.5px] text-textItemBlur">LinkedIn &amp; X</span>
              <span className="text-[13.5px] text-textItemBlur">YouTube &amp; TikTok</span>
            </div>

            <div className="md:col-span-3 flex flex-col gap-[10px]">
              <div className="text-[12px] font-[700] uppercase tracking-[0.07em] text-btnText mb-[2px]">
                Trust &amp; Legal Compliance
              </div>
              <Link to="/privacy-policy" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                Privacy Policy
              </Link>
              <Link to="/terms" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                Terms of Service
              </Link>
              <Link to="/data-deletion" className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] transition-colors">
                User Data Deletion
              </Link>
            </div>
          </div>

          <div className="mt-[36px] pt-[22px] border-t border-newBorder flex flex-col sm:flex-row items-start sm:items-center justify-between gap-[12px] text-[12.5px] text-textItemBlur">
            <div>&copy; {currentYear} Socialite Social Publishing Platform. All rights reserved.</div>
            <div className="flex flex-wrap items-center gap-[18px]">
              <Link to="/privacy-policy" className="hover:text-btnText transition-colors">
                Privacy Policy
              </Link>
              <Link to="/terms" className="hover:text-btnText transition-colors">
                Terms of Service
              </Link>
              <Link to="/data-deletion" className="hover:text-btnText transition-colors">
                Data Deletion
              </Link>
            </div>
          </div>
        </div>
      </footer>
    </div>
  );
}
