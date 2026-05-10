import { AuthProvider as OidcAuthProvider } from 'react-oidc-context';
import type { ReactNode } from 'react';
import type { User } from 'oidc-client-ts';

import { userManager } from './userManager';

interface AuthProviderProps {
  children: ReactNode;
}

/**
 * After OIDC callback completes, strip the code/state params from the URL
 * so React Router renders the correct route instead of staying on /callback.
 */
function onSigninCallback(_user: User | void): void {
  // Replace the callback URL (with code/state params) with a clean path.
  // React Router will then match the correct route.
  window.history.replaceState({}, document.title, window.location.pathname);
}

export function AuthProvider({ children }: AuthProviderProps) {
  return (
    <OidcAuthProvider userManager={userManager} onSigninCallback={onSigninCallback}>
      {children}
    </OidcAuthProvider>
  );
}
