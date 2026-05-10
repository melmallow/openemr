/**
 * Pre-authenticates the SPA in embedded mode by fetching an OAuth access token
 * directly from session_bridge.php (using the existing PHP session cookie).
 *
 * This component MUST wrap the AuthProvider so that oidc-client-ts finds a
 * stored User on mount and sets isAuthenticated = true immediately — no
 * browser redirect required.
 */
import { useState, useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import { User } from 'oidc-client-ts';

import { userManager } from './userManager';
import { isEmbeddedMode } from './oidcSettings';

interface Props {
  children: ReactNode;
}

export function EmbeddedAuthBootstrap({ children }: Props) {
  const [ready, setReady] = useState(!isEmbeddedMode());
  const fetching = useRef(false);

  useEffect(() => {
    if (!isEmbeddedMode()) return;
    if (fetching.current) return;
    fetching.current = true;

    (async () => {
      try {
        // If we already have a valid (non-expired) token, skip the bridge call.
        const existing = await userManager.getUser();
        if (existing && !existing.expired) {
          setReady(true);
          return;
        }

        // Read set_pid from the URL so the bridge sets the PHP session patient.
        const params = new URLSearchParams(window.location.search);
        const setPid = params.get('set_pid');

        const clientId =
          (import.meta.env.VITE_OIDC_EMBEDDED_CLIENT_ID as string | undefined) ??
          (import.meta.env.VITE_OIDC_CLIENT_ID as string);

        const bridgeUrl = new URL('/interface/session_bridge.php', window.location.origin);
        bridgeUrl.searchParams.set('grant', 'session_token');
        bridgeUrl.searchParams.set('client_id', clientId);
        if (setPid) {
          bridgeUrl.searchParams.set('set_pid', setPid);
        }

        const res = await fetch(bridgeUrl.toString(), {
          method: 'POST',
          credentials: 'include',
        });

        if (!res.ok) {
          console.warn('[EmbeddedAuthBootstrap] Bridge returned', res.status);
          setReady(true);
          return;
        }

        const data = await res.json();

        if (data.status === 'ok' && data.access_token) {
          const now = Math.floor(Date.now() / 1000);
          const user = new User({
            access_token: data.access_token,
            token_type: 'Bearer',
            expires_at: data.expires_at,
            scope: data.scope,
            profile: {
              sub: data.user_uuid ?? '',
              iss: window.location.origin + '/oauth2/default',
              aud: 'patient-dashboard-spa',
              exp: data.expires_at ?? now + 3600,
              iat: now,
            },
          });
          await userManager.storeUser(user);
        }
      } catch (e) {
        console.error('[EmbeddedAuthBootstrap] Failed to get session token:', e);
      }

      setReady(true);
    })();
  }, []);

  if (!ready) {
    return (
      <div
        style={{
          display: 'flex',
          justifyContent: 'center',
          alignItems: 'center',
          height: '100vh',
          flexDirection: 'column',
        }}
      >
        <div
          style={{
            width: '2rem',
            height: '2rem',
            border: '3px solid #e9ecef',
            borderTopColor: '#0d6efd',
            borderRadius: '50%',
            animation: 'spin 0.8s linear infinite',
          }}
        />
        <p
          style={{
            marginTop: '1rem',
            color: '#6c757d',
            fontFamily: 'system-ui, sans-serif',
            fontSize: '0.9rem',
          }}
        >
          Loading Patient Dashboard...
        </p>
        <style>{'@keyframes spin{to{transform:rotate(360deg)}}'}</style>
      </div>
    );
  }

  return <>{children}</>;
}
