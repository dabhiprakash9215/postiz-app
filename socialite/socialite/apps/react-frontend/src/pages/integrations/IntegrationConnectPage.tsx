import { useParams } from 'react-router-dom';
import { ConnectLink } from '@gitroom/frontend/components/launches/connect.link';

export default function IntegrationConnectPage() {
  const { token } = useParams<{ token: string }>();
  return <ConnectLink token={token || ''} />;
}
