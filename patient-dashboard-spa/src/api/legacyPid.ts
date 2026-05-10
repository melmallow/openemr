import { fetchSessionBridgeOnce } from '../auth/sessionBridgeFlight';

interface LegacyPidResponse {
  pid?: string;
  error?: string;
}

function parseJson(text: string): LegacyPidResponse | null {
  try {
    return JSON.parse(text) as LegacyPidResponse;
  } catch {
    return null;
  }
}

/**
 * Legacy PHP URLs expect OpenEMR numeric `pid`. FHIR (and this SPA's routes) use Patient.uuid as `id`.
 *
 * Uses the PHP session cookie (via session_bridge) and `/interface/spa_legacy_pid.php` instead of
 * standard REST `/api/patient`, which often returns 403 for SMART OAuth tokens that only carry FHIR scopes.
 */
export async function resolveLegacyPid(patientRouteId: string, accessToken: string): Promise<string> {
  if (/^\d+$/.test(patientRouteId)) {
    return patientRouteId;
  }

  const bridge = await fetchSessionBridgeOnce(accessToken);
  if (!bridge.ok) {
    throw new Error(
      bridge.bridgeError
        ? `Session not ready (${bridge.bridgeError})`
        : `Session not ready (HTTP ${bridge.status})`,
    );
  }

  const res = await fetch(
    `/interface/spa_legacy_pid.php?uuid=${encodeURIComponent(patientRouteId)}`,
    { credentials: 'include' },
  );
  const text = await res.text();
  const body = parseJson(text);

  if (!res.ok) {
    throw new Error(body?.error ?? `Legacy pid lookup failed (HTTP ${res.status})`);
  }

  if (!body?.pid || String(body.pid).trim() === '') {
    throw new Error(body?.error ?? 'Could not resolve legacy patient id');
  }

  return String(body.pid);
}
