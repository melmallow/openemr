import { useState, type FormEvent } from 'react';
import { useAuth } from 'react-oidc-context';
import { ErrorResponse, type UserManagerSettings } from 'oidc-client-ts';
import { Navigate } from 'react-router-dom';

import { userManager } from './userManager';

export function LoginPage() {
  const auth = useAuth();
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);

  if (auth.isAuthenticated) {
    return <Navigate to="/" replace />;
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setError(null);
    setIsSubmitting(true);
    try {
      const mutableSettings = userManager.settings as UserManagerSettings & {
        extraTokenParams?: Record<string, string>;
      };
      // Clinician / OpenEMR user accounts (admin, providers), not the onsite patient portal role.
      mutableSettings.extraTokenParams = { user_role: 'users' };
      await userManager.signinResourceOwnerCredentials({ username, password });
    } catch (unknownErr) {
      if (unknownErr instanceof ErrorResponse) {
        const hint =
          unknownErr.error === 'invalid_grant'
            ? ' Check your OpenEMR username and password.'
            : '';
        setError(
          (unknownErr.error_description || unknownErr.message || unknownErr.error || 'Login failed.') + hint,
        );
      } else if (unknownErr instanceof Error) {
        setError(unknownErr.message || 'Login failed. Please try again.');
      } else {
        setError('Login failed. Please try again.');
      }
    } finally {
      setIsSubmitting(false);
    }
  }

  return (
    <div style={styles.page}>
      <div style={styles.formWrap}>
        {/* Logo */}
        <div style={styles.logoWrap}>
          <img
            src="/public/images/logos/core/login/primary/logo.png"
            alt="OpenEMR"
            style={styles.logo}
            onError={(e) => {
              (e.currentTarget as HTMLImageElement).src = '/public/images/login-logo.svg';
            }}
          />
          <p style={styles.subtitle}>
            The most popular open-source Electronic Health Record and Medical Practice Management solution.
          </p>
        </div>

        {error && (
          <div className="alert alert-danger py-2 mb-3" role="alert">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} noValidate>
          {/* Username */}
          <div style={styles.fieldRow}>
            <label htmlFor="login-username" style={styles.label}>
              Username
            </label>
            <input
              id="login-username"
              type="text"
              className="form-control"
              style={styles.input}
              value={username}
              onChange={(e) => setUsername(e.target.value)}
              autoComplete="username"
              autoFocus
              required
              disabled={isSubmitting}
            />
          </div>

          {/* Password */}
          <div style={styles.fieldRow}>
            <label htmlFor="login-password" style={styles.label}>
              Password
            </label>
            <div style={styles.passwordWrap}>
              <input
                id="login-password"
                type={showPassword ? 'text' : 'password'}
                className="form-control"
                style={styles.input}
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                autoComplete="current-password"
                required
                disabled={isSubmitting}
              />
              <button
                type="button"
                className="btn btn-outline-secondary"
                style={styles.eyeBtn}
                onClick={() => setShowPassword((v) => !v)}
                tabIndex={-1}
                aria-label={showPassword ? 'Hide password' : 'Show password'}
              >
                {showPassword ? (
                  // eye-slash icon
                  <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16">
                    <path d="M13.359 11.238C15.06 9.72 16 8 16 8s-3-5.5-8-5.5a7 7 0 0 0-2.79.588l.77.771A6 6 0 0 1 8 3.5c2.12 0 3.879 1.168 5.168 2.457A13 13 0 0 1 14.828 8q-.086.13-.195.288c-.335.48-.83 1.12-1.465 1.755q-.247.248-.517.486z"/>
                    <path d="M11.297 9.176a3.5 3.5 0 0 0-4.474-4.474l.823.823a2.5 2.5 0 0 1 2.829 2.829zm-2.943 1.299.822.822a3.5 3.5 0 0 1-4.474-4.474l.823.823a2.5 2.5 0 0 0 2.829 2.829"/>
                    <path d="M3.35 5.47q-.27.24-.518.487A13 13 0 0 0 1.172 8l.195.288c.335.48.83 1.12 1.465 1.755C4.121 11.332 5.881 12.5 8 12.5c.716 0 1.39-.133 2.02-.36l.77.772A7 7 0 0 1 8 13.5C3 13.5 0 8 0 8s.939-1.721 2.641-3.238l.708.709zm10.296 8.884-12-12 .708-.708 12 12z"/>
                  </svg>
                ) : (
                  // eye icon
                  <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16">
                    <path d="M16 8s-3-5.5-8-5.5S0 8 0 8s3 5.5 8 5.5S16 8 16 8M1.173 8a13 13 0 0 1 1.66-2.043C4.12 4.668 5.88 3.5 8 3.5s3.879 1.168 5.168 2.457A13 13 0 0 1 14.828 8q-.086.13-.195.288c-.335.48-.83 1.12-1.465 1.755C11.879 11.332 10.119 12.5 8 12.5s-3.879-1.168-5.168-2.457A13 13 0 0 1 1.172 8z"/>
                    <path d="M8 5.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5M4.5 8a3.5 3.5 0 1 1 7 0 3.5 3.5 0 0 1-7 0"/>
                  </svg>
                )}
              </button>
            </div>
          </div>

          {/* Language row — mirrors the original; static for now */}
          <div style={styles.fieldRow}>
            <label htmlFor="login-language" style={styles.label}>
              Language
            </label>
            <select
              id="login-language"
              className="form-select"
              style={styles.input}
              defaultValue="en"
              disabled={isSubmitting}
            >
              <option value="en">Default - English (Standard)</option>
            </select>
          </div>

          <button
            type="submit"
            className="btn btn-primary w-100 mt-2"
            style={styles.loginBtn}
            disabled={isSubmitting || !username || !password}
          >
            {isSubmitting ? (
              <>
                <span className="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true" />
                Signing in…
              </>
            ) : (
              'Login'
            )}
          </button>
        </form>

        <div style={styles.footer}>
          <a
            href="https://www.open-emr.org/wiki/index.php/OpenEMR_Wiki_Home_Page#User_Documentation"
            target="_blank"
            rel="noreferrer"
            style={styles.footerLink}
          >
            Acknowledgments, Licensing and Certification
          </a>
        </div>
      </div>
    </div>
  );
}

