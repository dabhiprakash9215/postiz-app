import { lazy, Suspense } from 'react';

const RenderPreviewDate = lazy(() =>
    import('@/components/preview/render.preview.date').then(
      (mod) => ({ default: mod.RenderPreviewDate })
    ));

export const RenderPreviewDateClient = ({ date }: { date: string }) => {
  return <Suspense fallback={null}><RenderPreviewDate date={date} /></Suspense>;
};
