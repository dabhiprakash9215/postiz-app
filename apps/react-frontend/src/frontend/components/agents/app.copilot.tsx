'use client';

import { CopilotKit } from '@copilotkit/react-core';
import { useVariables } from '@gitroom/react/helpers/variable.context';
import { ReactNode } from 'react';

export const AppCopilot = ({ children }: { children: ReactNode }) => {
  const { backendUrl, copilotEnabled } = useVariables();

  if (!copilotEnabled) return <>{children}</>;

  return (
    <CopilotKit
      credentials="include"
      runtimeUrl={backendUrl + '/copilot/chat'}
      useSingleEndpoint={true}
      showDevConsole={false}
    >
      {children}
    </CopilotKit>
  );
};
