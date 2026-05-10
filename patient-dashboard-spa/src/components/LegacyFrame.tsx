import { useRef, useEffect, useState } from 'react';
import { useAuth } from 'react-oidc-context';

import { fetchSessionBridgeOnce } from '../auth/sessionBridgeFlight';

interface LegacyFrameProps {
  src: string;
  title?: string;
  minHeight?: number;
}

export function LegacyFrame({ src, title = 'Legacy content', minHeight = 600 }: LegacyFrameProps) {
  const auth = useAuth();
  const iframeRef = useRef<HTMLIFrameElement>(null);
  const [height, setHeight] = useState(minHeight);
  const [sessionReady, setSessionReady] = useState(false);
  const [sessionError, setSessionError] = useState(false);
  const [sessionErrorDetail, setSessionErrorDetail] = useState<string | null>(null);

  useEffect(() => {
    if (auth.isLoading) {
      return;
    }
    if (!auth.isAuthenticated) {
      setSessionError(true);
      setSessionErrorDetail('Not signed in.');
      setSessionReady(false);
      return;
    }

    const token = auth.user?.access_token;
    if (!token) {
      setSessionError(true);
      setSessionErrorDetail('No access token yet. Try again in a moment or sign out and back in.');
      setSessionReady(false);
      return;
    }

    let cancelled = false;
    setSessionError(false);
    setSessionErrorDetail(null);
    setSessionReady(false);

    fetchSessionBridgeOnce(token)
      .then((result) => {
        if (!cancelled) {
          if (result.ok) {
            setSessionReady(true);
          } else {
            if (result.bridgeError) {
              console.warn('session_bridge:', result.status, result.bridgeError);
            } else {
              console.warn('session_bridge:', result.status);
            }
            setSessionError(true);
            setSessionErrorDetail(result.bridgeError ?? null);
          }
        }
      })
      .catch(() => {
        if (!cancelled) {
          setSessionError(true);
          setSessionErrorDetail('Network error calling session bridge.');
        }
      });

    return () => {
      cancelled = true;
    };
  }, [auth.isLoading, auth.isAuthenticated, auth.user?.access_token]);

  useEffect(() => {
    const iframe = iframeRef.current;
    if (!iframe || !sessionReady) return;

    function handleLoad() {
      try {
        const body = iframe!.contentDocument?.body;
        if (body) {
          setHeight(Math.max(body.scrollHeight + 32, minHeight));
        }
      } catch {
        // Cross-origin: fall back to minHeight
      }
    }

    iframe.addEventListener('load', handleLoad);
    return () => iframe.removeEventListener('load', handleLoad);
  }, [minHeight, sessionReady, src]);

  if (auth.isLoading) {
    return (
      <div className="text-center p-4">
        <div className="spinner-border spinner-border-sm" role="status">
          <span className="visually-hidden">Loading...</span>
        </div>
      </div>
    );
  }

  if (sessionError) {
    return (
      <div className="alert alert-danger m-3">
        Failed to establish session for legacy content. Please try logging out and back in.
        {sessionErrorDetail ? (
          <>
            {' '}
            <span className="d-block small mt-1 text-break">{sessionErrorDetail}</span>
          </>
        ) : null}
      </div>
    );
  }

  if (!sessionReady) {
    return (
      <div className="text-center p-4">
        <div className="spinner-border spinner-border-sm" role="status">
          <span className="visually-hidden">Loading...</span>
        </div>
      </div>
    );
  }

  return (
    <iframe
      ref={iframeRef}
      src={src}
      title={title}
      style={{
        width: '100%',
        height: `${height}px`,
        border: 'none',
        display: 'block',
      }}
    />
  );
}
