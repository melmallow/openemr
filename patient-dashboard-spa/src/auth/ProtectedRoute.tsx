import { useAuth } from 'react-oidc-context';
import { Navigate } from 'react-router-dom';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import { isEmbeddedMode } from './oidcSettings';

interface ProtectedRouteProps {
  children: ReactNode;
}

export function ProtectedRoute({ children }: ProtectedRouteProps) {
  const auth = useAuth();
  const redirectAttempted = useRef(false);

  useEffect(() => {
    if (isEmbeddedMode() && !auth.isAuthenticated && !auth.isLoading && !redirectAttempted.current) {
      redirectAttempted.current = true;
      auth.signinRedirect();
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
