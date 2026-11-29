import { Navigate } from 'react-router-dom';

export default function ThirdPartyPage() {
  return <Navigate to="/settings?tab=integrations" replace />;
}
