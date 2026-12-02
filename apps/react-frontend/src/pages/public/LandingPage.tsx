import { useState } from 'react';
import { Link } from 'react-router-dom';

interface LandingPageProps {
  isAuthenticated?: boolean;
}

type PreviewTab = 'calendar' | 'composer' | 'insights';

const CHANNELS = [
  { name: 'Facebook Pages', badge: 'Meta Verified Flow', color: '#1877F2', short: 'f' },
  { name: 'Instagram', badge: 'Business & Reels', color: '#E4405F', short: 'IG' },
  { name: 'LinkedIn', badge: 'Company & Profiles', color: '#0A66C2', short: 'in' },
  { name: 'X / Twitter', badge: 'Threads & Media', color: '#141417', short: 'X' },
  { name: 'YouTube', badge: 'Shorts & Video', color: '#FF0000', short: 'YT' },
  { name: 'TikTok', badge: 'Direct Publish', color: '#111111', short: 'TT' },
  { name: 'Threads', badge: 'Text & Links', color: '#27272A', short: '@' },
  { name: 'Bluesky', badge: 'AT Protocol', color: '#0285FF', short: 'BS' },
];

const META_PERMISSIONS = [
  {
    scope: 'pages_show_list',
    screen: 'Channel Selection Modal',
    purpose:
      'Displays the list of Facebook Pages you manage so you can intentionally select one or multiple Pages to connect.',
  },
  {
    scope: 'pages_manage_posts',
    screen: 'Calendar & Post Now Composer',
    purpose:
      'Publishes user-created text updates, images, and scheduled posts exclusively when triggered by you.',
  },
  {
    scope: 'pages_read_engagement',
    screen: 'Analytics & Insights Tab',
    purpose:
      'Reads Page impressions, post engagement, and follower metrics to render your workspace Analytics charts.',
  },
  {
    scope: 'business_management',
    screen: 'Business Portfolio Discovery',
    purpose:
      'Detects Facebook Pages organized under your Meta Business Portfolio during multi-page channel onboarding.',
  },
];

const FAQS = [
  {
    q: 'How does Socialite connect to my Facebook Pages securely?',
    a: 'Socialite uses official Meta OAuth 2.0 login. You authenticate directly on facebook.com, choose which Pages to authorize, and our backend stores scoped Page access tokens encrypted at rest without ever seeing your Facebook password.',
  },
  {
    q: 'Can I connect multiple Facebook Pages at the same time?',
    a: 'Yes. After completing Facebook OAuth, our multi-page picker displays all eligible personal and Business-managed Pages where you have publishing access so you can select and connect multiple Pages in one step.',
  },
  {
    q: 'What is the difference between Schedule and Post Now?',
    a: 'Clicking Post Now publishes your post immediately through our publishing pipeline and returns a direct live post link, while Schedule places your post on the calendar queue for automated publishing at your selected date and time.',
  },
  {
    q: 'How can a user disconnect a Page or delete all stored data?',
    a: 'Users can disconnect any channel inside the workspace, delete their entire account from Settings, revoke access inside Facebook Business Integrations, or trigger Meta’s automated signed-request deletion callback.',
  },
];

