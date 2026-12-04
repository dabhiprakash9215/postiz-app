import { Navigate } from 'react-router-dom';

export default function PlugsPage() {
  return <Navigate to="/settings?tab=plugs" replace />;
}
