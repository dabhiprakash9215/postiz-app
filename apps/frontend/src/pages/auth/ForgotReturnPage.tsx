import { useParams } from 'react-router-dom';
import { ForgotReturn } from '@/components/auth/forgot-return';

export default function ForgotReturnPage() {
  const { token } = useParams<{ token: string }>();
  return <ForgotReturn token={token || ''} />;
}
