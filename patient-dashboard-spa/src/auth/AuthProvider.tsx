import { AuthProvider as OidcAuthProvider } from 'react-oidc-context';
import type { ReactNode } from 'react';

import { userManager } from './userManager';

interface AuthProviderProps {
  children: ReactNode;
}

export function AuthProvider({ children }: AuthProviderProps) {
  return (
    <OidcAuthProvider userManager={userManager}>
      {children}
    </OidcAuthProvider>
  );
}
