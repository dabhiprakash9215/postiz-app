import React, { lazy, Suspense, ComponentType } from 'react';

type DynamicOptions<P = {}> = {
  loading?: ComponentType<any>;
  ssr?: boolean;
};

export default function dynamic<P extends object = any>(
  loader: () => Promise<{ default: ComponentType<P> } | ComponentType<P>>,
  options?: DynamicOptions<P>
): ComponentType<P> {
  const LazyComponent = lazy(async () => {
    const mod = await loader();
    if (typeof mod === 'function' || (mod && 'render' in mod)) {
      return { default: mod as ComponentType<P> };
    }
    return mod as { default: ComponentType<P> };
  });

  const LoadingFallback = options?.loading;

  return function DynamicWrapper(props: P) {
    return (
      <Suspense fallback={LoadingFallback ? <LoadingFallback /> : null}>
        <LazyComponent {...props} />
      </Suspense>
    );
  };
}
