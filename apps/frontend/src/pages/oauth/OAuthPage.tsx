import Cookies from 'js-cookie';
import { OAuthAuthorize } from '@/components/oauth/authorize.component';

export default function OAuthPage() {
  const logged = !!Cookies.get('auth');
  return <OAuthAuthorize logged={logged} />;
}
