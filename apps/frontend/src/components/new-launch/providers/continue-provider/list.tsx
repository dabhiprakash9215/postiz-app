import { InstagramContinue } from '@/components/new-launch/providers/continue-provider/instagram/instagram.continue';
import { FacebookContinue } from '@/components/new-launch/providers/continue-provider/facebook/facebook.continue';
import { LinkedinContinue } from '@/components/new-launch/providers/continue-provider/linkedin/linkedin.continue';
import { GmbContinue } from '@/components/new-launch/providers/continue-provider/gmb/gmb.continue';
import { YoutubeContinue } from '@/components/new-launch/providers/continue-provider/youtube/youtube.continue';
import { TumblrContinue } from '@/components/new-launch/providers/continue-provider/tumblr/tumblr.continue';

export const continueProviderList = {
  instagram: InstagramContinue,
  facebook: FacebookContinue,
  'linkedin-page': LinkedinContinue,
  gmb: GmbContinue,
  youtube: YoutubeContinue,
  tumblr: TumblrContinue,
};
