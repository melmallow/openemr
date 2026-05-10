import { useEffect } from 'react';
import { useAuth } from 'react-oidc-context';
import { useNavigate } from 'react-router-dom';
import { isEmbeddedMode } from './oidcSettings';

export function CallbackPage() {
  const auth = useAuth();
  const navigate = useNavigate();
  const embedded = isEmbeddedMode();

  useEffect(() => {
    if (!auth.isLoading && auth.isAuthenticated) {
      navigate('/', { replace: true });
    }
  }, [auth.isLoading, auth.isAuthenticated, navigate]);

  if (auth.error) {
    return (
      <div className="d-flex justify-content-center align-items-center vh-100">
        <div className="text-center">
          <h2>Authentication Error</h2>
          <p className="text-danger">{auth.error.message}</p>
          {embedded ? (
            <button
              className="btn btn-primary"
              onClick={() => auth.signinRedirect()}
            >
              Try Again
            </button>
          ) : (
            <button
              className="btn btn-primary"
              onClick={() => navigate('/login', { replace: true })}
            >
              Return to Login
            </button>
          )}
        </div>
      </div>
    );
  }

  return (
    <div className="d-flex justify-content-center align-items-center vh-100">
      <div className="text-center">
        <div className="spinner-border text-primary" role="status">
          <span className="sr-only">Loading...</span>
        </div>
        <p className="mt-3">Completing sign-in...</p>
      </div>
    </div>
  );
}