export default function LandingPage({ isAuthenticated = false }: LandingPageProps) {
  const [activeTab, setActiveTab] = useState<PreviewTab>('calendar');
  const [openFaq, setOpenFaq] = useState<number | null>(0);

  return (
    <div className="w-full overflow-x-clip">
      {/* 1. FULL-BLEED SPLIT HERO SECTION */}
      <section className="relative border-b border-newBorder bg-gradient-to-b from-[#FF5B1F]/[0.06] via-newBgColor to-newBgColor">
        {/* Subtle decorative grid backdrop */}
        <div
          aria-hidden="true"
          className="pointer-events-none absolute inset-0 opacity-[0.35]"
          style={{
            backgroundImage:
              'radial-gradient(circle at 1px 1px, rgba(20,20,23,0.09) 1px, transparent 0)',
            backgroundSize: '28px 28px',
          }}
        />

        <div className="relative max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] pt-[44px] pb-[56px] sm:pt-[64px] sm:pb-[76px]">
          <div className="grid grid-cols-1 lg:grid-cols-12 gap-[40px] lg:gap-[44px] items-center">
            {/* Left Copy Column */}
            <div className="lg:col-span-6 flex flex-col items-start">
              <div className="inline-flex items-center gap-[8px] px-[14px] py-[6px] rounded-full bg-newBgColorInner border border-[#FF5B1F]/25 shadow-sm text-[12.5px] font-[600] text-[#FF5B1F] mb-[20px]">
                <span className="w-[7px] h-[7px] rounded-full bg-[#FF5B1F] animate-pulse" />
                Social Media Operations &amp; Meta Graph Publishing
              </div>

              <h1 className="text-[38px] sm:text-[50px] xl:text-[56px] leading-[1.08] font-[800] tracking-[-0.035em] text-btnText mb-[20px]">
                Publish smarter across every{' '}
                <span className="text-[#FF5B1F]">social channel</span>
              </h1>

              <p className="text-[16.5px] sm:text-[18px] leading-[1.65] text-textItemBlur max-w-[540px] mb-[28px]">
                Connect your Facebook Pages and brand channels with official OAuth 2.0, plan posts
                on a live visual calendar, publish instantly with <strong>Post Now</strong>, and
                measure engagement—all from one secure workspace.
              </p>

              <div className="flex flex-wrap items-center gap-[12px] mb-[32px]">
                {isAuthenticated ? (
                  <Link
                    to="/launches"
                    className="inline-flex items-center justify-center px-[26px] h-[48px] rounded-full bg-[#FF5B1F] hover:bg-[#e74f17] text-white text-[15px] font-[600] shadow-md shadow-[#FF5B1F]/20 transition-all"
                  >
                    Open Publishing Calendar &rarr;
                  </Link>
                ) : (
                  <>
                    <Link
                      to="/auth/register"
                      className="inline-flex items-center justify-center px-[26px] h-[48px] rounded-full bg-[#FF5B1F] hover:bg-[#e74f17] text-white text-[15px] font-[600] shadow-md shadow-[#FF5B1F]/20 transition-all"
                    >
                      Get Started Free &rarr;
                    </Link>
                    <Link
                      to="/auth/login"
                      className="inline-flex items-center justify-center px-[24px] h-[48px] rounded-full border border-newBorder bg-newBgColorInner hover:border-[#FF5B1F]/40 text-btnText text-[15px] font-[600] shadow-sm transition-all"
                    >
                      Sign In
                    </Link>
                  </>
                )}
                <a
                  href="#meta-permissions"
                  className="inline-flex items-center justify-center px-[14px] h-[48px] text-textItemBlur hover:text-[#FF5B1F] text-[14px] font-[600] transition-colors"
                >
                  API Transparency &darr;
                </a>
              </div>

              {/* Trust / Capability Stats */}
              <div className="w-full pt-[22px] border-t border-newBorder grid grid-cols-3 gap-[16px]">
                <div>
                  <div className="text-[20px] sm:text-[22px] font-[800] text-btnText">OAuth 2.0</div>
                  <div className="text-[12.5px] text-textItemBlur mt-[2px]">Official Meta login</div>
                </div>
                <div>
                  <div className="text-[20px] sm:text-[22px] font-[800] text-btnText">Multi-Page</div>
                  <div className="text-[12.5px] text-textItemBlur mt-[2px]">Business &amp; Page sync</div>
                </div>
                <div>
                  <div className="text-[20px] sm:text-[22px] font-[800] text-btnText">Instant</div>
                  <div className="text-[12.5px] text-textItemBlur mt-[2px]">Post Now &amp; Queue</div>
                </div>
              </div>
            </div>

            {/* Right Interactive Product Showcase Column */}
            <div className="lg:col-span-6">
              <div className="relative rounded-[24px] border border-newBorder bg-newBgColorInner shadow-xl overflow-hidden">
                {/* Browser-style workspace top bar */}
                <div className="px-[18px] py-[13px] border-b border-newBorder bg-newBgColor/80 flex items-center justify-between gap-[12px]">
                  <div className="flex items-center gap-[8px]">
                    <span className="w-[10px] h-[10px] rounded-full bg-[#FF5F56]" />
                    <span className="w-[10px] h-[10px] rounded-full bg-[#FFBD2E]" />
                    <span className="w-[10px] h-[10px] rounded-full bg-[#27C93F]" />
                    <span className="ml-[8px] text-[12px] font-[600] text-textItemBlur">
                      Socialite Workspace &middot; Live Preview
                    </span>
                  </div>

                  {/* Interactive switcher */}
                  <div className="flex items-center gap-[4px] bg-newBgColorInner border border-newBorder rounded-full p-[3px]">
                    {(
                      [
                        ['calendar', 'Calendar'],
                        ['composer', 'Composer'],
                        ['insights', 'Insights'],
                      ] as const
                    ).map(([key, label]) => (
                      <button
                        key={key}
                        type="button"
                        onClick={() => setActiveTab(key)}
                        className={`px-[10px] py-[4px] rounded-full text-[11.5px] font-[600] transition-colors ${
                          activeTab === key
                            ? 'bg-[#FF5B1F] text-white'
                            : 'text-textItemBlur hover:text-btnText'
                        }`}
                      >
                        {label}
                      </button>
                    ))}
                  </div>
                </div>

                {/* Mockup Body */}
                <div className="p-[20px] sm:p-[24px]">
                  {activeTab === 'calendar' && (
                    <div className="flex flex-col gap-[16px]">
                      <div className="flex items-center justify-between">
                        <div>
                          <div className="text-[14px] font-[700] text-btnText">
                            Weekly Publishing Queue
                          </div>
                          <div className="text-[12px] text-textItemBlur">
                            Synced across 3 connected Facebook Pages
                          </div>
                        </div>
                        <span className="px-[10px] py-[4px] rounded-full bg-emerald-500/10 text-emerald-700 text-[11.5px] font-[600]">
                          ● Scheduler Active
                        </span>
                      </div>

                      <div className="grid grid-cols-3 gap-[10px]">
                        {[
                          {
                            day: 'Today · 14:30',
                            page: 'Brand Studio',
                            text: 'Product showcase & live campaign update...',
                            status: 'Published',
                            badge: 'bg-emerald-500/10 text-emerald-700',
                          },
                          {
                            day: 'Tomorrow · 10:00',
                            page: 'Events Hub',
                            text: 'Weekend booking highlights & gallery carousel...',
                            status: 'Scheduled',
                            badge: 'bg-[#FF5B1F]/10 text-[#FF5B1F]',
                          },
                          {
                            day: 'Fri · 18:00',
                            page: 'Community Page',
                            text: 'Customer spotlight video & recap link...',
                            status: 'Draft Ready',
                            badge: 'bg-newBgColor text-textItemBlur',
                          },
                        ].map((card) => (
                          <div
                            key={card.day}
                            className="rounded-[14px] border border-newBorder bg-newBgColor p-[12px] flex flex-col gap-[8px]"
                          >
                            <div className="text-[11px] font-[700] text-[#FF5B1F]">{card.day}</div>
                            <div className="flex items-center gap-[6px]">
                              <span className="w-[18px] h-[18px] rounded-full bg-[#1877F2] text-white text-[10px] font-[700] inline-flex items-center justify-center">
                                f
                              </span>
                              <span className="text-[11.5px] font-[600] text-btnText truncate">
                                {card.page}
                              </span>
                            </div>
                            <p className="text-[11.5px] leading-[1.45] text-textItemBlur line-clamp-2">
                              {card.text}
                            </p>
                            <span className={`w-fit px-[8px] py-[2px] rounded-full text-[10.5px] font-[600] ${card.badge}`}>
                              {card.status}
                            </span>
                          </div>
                        ))}
                      </div>

                      <div className="rounded-[14px] border border-newBorder bg-newBgColor px-[14px] py-[11px] flex items-center justify-between gap-[10px]">
                        <div className="text-[12.5px] text-textItemBlur">
                          <strong className="text-btnText">Automated Cron Worker:</strong> checks queue every 60s
                        </div>
                        <span className="text-[11.5px] font-[600] text-[#FF5B1F]">
                          Ready &check;
                        </span>
                      </div>
                    </div>
                  )}

                  {activeTab === 'composer' && (
                    <div className="flex flex-col gap-[14px]">
                      <div className="flex items-center justify-between">
                        <div className="flex items-center gap-[8px]">
                          <span className="w-[28px] h-[28px] rounded-full bg-[#1877F2] text-white text-[13px] font-[700] inline-flex items-center justify-center">
                            f
                          </span>
                          <div>
                            <div className="text-[13px] font-[700] text-btnText">
                              Create Post &amp; Live Preview
                            </div>
                            <div className="text-[11.5px] text-textItemBlur">
                              Posting to selected Facebook Page
                            </div>
                          </div>
                        </div>
                        <span className="px-[10px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[11px] font-[600]">
                          pages_manage_posts
                        </span>
                      </div>

                      <div className="rounded-[16px] border border-newBorder bg-newBgColor p-[16px] space-y-[10px]">
                        <div className="text-[13px] text-btnText leading-[1.55]">
                          Excited to announce our new seasonal collection! Visit our Page to explore
                          full highlights and behind-the-scenes photos.
                        </div>
                        <div className="h-[88px] rounded-[12px] bg-gradient-to-r from-[#FF5B1F]/15 via-[#FF5B1F]/5 to-[#1877F2]/10 border border-newBorder flex items-center justify-between px-[16px]">
                          <div>
                            <div className="text-[12px] font-[700] text-btnText">
                              Attached Media Asset
                            </div>
                            <div className="text-[11px] text-textItemBlur">
                              campaign-cover.jpg &middot; 1200&times;630 &middot; Staged securely
                            </div>
                          </div>
                          <span className="px-[10px] py-[4px] rounded-full bg-newBgColorInner border border-newBorder text-[11px] font-[600] text-btnText">
                            Image Ready
                          </span>
                        </div>
                      </div>

                      <div className="flex items-center justify-end gap-[8px]">
                        <span className="px-[13px] py-[7px] rounded-full border border-newBorder text-[12px] font-[600] text-textItemBlur">
                          Save Draft
                        </span>
                        <span className="px-[14px] py-[7px] rounded-full bg-btnText text-white text-[12px] font-[600]">
                          Schedule Later
                        </span>
                        <span className="px-[15px] py-[7px] rounded-full bg-[#FF5B1F] text-white text-[12px] font-[600]">
                          Post Now
                        </span>
                      </div>
                    </div>
                  )}

                  {activeTab === 'insights' && (
                    <div className="flex flex-col gap-[14px]">
                      <div className="flex items-center justify-between">
                        <div>
                          <div className="text-[13.5px] font-[700] text-btnText">
                            Page Engagement &amp; Reach
                          </div>
                          <div className="text-[11.5px] text-textItemBlur">
                            Powered by pages_read_engagement
                          </div>
                        </div>
                        <span className="px-[10px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[11px] font-[600]">
                          Last 7 Days
                        </span>
                      </div>

                      <div className="grid grid-cols-3 gap-[10px]">
                        <div className="rounded-[12px] border border-newBorder bg-newBgColor p-[12px]">
                          <div className="text-[11px] text-textItemBlur">Post Reach</div>
                          <div className="text-[20px] font-[800] text-btnText mt-[2px]">14.8K</div>
                          <div className="text-[11px] text-emerald-600 font-[600]">+18.4%</div>
                        </div>
                        <div className="rounded-[12px] border border-newBorder bg-newBgColor p-[12px]">
                          <div className="text-[11px] text-textItemBlur">Engagements</div>
                          <div className="text-[20px] font-[800] text-btnText mt-[2px]">1,940</div>
                          <div className="text-[11px] text-emerald-600 font-[600]">+11.2%</div>
                        </div>
                        <div className="rounded-[12px] border border-newBorder bg-newBgColor p-[12px]">
                          <div className="text-[11px] text-textItemBlur">Published</div>
                          <div className="text-[20px] font-[800] text-btnText mt-[2px]">28</div>
                          <div className="text-[11px] text-[#FF5B1F] font-[600]">100% On Time</div>
                        </div>
                      </div>

                      <div className="rounded-[14px] border border-newBorder bg-newBgColor p-[14px] flex items-end gap-[8px] h-[94px]">
                        {[36, 54, 48, 72, 65, 88, 96].map((h, i) => (
                          <div key={i} className="flex-1 flex flex-col items-center gap-[4px] h-full justify-end">
                            <div
                              className="w-full rounded-t-[6px] bg-gradient-to-t from-[#FF5B1F] to-[#ff8458]"
                              style={{ height: `${h}%` }}
                            />
                          </div>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>

      {/* 2. SUPPORTED PLATFORMS STRIP */}
      <section className="border-b border-newBorder bg-newBgColorInner">
        <div className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] py-[28px]">
          <div className="flex flex-col md:flex-row md:items-center justify-between gap-[16px]">
            <div className="text-[13px] font-[700] uppercase tracking-[0.06em] text-textItemBlur shrink-0">
              Supported Integrations
            </div>
            <div className="flex flex-wrap items-center gap-[10px]">
              {CHANNELS.map((ch) => (
                <div
                  key={ch.name}
                  className="inline-flex items-center gap-[8px] px-[12px] py-[7px] rounded-full border border-newBorder bg-newBgColor text-[13px] font-[600] text-btnText"
                >
                  <span
                    className="w-[20px] h-[20px] rounded-full text-white text-[10px] font-[700] inline-flex items-center justify-center shrink-0"
                    style={{ backgroundColor: ch.color }}
                  >
                    {ch.short}
                  </span>
                  <span>{ch.name}</span>
                </div>
              ))}
            </div>
          </div>
        </div>
      </section>

      {/* 3. BENTO FEATURE ARCHITECTURE SECTION */}
      <section className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] py-[64px]">
        <div className="max-w-[680px] mb-[36px]">
          <div className="text-[12px] font-[700] uppercase tracking-[0.08em] text-[#FF5B1F] mb-[8px]">
            Workflow Architecture
          </div>
          <h2 className="text-[28px] sm:text-[36px] leading-[1.15] font-[800] tracking-[-0.025em] text-btnText">
            Everything needed to run social publishing cleanly
          </h2>
          <p className="text-[15.5px] text-textItemBlur mt-[10px] leading-[1.6]">
            Designed for clarity, explicit user permission control, and reliable automated delivery.
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-12 gap-[20px]">
          {/* Large Bento Card 1 */}
          <div className="md:col-span-7 rounded-[24px] border border-newBorder bg-newBgColorInner p-[28px] shadow-sm flex flex-col justify-between gap-[20px]">
            <div>
              <span className="inline-block px-[11px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[12px] font-[600] mb-[12px]">
                Multi-Page Onboarding
              </span>
              <h3 className="text-[22px] font-[700] text-btnText mb-[8px]">
                Connect personal &amp; Business Manager Facebook Pages in one flow
              </h3>
              <p className="text-[14.5px] leading-[1.65] text-textItemBlur">
                After logging in through Meta OAuth, Socialite discovers eligible Pages across both
                your direct accounts and Meta Business Portfolios—letting you check and connect one
                or multiple Pages cleanly.
              </p>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-[10px] pt-[8px]">
              {['Page Alpha ✓', 'Events Studio ✓', 'Agency Client ✓'].map((item) => (
                <div
                  key={item}
                  className="rounded-[12px] border border-[#FF5B1F]/25 bg-[#FF5B1F]/[0.05] px-[14px] py-[10px] text-[13px] font-[600] text-btnText flex items-center justify-between"
                >
                  <span>{item.replace(' ✓', '')}</span>
                  <span className="text-[#FF5B1F]">&check;</span>
                </div>
              ))}
            </div>
          </div>

          {/* Bento Card 2 */}
          <div className="md:col-span-5 rounded-[24px] border border-newBorder bg-newBgColorInner p-[28px] shadow-sm flex flex-col justify-between gap-[18px]">
            <div>
              <span className="inline-block px-[11px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[12px] font-[600] mb-[12px]">
                Flexible Delivery
              </span>
              <h3 className="text-[22px] font-[700] text-btnText mb-[8px]">
                Schedule ahead or click Post Now
              </h3>
              <p className="text-[14.5px] leading-[1.65] text-textItemBlur">
                Queue launches weeks in advance on a Day/Week/Month calendar, save drafts for review,
                or publish immediately in one click.
              </p>
            </div>
            <div className="rounded-[14px] border border-newBorder bg-newBgColor p-[14px] flex items-center justify-between">
              <span className="text-[13px] font-[600] text-btnText">Ready to publish?</span>
              <span className="px-[14px] py-[6px] rounded-full bg-[#FF5B1F] text-white text-[12px] font-[600]">
                Post Now
              </span>
            </div>
          </div>

          {/* Bento Card 3 */}
          <div className="md:col-span-4 rounded-[24px] border border-newBorder bg-newBgColorInner p-[26px] shadow-sm">
            <span className="inline-block px-[11px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[12px] font-[600] mb-[12px]">
              Media Library
            </span>
            <h3 className="text-[19px] font-[700] text-btnText mb-[8px]">
              Unified Asset Staging
            </h3>
            <p className="text-[14px] leading-[1.6] text-textItemBlur">
              Upload, organize, and reuse approved images and videos across channels with live
              per-platform preview cards.
            </p>
          </div>

          {/* Bento Card 4 */}
          <div className="md:col-span-4 rounded-[24px] border border-newBorder bg-newBgColorInner p-[26px] shadow-sm">
            <span className="inline-block px-[11px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[12px] font-[600] mb-[12px]">
              Analytics
            </span>
            <h3 className="text-[19px] font-[700] text-btnText mb-[8px]">
              Channel Performance Tracking
            </h3>
            <p className="text-[14px] leading-[1.6] text-textItemBlur">
              Review reach, engagement, and publishing status across connected Pages inside one
              dashboard.
            </p>
          </div>

          {/* Bento Card 5 */}
          <div className="md:col-span-4 rounded-[24px] border border-newBorder bg-newBgColorInner p-[26px] shadow-sm">
            <span className="inline-block px-[11px] py-[4px] rounded-full bg-[#FF5B1F]/10 text-[#FF5B1F] text-[12px] font-[600] mb-[12px]">
              Data Ownership
            </span>
            <h3 className="text-[19px] font-[700] text-btnText mb-[8px]">
              Full Disconnect &amp; Deletion
            </h3>
            <p className="text-[14px] leading-[1.6] text-textItemBlur">
              Revoke any channel token instantly or follow self-serve deletion directly from
              Settings or Facebook.
            </p>
          </div>
        </div>
      </section>

      {/* 4. DARK CONTRAST BAND: META GRAPH API & SECURITY TRANSPARENCY */}
      <section id="meta-permissions" className="bg-[#141417] text-[#f8f5f2] py-[68px]">
        <div className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px]">
          <div className="flex flex-col lg:flex-row lg:items-end justify-between gap-[20px] mb-[36px]">
            <div>
              <div className="inline-flex items-center gap-[8px] px-[12px] py-[5px] rounded-full bg-[#FF5B1F]/15 border border-[#FF5B1F]/30 text-[12px] font-[600] text-[#ff8458] mb-[12px]">
                Meta App Review &amp; User Trust
              </div>
              <h2 className="text-[28px] sm:text-[36px] leading-[1.15] font-[800] tracking-[-0.025em]">
                Transparent Facebook &amp; Meta API permissions
              </h2>
              <p className="text-[15px] text-[#b4aea8] mt-[10px] max-w-[680px] leading-[1.65]">
                Every permission requested during OAuth maps directly to a visible feature inside
                Socialite. We never access private messages or sell platform data.
              </p>
            </div>
            <div className="flex flex-wrap gap-[10px] shrink-0">
              <Link
                to="/privacy-policy"
                className="px-[18px] py-[10px] rounded-full bg-white/10 hover:bg-white/15 border border-white/15 text-[13px] font-[600] text-white transition-colors"
              >
                Privacy Policy
              </Link>
              <Link
                to="/data-deletion"
                className="px-[18px] py-[10px] rounded-full bg-[#FF5B1F] hover:bg-[#e74f17] text-[13px] font-[600] text-white transition-colors"
              >
                Data Deletion Guide
              </Link>
            </div>
          </div>

          <div className="grid grid-cols-1 md:grid-cols-2 gap-[16px]">
            {META_PERMISSIONS.map((perm) => (
              <div
                key={perm.scope}
                className="rounded-[20px] border border-white/10 bg-[#1c1b1e] p-[22px] flex flex-col gap-[8px]"
              >
                <div className="flex flex-wrap items-center justify-between gap-[8px]">
                  <code className="px-[10px] py-[4px] rounded-[8px] bg-[#FF5B1F]/15 border border-[#FF5B1F]/30 text-[#ff8c61] text-[13px] font-[600]">
                    {perm.scope}
                  </code>
                  <span className="text-[12px] font-[500] text-[#9b948e]">{perm.screen}</span>
                </div>
                <p className="text-[14px] leading-[1.6] text-[#d4cfc9] mt-[4px]">{perm.purpose}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      {/* 5. INTERACTIVE FAQ SECTION */}
      <section className="max-w-[960px] mx-auto px-[20px] sm:px-[32px] py-[64px]">
        <div className="text-center mb-[34px]">
          <div className="text-[12px] font-[700] uppercase tracking-[0.08em] text-[#FF5B1F] mb-[8px]">
            Frequently Asked Questions
          </div>
          <h2 className="text-[28px] sm:text-[34px] font-[800] tracking-[-0.02em] text-btnText">
            Clear answers for teams &amp; platform reviewers
          </h2>
        </div>

        <div className="flex flex-col gap-[12px]">
          {FAQS.map((item, idx) => {
            const isOpen = openFaq === idx;
            return (
              <div
                key={item.q}
                className="rounded-[18px] border border-newBorder bg-newBgColorInner overflow-hidden shadow-sm"
              >
                <button
                  type="button"
                  onClick={() => setOpenFaq(isOpen ? null : idx)}
                  className="w-full px-[22px] py-[18px] text-left flex items-center justify-between gap-[16px]"
                >
                  <span className="text-[15.5px] font-[700] text-btnText">{item.q}</span>
                  <span className="w-[26px] h-[26px] rounded-full bg-newBgColor border border-newBorder flex items-center justify-center text-[16px] font-[600] text-[#FF5B1F] shrink-0">
                    {isOpen ? '−' : '+'}
                  </span>
                </button>
                {isOpen && (
                  <div className="px-[22px] pb-[18px] pt-[2px] text-[14px] leading-[1.65] text-textItemBlur">
                    {item.a}
                  </div>
                )}
              </div>
            );
          })}
        </div>
      </section>

      {/* 6. BOTTOM CTA BANNER */}
      <section className="max-w-[1280px] mx-auto px-[20px] sm:px-[32px] lg:px-[40px] pb-[72px]">
        <div className="rounded-[28px] bg-gradient-to-r from-[#FF5B1F] to-[#ff7a45] text-white p-[32px] sm:p-[48px] flex flex-col lg:flex-row lg:items-center justify-between gap-[24px] shadow-lg">
          <div className="max-w-[620px]">
            <h2 className="text-[26px] sm:text-[34px] font-[800] tracking-[-0.025em] leading-[1.15] mb-[10px]">
              Ready to streamline your social publishing?
            </h2>
            <p className="text-[15.5px] text-white/90 leading-[1.6]">
              Create a workspace, connect your Facebook Pages via OAuth, and start scheduling or
              publishing posts in under two minutes.
            </p>
          </div>
          <div className="flex flex-wrap items-center gap-[12px] shrink-0">
            {isAuthenticated ? (
              <Link
                to="/launches"
                className="px-[26px] h-[48px] rounded-full bg-white text-[#141417] hover:bg-[#faf6f2] font-[700] text-[15px] inline-flex items-center justify-center shadow-sm transition-colors"
              >
                Go to Dashboard &rarr;
              </Link>
            ) : (
              <>
                <Link
                  to="/auth/register"
                  className="px-[26px] h-[48px] rounded-full bg-white text-[#141417] hover:bg-[#faf6f2] font-[700] text-[15px] inline-flex items-center justify-center shadow-sm transition-colors"
                >
                  Create Account
                </Link>
                <Link
                  to="/terms"
                  className="px-[22px] h-[48px] rounded-full border border-white/40 bg-white/10 hover:bg-white/20 text-white font-[600] text-[14.5px] inline-flex items-center justify-center transition-colors"
                >
                  View Terms
                </Link>
              </>
            )}
          </div>
        </div>
      </section>
    </div>
  );
}
