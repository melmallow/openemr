import { useEffect, useRef } from 'react';
import { useAuth } from 'react-oidc-context';
import { fetchSessionBridgeOnce } from '../auth/sessionBridgeFlight';

interface ClinicalCopilotProps {
  pid: string;
}

const MODULE_BASE = '/interface/modules/custom_modules/oe-module-clinical-copilot/public';

export function ClinicalCopilot({ pid }: ClinicalCopilotProps) {
  const auth = useAuth();
  const cleanedUp = useRef(false);

  useEffect(() => {
    if (!pid || !auth.user?.access_token) return;

    cleanedUp.current = false;
    let rootEl: HTMLDivElement | null = null;
    let cssLink: HTMLLinkElement | null = null;
    let utilsScript: HTMLScriptElement | null = null;
    let mainScript: HTMLScriptElement | null = null;

    async function inject() {
      const bridge = await fetchSessionBridgeOnce(auth.user!.access_token!);
      if (cleanedUp.current) return;

      const csrfToken = bridge.apiCsrfToken ?? '';

      // Guard against StrictMode double-mount
      const existing = document.getElementById('clinical-copilot-root');
      if (existing) {
        // Widget already exists — reinit with current patient
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        const copilot = (window as any).ClinicalCopilot;
        if (copilot?.reinit) {
          copilot.reinit(pid, csrfToken);
        } else {
          existing.dataset.pid = pid;
          existing.dataset.apiCsrf = csrfToken;
        }
        return;
      }

      // Create root div
      rootEl = document.createElement('div');
      rootEl.id = 'clinical-copilot-root';
      rootEl.dataset.pid = pid;
      rootEl.dataset.apiCsrf = csrfToken;
      rootEl.dataset.webRoot = '';
      document.body.appendChild(rootEl);

      // Inject CSS
      cssLink = document.createElement('link');
      cssLink.id = 'clinical-copilot-css';
      cssLink.rel = 'stylesheet';
      cssLink.href = `${MODULE_BASE}/css/copilot-chat.css`;
      document.head.appendChild(cssLink);

      // Inject utils script, then main script on load
      utilsScript = document.createElement('script');
      utilsScript.src = `${MODULE_BASE}/js/copilot-chat-utils.js`;
      utilsScript.onload = () => {
        if (cleanedUp.current) return;
        mainScript = document.createElement('script');
        mainScript.src = `${MODULE_BASE}/js/copilot-chat.js`;
        document.body.appendChild(mainScript);
      };
      utilsScript.onerror = () => {
        if (cleanedUp.current) return;
        mainScript = document.createElement('script');
        mainScript.src = `${MODULE_BASE}/js/copilot-chat.js`;
        document.body.appendChild(mainScript);
      };
      document.body.appendChild(utilsScript);
    }

    inject();

    return () => {
      cleanedUp.current = true;
      // Remove by ID to guarantee cleanup even if inject() took the early-return path
      document.getElementById('clinical-copilot-root')?.remove();
      document.getElementById('clinical-copilot-css')?.remove();
      rootEl = null;
      cssLink = null;
      if (utilsScript) { utilsScript.remove(); utilsScript = null; }
      if (mainScript) { mainScript.remove(); mainScript = null; }
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      delete (window as any).ClinicalCopilot;
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      delete (window as any).CopilotChatUtils;
    };
  }, [pid, auth.user?.access_token]);

  // This component renders nothing — the widget manages its own DOM on document.body.
  return null;
}
