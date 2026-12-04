import { useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useToaster } from '@gitroom/react/toaster/toaster';

export default function GoogleWorkspaceCallbackPage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const fetchApi = useFetch();
  const toaster = useToaster();
  const [statusText, setStatusText] = useState('Connecting your Google account...');

  useEffect(() => {
    const fromMedia = sessionStorage.getItem('google-workspace-return') === '/media';
    sessionStorage.removeItem('google-workspace-return');
    const fallback = fromMedia ? '/media' : '/google-workspace';
    const code = searchParams.get('code');
    const state = searchParams.get('state');
    const error = searchParams.get('error');

    if (error) {
      toaster.show(`Google OAuth cancelled: ${error}`, 'warning');
      navigate(fallback, { replace: true });
      return;
    }

    if (!code || !state) {
      setStatusText('Missing OAuth code or state.');
      setTimeout(() => navigate(fallback, { replace: true }), 1500);
      return;
    }

    fetchApi('/google-workspace/callback', {
      method: 'POST',
      body: JSON.stringify({ code, state }),
    })
      .then(async (res) => {
        const data = await res.json();
        if (!res.ok) {
          throw new Error(data.message || 'Google connection failed');
        }
        const email = data.account?.email || 'Google';
        const driveConnection = data.returnTo === '/media';
        toaster.show(
          driveConnection ? `Google Drive connected for ${email}` : data.account?.calendar_enabled
            ? `Connected ${email} (${data.queued ?? 0} upcoming posts sent to Google Calendar)`
            : `Connected ${email}`,
          'success'
        );
        navigate(driveConnection ? '/media' : '/google-workspace', { replace: true });
      })
      .catch((err) => {
        toaster.show(err?.message || 'Google connection failed', 'warning');
        navigate(fallback, { replace: true });
      });
  }, []);

  return (
    <div className="flex items-center justify-center min-h-screen bg-newBgColor text-btnText">
      <div className="bg-newBgColorInner border border-newBorder rounded-[20px] p-[32px] shadow-card text-center flex flex-col items-center gap-[12px]">
        <div className="w-8 h-8 border-4 border-[#FF5B1F] border-t-transparent rounded-full animate-spin" />
        <div className="text-[15px] font-[600]">{statusText}</div>
      </div>
    </div>
  );
}
