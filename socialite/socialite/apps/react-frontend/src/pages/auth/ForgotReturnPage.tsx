import { useParams } from 'react-router-dom';
import { ForgotReturn } from '@gitroom/frontend/components/auth/forgot-return';

export default function ForgotReturnPage() {
  const { token } = useParams<{ token: string }>();
  return <ForgotReturn token={token || ''} />;
}
