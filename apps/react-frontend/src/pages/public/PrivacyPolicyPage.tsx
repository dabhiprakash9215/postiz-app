import { Link } from 'react-router-dom';
import { LegalPageShell, LegalSection } from './LegalPageShell';

const SECTIONS: LegalSection[] = [
  {
    id: 'overview',
    title: 'Overview & Scope',
    body: (
      <>
        <p>
          This Privacy Policy explains how <strong>Socialite</strong> (&ldquo;we&rdquo;, &ldquo;our&rdquo;,
          or &ldquo;us&rdquo;) collects, uses, stores, and protects information when you visit our
          website, create a workspace account, or connect third-party social media accounts including{' '}
          <strong>Facebook Pages and Meta APIs</strong>.
        </p>
        <p>
          By registering for an account or connecting a social channel, you agree to the practices
          described in this Privacy Policy.
        </p>
      </>
    ),
  },
  {
    id: 'data-collected',
    title: 'Information We Collect',
    body: (
      <>
        <p>We collect only the information required to operate social media scheduling and analytics:</p>
        <ul className="list-disc pl-[20px] space-y-[6px]">
          <li>
            <strong>Account Information:</strong> Name, email address, hashed authentication
            credentials, and workspace preferences you provide during registration.
          </li>
          <li>
            <strong>Connected Social Channel Data:</strong> When you connect a Facebook Page or other
            social channel via official OAuth 2.0, we receive your Page ID, Page name, profile avatar
            URL, and scoped OAuth access tokens authorized by you.
          </li>
          <li>
            <strong>Scheduled Content &amp; Media:</strong> Post captions, images, videos, scheduled
            publish timestamps, tags, and delivery status logs created by you inside Socialite.
          </li>
          <li>
            <strong>Analytics Data:</strong> Engagement and Page metrics retrieved on your behalf for
            display in your workspace Analytics dashboard.
          </li>
        </ul>
      </>
    ),
  },
  {
    id: 'meta-permissions',
    title: 'How We Use Facebook / Meta Data',
    body: (
      <>
        <p>
          Socialite accesses Meta Graph API endpoints strictly to deliver user-requested features:
        </p>
        <ul className="list-disc pl-[20px] space-y-[6px]">
          <li>
            <code>pages_show_list</code> &amp; <code>business_management</code>: Retrieve the list of
            Facebook Pages you administer so you can choose which Page(s) to connect.
          </li>
          <li>
            <code>pages_manage_posts</code>: Publish text, links, photos, and videos to your selected
            Facebook Page when you click <strong>Post Now</strong> or schedule a calendar launch.
          </li>
          <li>
            <code>pages_read_engagement</code>: Fetch post performance and Page engagement metrics
            shown inside your Analytics tab.
          </li>
        </ul>
        <p>
          We never post to your Facebook Pages without your explicit scheduling or publish action, and
          we never sell, rent, or transfer Meta platform data to data brokers or advertising networks.
        </p>
      </>
    ),
  },
  {
    id: 'storage-security',
    title: 'Data Storage, Encryption & Retention',
    body: (
      <>
        <p>
          OAuth access tokens and refresh tokens are stored securely on our backend servers and used
          exclusively to execute authorized API requests on your behalf. Session cookies use HTTP-only
          and CSRF/origin safeguards.
        </p>
        <p>
          We retain your workspace data and scheduled post history only as long as your account or
          connected integration remains active. When you disconnect a channel or delete your account,
          associated tokens are removed from active storage.
        </p>
      </>
    ),
  },
  {
    id: 'user-rights',
    title: 'Your Rights & Data Deletion',
    body: (
      <>
        <p>You maintain full control over your data at all times:</p>
        <ul className="list-disc pl-[20px] space-y-[6px]">
          <li>
            <strong>Disconnect Any Channel:</strong> Remove any connected Facebook Page or social
            account directly from the Socialite dashboard channel menu.
          </li>
          <li>
            <strong>Revoke Access via Facebook:</strong> Remove Socialite anytime in your Facebook{' '}
            <em>Settings &amp; Privacy &rarr; Settings &rarr; Business Integrations</em>.
          </li>
          <li>
            <strong>Permanent Account Deletion:</strong> Visit your{' '}
            <Link to="/data-deletion" className="text-[#FF5B1F] font-[600] underline">
              User Data Deletion
            </Link>{' '}
            page for complete instructions on removing your account and stored data.
          </li>
        </ul>
      </>
    ),
  },
  {
    id: 'contact',
    title: 'Policy Updates & Contact',
    body: (
      <p>
        We may update this Privacy Policy from time to time to reflect platform API updates or new
        product features. Any changes will appear on this page with an updated revision date. If you
        have privacy questions or data removal requests, please review our{' '}
        <Link to="/data-deletion" className="text-[#FF5B1F] font-[600] underline">
          Data Deletion Instructions
        </Link>{' '}
        or contact your workspace administrator.
      </p>
    ),
  },
];

export default function PrivacyPolicyPage() {
  return (
    <LegalPageShell
      badge="Privacy & Meta Compliance"
      title="Privacy Policy"
      subtitle="Transparent explanation of what account and social platform data Socialite collects, how Meta Graph API permissions are used, and how you control or delete your data."
      lastUpdated="December 2, 2026"
      highlights={['Zero Data Selling', 'Scoped OAuth 2.0', 'Instant Token Removal']}
      sections={SECTIONS}
    />
  );
}
