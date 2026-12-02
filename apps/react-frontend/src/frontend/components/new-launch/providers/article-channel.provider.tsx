'use client';

import { useIntegration } from '@gitroom/frontend/components/launches/helpers/use.integration';
import { useSettings } from '@gitroom/frontend/components/launches/helpers/use.values';
import { PostComment, withProvider } from '@gitroom/frontend/components/new-launch/providers/high.order.provider';
import { Input } from '@gitroom/react/form/input';

const ArticleSettings = () => {
  const form = useSettings();
  const { integration } = useIntegration();

  if (integration?.identifier === 'lemmy') {
    return (
      <>
        <Input label="Title" {...form.register('title')} />
        <Input label="Community" placeholder="community or community@instance" {...form.register('community')} />
        <Input label="Link (optional)" {...form.register('link')} />
      </>
    );
  }

  if (integration?.identifier === 'moltbook') {
    return (
      <>
        <Input label="Title (optional)" {...form.register('title')} />
        <Input label="Submolt" placeholder="general" {...form.register('submolt')} />
      </>
    );
  }

  if (integration?.identifier === 'reddit') {
    return (
      <>
        <Input label="Title" {...form.register('title')} />
        <Input label="Subreddit" {...form.register('subreddit')} />
        <Input label="Flair ID (optional)" {...form.register('flair_id')} />
      </>
    );
  }

  if (integration?.identifier === 'listmonk') {
    return (
      <>
        <Input label="Subject" {...form.register('title')} />
        <Input label="Mailing list IDs (comma-separated)" {...form.register('lists')} />
        <Input label="Template ID" inputMode="numeric" {...form.register('template')} />
      </>
    );
  }

  if (integration?.identifier === 'wordpress') {
    return (
      <>
        <Input label="Title" {...form.register('title')} />
        <Input label="Category IDs (comma-separated)" {...form.register('categories')} />
        <Input label="Tag IDs (comma-separated)" {...form.register('tags')} />
        <Input label="Featured media ID" inputMode="numeric" {...form.register('featured_media')} />
      </>
    );
  }

  return (
    <>
      <Input label="Title" {...form.register('title')} />
      {integration?.identifier === 'hashnode' && (
        <Input label="Subtitle" {...form.register('subtitle')} />
      )}
      <Input label="Canonical URL" {...form.register('canonical')} />
      <Input label="Public HTTPS cover image URL" {...form.register('cover')} />
      <Input label="Tags (comma-separated)" {...form.register('tags')} />
    </>
  );
};

const articleSettings: Parameters<typeof withProvider>[0] = {
  comments: false,
  postComment: PostComment.POST,
  minimumCharacters: [],
  SettingsComponent: ArticleSettings,
  maximumCharacters: 15000,
};

export const FixedLemmyProvider = withProvider({ ...articleSettings, maximumCharacters: 10000 });

export default withProvider(articleSettings);
