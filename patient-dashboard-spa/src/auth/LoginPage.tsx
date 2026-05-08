import { useAuth } from 'react-oidc-context';
import { Navigate } from 'react-router-dom';

export function LoginPage() {
  const auth = useAuth();

  if (auth.isAuthenticated) {
    return <Navigate to="/" replace />;
  }

  return (
    <div className="d-flex justify-content-center align-items-center vh-100">
      <div className="text-center">
        <h1 className="mb-4">Patient Dashboard</h1>
        <p className="text-muted mb-4">Sign in to access the patient dashboard.</p>
        <button
          className="btn btn-primary btn-lg"
          onClick={() => auth.signinRedirect()}
          disabled={auth.isLoading}
        >
          Sign in with OpenEMR
        </button>
      </div>
    </div>
  );
}
