import { useEffect, useRef, useCallback } from 'react';

interface LegacyFrameModalProps {
  src: string;
  title: string;
  onClose: () => void;
}

export function LegacyFrameModal({ src, title, onClose }: LegacyFrameModalProps) {
  const backdropRef = useRef<HTMLDivElement>(null);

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
          </div>
        </div>
      </div>
    </div>
  );
}