const styles: Record<string, React.CSSProperties> = {
  page: {
    minHeight: '100vh',
    display: 'flex',
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: '#ffffff',
    fontFamily: 'inherit',
  },
  formWrap: {
    width: '100%',
    maxWidth: 540,
    padding: '0 32px',
  },
  logoWrap: {
    textAlign: 'center',
    marginBottom: 28,
  },
  logo: {
    height: 72,
    objectFit: 'contain',
    marginBottom: 20,
  },
  subtitle: {
    fontSize: 17,
    color: '#333',
    textAlign: 'center',
    lineHeight: 1.6,
    margin: '0 0 28px',
  },
  fieldRow: {
    display: 'flex',
    alignItems: 'center',
    marginBottom: 18,
  },
  label: {
    width: 120,
    flexShrink: 0,
    fontWeight: 500,
    fontSize: 15,
    color: '#333',
    marginBottom: 0,
    paddingRight: 16,
    textAlign: 'right',
  },
  input: {
    flex: 1,
    fontSize: 15,
  },
  passwordWrap: {
    flex: 1,
    display: 'flex',
  },
  eyeBtn: {
    borderLeft: 'none',
    borderTopLeftRadius: 0,
    borderBottomLeftRadius: 0,
    padding: '0 12px',
    color: '#6c757d',
  },
  loginBtn: {
    fontSize: 17,
    padding: '12px 0',
    borderRadius: 4,
    marginTop: 4,
  },
  footer: {
    textAlign: 'center',
    marginTop: 22,
  },
  footerLink: {
    fontSize: 13,
    color: '#0d6efd',
    textDecoration: 'none',
  },
};
