import { useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { useToaster } from '@gitroom/react/toaster/toaster';

export default function GmailCallbackPage() {
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const fetchApi = useFetch();
  const toaster = useToaster();
  const [statusText, setStatusText] = useState('Connecting your Gmail account...');

  useEffect(() => {
    const code = searchParams.get('code');
    const state = searchParams.get('state');
    const error = searchParams.get('error');

    if (error) {
      toaster.show(`Google OAuth cancelled: ${error}`, 'warning');
      navigate('/inbox', { replace: true });
      return;
    }

    if (!code || !state) {
      setStatusText('Missing OAuth code or state.');
      setTimeout(() => navigate('/inbox', { replace: true }), 1500);
      return;
    }

    fetchApi('/gmail/callback', {
      method: 'POST',
      body: JSON.stringify({ code, state }),
    })
      .then(async (res) => {
        const data = await res.json();
        if (!res.ok) {
          throw new Error(data.message || 'Gmail connection failed');
        }
        toaster.show(`Connected ${data.account?.email || 'Gmail'} (${data.synced ?? 0} emails synced)`, 'success');
        navigate('/inbox', { replace: true });
      })
      .catch((err) => {
        toaster.show(err?.message || 'Gmail connection failed', 'warning');
        navigate('/inbox', { replace: true });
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
