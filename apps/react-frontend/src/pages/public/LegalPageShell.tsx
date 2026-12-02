import { ReactNode } from 'react';
import { Link } from 'react-router-dom';

export interface LegalSection {
  id: string;
  title: string;
  body: ReactNode;
}

interface LegalPageShellProps {
  badge: string;
  title: string;
  subtitle: string;
  lastUpdated: string;
  sections: LegalSection[];
  highlights?: string[];
}

export function LegalPageShell({
  badge,
  title,
  subtitle,
  lastUpdated,
  sections,
  highlights = [],
}: LegalPageShellProps) {
  return (
    <div className="w-full">
      {/* Full-bleed editorial header band */}
      <section className="border-b border-newBorder bg-gradient-to-b from-[#FF5B1F]/[0.05] via-newBgColor to-newBgColor">
        <div className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] py-[44px] sm:py-[56px]">
          <div className="inline-flex items-center gap-[8px] px-[13px] py-[5px] rounded-full bg-[#FF5B1F]/10 border border-[#FF5B1F]/20 text-[12px] font-[600] text-[#FF5B1F] mb-[14px]">
            <span className="w-[6px] h-[6px] rounded-full bg-[#FF5B1F]" />
            {badge}
          </div>
          <h1 className="text-[34px] sm:text-[46px] leading-[1.12] font-[700] tracking-[-0.03em] text-btnText mb-[14px] max-w-[820px]">
            {title}
          </h1>
          <p className="text-[16px] leading-[1.65] text-textItemBlur max-w-[760px] mb-[22px]">
            {subtitle}
          </p>
          <div className="flex flex-wrap items-center gap-[10px] text-[12.5px] text-textItemBlur">
            <span className="px-[13px] py-[6px] rounded-full bg-newBgColorInner border border-newBorder font-[600] text-btnText">
              Last Updated: {lastUpdated}
            </span>
            {highlights.map((item) => (
              <span
                key={item}
                className="px-[13px] py-[6px] rounded-full bg-newBgColorInner border border-newBorder font-[500]"
              >
                {item}
              </span>
            ))}
          </div>
        </div>
      </section>

      {/* Main Content + Sticky Table of Contents */}
      <div className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] py-[40px] pb-[64px]">
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-[28px] items-start">
          <aside className="lg:col-span-4 lg:sticky lg:top-[94px] rounded-[20px] border border-newBorder bg-newBgColorInner p-[24px] shadow-sm">
            <div className="text-[12px] font-[700] uppercase tracking-[0.07em] text-textItemBlur mb-[12px]">
              Contents
            </div>
            <nav className="flex flex-col gap-[4px]">
              {sections.map((sec, index) => (
                <a
                  key={sec.id}
                  href={`#${sec.id}`}
                  className="text-[13.5px] text-textItemBlur hover:text-[#FF5B1F] py-[7px] px-[12px] rounded-[10px] hover:bg-newBgColor transition-colors font-[500]"
                >
                  {index + 1}. {sec.title}
                </a>
              ))}
            </nav>

            <div className="mt-[22px] pt-[18px] border-t border-newBorder flex flex-col gap-[10px]">
              <div className="text-[12px] font-[700] uppercase tracking-[0.06em] text-btnText">
                Legal &amp; Trust Center
              </div>
              <div className="flex flex-wrap gap-[8px]">
                <Link
                  to="/privacy-policy"
                  className="text-[12px] px-[11px] py-[6px] rounded-full border border-newBorder bg-newBgColor hover:border-[#FF5B1F]/40 text-textItemBlur hover:text-btnText font-[500]"
                >
                  Privacy Policy
                </Link>
                <Link
                  to="/terms"
                  className="text-[12px] px-[11px] py-[6px] rounded-full border border-newBorder bg-newBgColor hover:border-[#FF5B1F]/40 text-textItemBlur hover:text-btnText font-[500]"
                >
                  Terms
                </Link>
                <Link
                  to="/data-deletion"
                  className="text-[12px] px-[11px] py-[6px] rounded-full border border-newBorder bg-newBgColor hover:border-[#FF5B1F]/40 text-textItemBlur hover:text-btnText font-[500]"
                >
                  Data Deletion
                </Link>
              </div>
            </div>
          </aside>

          <div className="lg:col-span-8 flex flex-col gap-[18px]">
            {sections.map((sec, index) => (
              <section
                key={sec.id}
                id={sec.id}
                className="scroll-mt-[96px] rounded-[20px] border border-newBorder bg-newBgColorInner p-[24px] sm:p-[32px] shadow-sm"
              >
                <h2 className="text-[19px] sm:text-[22px] font-[700] text-btnText mb-[14px] flex items-center gap-[12px]">
                  <span className="inline-flex items-center justify-center w-[28px] h-[28px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[13px] font-[700] shrink-0">
                    {index + 1}
                  </span>
                  <span>{sec.title}</span>
                </h2>
                <div className="text-[14.5px] leading-[1.75] text-textItemBlur space-y-[12px]">
                  {sec.body}
                </div>
              </section>
            ))}
          </div>
        </div>
      </div>
    </div>
  );
}
