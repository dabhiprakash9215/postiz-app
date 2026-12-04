import { useCallback } from 'react';
import { useVariables } from '@gitroom/react/helpers/variable.context';

declare global {
  interface Window {
    plausible?: (event: string, options: { props?: Record<string, unknown> }) => void;
  }
}

export const useFireEvents = () => {
  const { billingEnabled } = useVariables();

  return useCallback(
    (name: string, props?: Record<string, unknown>) => {
      if (!billingEnabled) {
        return;
      }

      window.plausible?.(name, { props });
    },
    [billingEnabled]
  );
};
