import { useRef, useEffect, useState } from 'react';

interface LegacyFrameProps {
  src: string;
  title?: string;
  minHeight?: number;
}

export function LegacyFrame({ src, title = 'Legacy content', minHeight = 600 }: LegacyFrameProps) {
  const iframeRef = useRef<HTMLIFrameElement>(null);
  const [height, setHeight] = useState(minHeight);

  useEffect(() => {
    const iframe = iframeRef.current;
    if (!iframe) return;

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
  }, [minHeight]);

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
