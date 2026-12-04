import { Link } from 'react-router-dom';
import { LegalPageShell, LegalSection } from './LegalPageShell';

const SECTIONS: LegalSection[] = [
  {
    id: 'acceptance',
    title: 'Acceptance of Terms',
    body: (
      <p>
        By accessing or using <strong>Socialite</strong>, including creating an account, connecting social
        media integrations, or scheduling content, you agree to be bound by these Terms of Service and
        our{' '}
        <Link to="/privacy-policy" className="text-[#FF5B1F] font-[600] underline">
          Privacy Policy
        </Link>
        . If you use Socialite on behalf of an organization, you represent that you have authority to bind
        that organization to these terms.
      </p>
    ),
  },
  {
    id: 'service-description',
    title: 'Description of Service',
    body: (
      <p>
        Socialite provides tools for connecting supported social media channels via official OAuth APIs,
        drafting and previewing posts, managing a publishing calendar, scheduling or immediately
        publishing content, and viewing performance analytics.
      </p>
    ),
  },
  {
    id: 'platform-compliance',
    title: 'Third-Party Platform Compliance',
    body: (
      <>
        <p>
          When connecting accounts such as Facebook Pages, Instagram, LinkedIn, X, YouTube, or TikTok,
          you agree to comply with each platform&apos;s applicable terms, developer policies, and
          community guidelines, including the Meta Platform Terms.
        </p>
        <p>
          You are solely responsible for ensuring you hold all required rights and Page administration
          permissions for the accounts you connect and the media or text you publish through Socialite.
        </p>
      </>
    ),
  },
  {
    id: 'acceptable-use',
    title: 'Acceptable Use & Restrictions',
    body: (
      <ul className="list-disc pl-[20px] space-y-[6px]">
        <li>Do not use Socialite to distribute spam, deceptive content, malware, or unlawful material.</li>
        <li>Do not attempt to bypass rate limits, authentication checks, or OAuth permission scopes.</li>
        <li>Do not share unauthorized access to another user&apos;s workspace or social tokens.</li>
      </ul>
    ),
  },
  {
    id: 'content-ownership',
    title: 'Content Ownership & License',
    body: (
      <p>
        You retain 100% ownership of all posts, captions, images, videos, and media assets uploaded to
        Socialite. You grant Socialite only a limited technical license to store, process, and transmit your
        content to your selected social media platforms as directed by your scheduling or publishing
        actions.
      </p>
    ),
  },
  {
    id: 'termination',
    title: 'Account Termination & Data Removal',
    body: (
      <p>
        You may stop using Socialite, disconnect any connected Page, or permanently delete your account
        at any time. Detailed instructions are available on our{' '}
        <Link to="/data-deletion" className="text-[#FF5B1F] font-[600] underline">
          User Data Deletion
        </Link>{' '}
        page. We reserve the right to suspend workspaces that violate these Terms or third-party
        platform policies.
      </p>
    ),
  },
];

export default function TermsPage() {
  return (
    <LegalPageShell
      badge="Legal Agreement"
      title="Terms of Service"
      subtitle="Rules, acceptable use standards, platform compliance obligations, and content ownership terms governing your use of the Socialite platform."
      lastUpdated="December 2, 2026"
      highlights={['100% Content Ownership', 'Platform Policy Compliant']}
      sections={SECTIONS}
    />
  );
}
