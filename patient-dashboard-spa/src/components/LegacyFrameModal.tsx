import { useState, useEffect, useRef, useCallback } from 'react';
import { useAuth } from 'react-oidc-context';

import { fetchSessionBridgeOnce } from '../auth/sessionBridgeFlight';

interface LegacyFrameModalProps {
  src: string;
  title: string;
  onClose: () => void;
}

export function LegacyFrameModal({ src, title, onClose }: LegacyFrameModalProps) {
  const backdropRef = useRef<HTMLDivElement>(null);
  const auth = useAuth();
  const [sessionReady, setSessionReady] = useState(false);
  const [sessionError, setSessionError] = useState(false);
  const [sessionErrorDetail, setSessionErrorDetail] = useState<string | null>(null);

  const handleMessage = useCallback(
    (event: MessageEvent) => {
      if (event.data?.type === 'form-saved') {
        onClose();
      }
    },
    [onClose],
  );

  useEffect(() => {
    window.addEventListener('message', handleMessage);
    return () => window.removeEventListener('message', handleMessage);
  }, [handleMessage]);

  // Establish a PHP session via the bridge endpoint before loading the iframe.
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

  function handleBackdropClick(e: React.MouseEvent) {
    if (e.target === backdropRef.current) {
      onClose();
    }
  }

  return (
    <div
      ref={backdropRef}
      className="modal d-block"
      tabIndex={-1}
      style={{ backgroundColor: 'rgba(0, 0, 0, 0.5)' }}
      onClick={handleBackdropClick}
    >
      <div className="modal-dialog modal-xl modal-dialog-centered" style={{ maxWidth: '90vw' }}>
        <div className="modal-content">
          <div className="modal-header py-2">
            <h6 className="modal-title">{title}</h6>
            <button type="button" className="btn-close" onClick={onClose} aria-label="Close" />
          </div>
          <div className="modal-body p-0">
            {auth.isLoading && (
              <div className="text-center p-4">
                <div className="spinner-border spinner-border-sm" role="status">
                  <span className="visually-hidden">Loading...</span>
                </div>
              </div>
            )}
            {!auth.isLoading && sessionError && (
              <div className="alert alert-danger m-3">
                Failed to establish session. Please try logging out and back in.
                {sessionErrorDetail ? (
                  <>
                    {' '}
                    <span className="d-block small mt-1 text-break">{sessionErrorDetail}</span>
                  </>
                ) : null}
              </div>
            )}
            {!auth.isLoading && !sessionReady && !sessionError && (
              <div className="text-center p-4">
                <div className="spinner-border spinner-border-sm" role="status">
                  <span className="visually-hidden">Loading...</span>
                </div>
              </div>
            )}
            {sessionReady && (
              <iframe
                src={src}
                title={title}
                style={{
                  width: '100%',
                  height: '70vh',
                  border: 'none',
                  display: 'block',
                }}
              />
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
