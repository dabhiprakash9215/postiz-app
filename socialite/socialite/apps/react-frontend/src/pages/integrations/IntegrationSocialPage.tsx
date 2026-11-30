import { useParams, useSearchParams } from 'react-router-dom';
import Cookies from 'js-cookie';
import { ContinueIntegration } from '@gitroom/frontend/components/launches/continue.integration';

export default function IntegrationSocialPage() {
  const { provider } = useParams<{ provider: string }>();
  const [searchParams] = useSearchParams();
  const searchObj = Object.fromEntries(searchParams.entries());
  const logged = !!Cookies.get('auth');

  return (
    <ContinueIntegration
      searchParams={searchObj}
      provider={provider || ''}
      logged={logged}
    />
  );
}
