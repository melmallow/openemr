/**
 * Coalesce concurrent session_bridge calls (same access token) into one HTTP request.
 * React Strict Mode double-mounts components and would otherwise fire duplicate POSTs,
 * which can stress legacy session/bootstrap code paths.
 */

type BridgeResult = { ok: boolean; status: number; bridgeError?: string; patientUuid?: string; pid?: string };

const inflightByToken = new Map<string, Promise<BridgeResult>>();

function buildSessionBridgeUrl(): string {
  const path = '/interface/session_bridge.php';
  const site = import.meta.env.VITE_OPENEMR_SITE_ID?.trim();
  if (!site) {
    return path;
  }
  return `${path}?site=${encodeURIComponent(site)}`;
}

function parseBridgeResponse(text: string): { status?: string; error?: string; patient_uuid?: string; pid?: string } | null {
  try {
    return JSON.parse(text) as { status?: string; error?: string; patient_uuid?: string; pid?: string };
  } catch {
    return null;
  }
}

export function fetchSessionBridgeOnce(accessToken: string): Promise<BridgeResult> {
  const existing = inflightByToken.get(accessToken);
  if (existing) {
    return existing;
  }

  const promise = fetch(buildSessionBridgeUrl(), {
    method: 'POST',
    credentials: 'include',
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      Authorization: `Bearer ${accessToken}`,
    },
    body: `token=${encodeURIComponent(accessToken)}`,
  })
    .then(async (res): Promise<BridgeResult> => {
      const text = await res.text().catch(() => '');
      const body = parseBridgeResponse(text);

      if (!res.ok) {
        return {
          ok: false,
          status: res.status,
          bridgeError: body?.error ?? `HTTP ${res.status}`,
        };
      }

      // Static hosts often serve index.html (200) for unknown paths — do not treat as success.
      if (body?.status === 'ok') {
        return { ok: true, status: res.status, patientUuid: body.patient_uuid, pid: body.pid };
      }

      return {
        ok: false,
        status: res.status,
        bridgeError:
          body?.error ??
          'Session bridge returned a non-JSON or unexpected body. Ensure /interface is routed to OpenEMR (dev: Vite proxy; prod: reverse-proxy), not the SPA.',
      };
    })
    .catch(() => ({ ok: false, status: 0 }))
    .finally(() => {
      inflightByToken.delete(accessToken);
    });

  inflightByToken.set(accessToken, promise);
  return promise;
}
