import { Link, useSearchParams } from 'react-router-dom';
import { LegalPageShell, LegalSection } from './LegalPageShell';

export default function DataDeletionPage() {
  const [searchParams] = useSearchParams();
  const confirmationCode = searchParams.get('code');

  const sections: LegalSection[] = [
    ...(confirmationCode
      ? [
          {
            id: 'confirmation-status',
            title: 'Deletion Request Confirmation',
            body: (
              <div className="rounded-[14px] border border-emerald-500/30 bg-emerald-500/10 p-[16px] text-btnText">
                <div className="font-[700] mb-[4px]">Facebook Data Deletion Request Recorded</div>
                <p className="text-[13.5px] text-textItemBlur">
                  Confirmation Code:{' '}
                  <code className="px-[8px] py-[2px] rounded bg-newBgColor border border-newBorder font-[700] text-btnText">
                    {confirmationCode}
                  </code>
                </p>
                <p className="text-[13px] text-textItemBlur mt-[6px]">
                  All associated Facebook Page tokens and channel connections matching this request
                  have been queued/removed from active workspace publishing.
                </p>
              </div>
            ),
          },
        ]
      : []),
    {
      id: 'in-app-channel',
      title: 'Option 1: Disconnect a Facebook Page inside Socialite',
      body: (
        <>
          <p>To remove a connected Facebook Page or social integration from your workspace:</p>
          <ol className="list-decimal pl-[20px] space-y-[6px]">
            <li>
              Sign in to your Socialite workspace and open the{' '}
              <Link to="/launches" className="text-[#FF5B1F] font-[600] underline">
                Calendar / Launches
              </Link>{' '}
              view.
            </li>
            <li>Locate your connected Facebook Page in the left <strong>Channels</strong> list.</li>
            <li>Open the channel menu (<strong>⋮</strong>) and choose <strong>Delete Channel</strong>.</li>
            <li>
              Your stored OAuth Page access token is immediately removed and no further posts or
              analytics syncs will occur for that Page.
            </li>
          </ol>
        </>
      ),
    },
    {
      id: 'in-app-account',
      title: 'Option 2: Permanently Delete Your Socialite Account',
      body: (
        <>
          <p>To erase your entire Socialite user account, organization workspace, scheduled drafts, and social tokens:</p>
          <ol className="list-decimal pl-[20px] space-y-[6px]">
            <li>Log in to Socialite and navigate to <strong>Settings</strong>.</li>
            <li>Select the <strong>Account Deletion</strong> action and confirm removal.</li>
            <li>
              All workspace records, media metadata, scheduled posts, and stored OAuth credentials are
              permanently deleted from active database storage.
            </li>
          </ol>
        </>
      ),
    },
    {
      id: 'facebook-revoke',
      title: 'Option 3: Revoke Access Directly on Facebook (Meta)',
      body: (
        <>
          <p>You can also revoke Socialite&apos;s access directly inside your Facebook account:</p>
          <ol className="list-decimal pl-[20px] space-y-[6px]">
            <li>Go to your Facebook Profile and click <strong>Settings &amp; Privacy &rarr; Settings</strong>.</li>
            <li>
              Open <strong>Security and Login</strong> (or search <strong>Business Integrations</strong>{' '}
              in Facebook Settings).
            </li>
            <li>Find <strong>Socialite</strong> in the list of active apps or Business Integrations.</li>
            <li>Click <strong>Remove</strong> and confirm to revoke all granted permissions immediately.</li>
          </ol>
        </>
      ),
    },
    {
      id: 'automated-callback',
      title: 'Automated Meta Data Deletion Callback',
      body: (
        <>
          <p>
            When you initiate a data deletion request through Facebook&apos;s Business Integrations UI,
            Meta sends a signed callback request to our backend endpoint:
          </p>
          <div className="rounded-[12px] border border-newBorder bg-newBgColor px-[14px] py-[10px] font-mono text-[12.5px] text-btnText overflow-x-auto">
            POST /api/integrations/facebook/data-deletion
          </div>
          <p>
            Our server verifies the Meta HMAC-SHA256 <code>signed_request</code>, removes any
            matching Facebook integrations for that user/page ID, and returns a status URL with a
            unique confirmation code.
          </p>
        </>
      ),
    },
  ];

  return (
    <LegalPageShell
      badge="User Data Controls"
      title="User Data Deletion Instructions"
      subtitle="Clear steps to disconnect Facebook Pages, revoke Meta permissions, or permanently delete all account and channel data stored in Socialite."
      lastUpdated="December 2, 2026"
      highlights={['Meta Callback Ready', 'Self-Serve Deletion', 'Immediate Token Revocation']}
      sections={sections}
    />
  );
}
