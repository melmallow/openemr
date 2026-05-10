import { useAuth } from 'react-oidc-context';
import { Navigate } from 'react-router-dom';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import { isEmbeddedMode, getFhirAudience } from './oidcSettings';

interface ProtectedRouteProps {
  children: ReactNode;
}

/**
 * Fetch a SMART launch token from the session bridge (cookie-only, no Bearer token).
 * The PHP session bridge generates a launch token when the user is already logged into OpenEMR.
 */
async function fetchLaunchToken(): Promise<string | null> {
  try {
    const res = await fetch('/interface/session_bridge.php', {
      method: 'POST',
      credentials: 'include',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    });
    if (!res.ok) return null;
    const body = await res.json();
    return body.status === 'launch' ? body.launch : null;
  } catch {
    return null;
  }
}

export function ProtectedRoute({ children }: ProtectedRouteProps) {
  const auth = useAuth();
  const redirectAttempted = useRef(false);

  console.log('[ProtectedRoute] render', {
    isLoading: auth.isLoading,
    isAuthenticated: auth.isAuthenticated,
    embedded: isEmbeddedMode(),
    redirectAttempted: redirectAttempted.current,
    error: auth.error?.message,
    pathname: window.location.pathname,
  });

  useEffect(() => {
    if (isEmbeddedMode() && !auth.isAuthenticated && !auth.isLoading && !redirectAttempted.current) {
      redirectAttempted.current = true;
      console.log('[ProtectedRoute] fetching launch token...');
      fetchLaunchToken().then((launch) => {
        console.log('[ProtectedRoute] launch token result:', launch ? 'got token' : 'null');
        const extraQueryParams = launch ? { launch, aud: getFhirAudience() } : undefined;
        const extraScopes = launch ? 'launch' : undefined;
        console.log('[ProtectedRoute] calling signinRedirect...');
        auth.signinRedirect({
          extraQueryParams,
          scope: extraScopes
            ? `${auth.settings.scope ?? ''} ${extraScopes}`.trim()
            : undefined,
        }).catch((err) => {
          console.error('[ProtectedRoute] signinRedirect failed:', err);
        });
      });
    }
  }, [auth.isAuthenticated, auth.isLoading, auth]);

  if (auth.isLoading) {
    return (
      <div className="d-flex justify-content-center align-items-center vh-100">
        <div className="spinner-border text-primary" role="status">
          <span className="sr-only">Loading...</span>
        </div>
      </div>
    );
  }

  if (!auth.isAuthenticated) {
    if (isEmbeddedMode()) {
      return (
        <div className="d-flex justify-content-center align-items-center vh-100">
          <div className="spinner-border text-primary" role="status">
            <span className="sr-only">Redirecting to login...</span>
          </div>
        </div>
      );
    }
    return <Navigate to="/login" replace />;
  }

  return <>{children}</>;
}
