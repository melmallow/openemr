import { WebStorageStateStore } from 'oidc-client-ts';
import type { UserManagerSettings } from 'oidc-client-ts';

const SCOPES =
  'openid fhirUser offline_access api:fhir api:oemr user/Patient.rs user/AllergyIntolerance.rs user/Condition.rs user/MedicationRequest.rs user/CareTeam.rs user/Encounter.rs user/Practitioner.rs user/Observation.rs user/history.rs';

/**
 * Detect the SPA's base path at runtime by finding "/patient-dashboard" in the
 * current URL pathname.  This accounts for an OpenEMR webroot prefix that varies
 * between environments (e.g. "/openemr/patient-dashboard" in Docker,
 * "/patient-dashboard" on Railway).
 *
 * Returns the base path WITHOUT a trailing slash, e.g. "/openemr/patient-dashboard"
 * or "/patient-dashboard".  Returns `null` when the marker is not in the URL
 * (standalone dev-server mode).
 */
export function detectBasePath(): string | null {
  if (typeof window === 'undefined') return null;
  const idx = window.location.pathname.indexOf('/patient-dashboard');
  if (idx === -1) return null;
  return window.location.pathname.slice(0, idx) + '/patient-dashboard';
}

/**
 * Returns true when the SPA is loaded inside the OpenEMR legacy frame
 * (i.e. served under …/patient-dashboard/).
 */
export function isEmbeddedMode(): boolean {
  return detectBasePath() !== null;
}

/**
 * Issuer URL for OIDC metadata + token endpoint.
 * When unset, use same-origin `/oauth2/default` so Vite proxies to OpenEMR (avoids browser CORS during dev).
 */
function resolveIssuer(): string {
  const fromEnv = import.meta.env.VITE_OIDC_ISSUER?.trim();
  if (fromEnv) {
    return fromEnv;
  }
  if (typeof window !== 'undefined') {
    return `${window.location.origin}/oauth2/default`;
  }
  return 'https://localhost:9300/oauth2/default';
}

/**
 * FHIR base URL used as the `aud` parameter in SMART launch authorize requests.
 * Must match one of the audience values OpenEMR's OAuth server expects.
 */
export function getFhirAudience(): string {
  const origin =
    typeof window !== 'undefined' ? window.location.origin : 'https://localhost:9300';
  return `${origin}/apis/default/fhir`;
}

export function createUserManagerSettings(): UserManagerSettings {
  const redirectOrigin =
    typeof window !== 'undefined' ? window.location.origin : 'http://localhost:5173';

  const basePath = detectBasePath();
  if (basePath !== null) {
    const clientId =
      (import.meta.env.VITE_OIDC_EMBEDDED_CLIENT_ID as string | undefined) ??
      (import.meta.env.VITE_OIDC_CLIENT_ID as string);

    return {
      authority: resolveIssuer(),
      client_id: clientId,
      redirect_uri: `${redirectOrigin}${basePath}/callback`,
      response_type: 'code',
      scope: SCOPES,
      automaticSilentRenew: true,
      userStore: new WebStorageStateStore({ store: window.sessionStorage }),
    };
  }

  return {
    authority: resolveIssuer(),
    client_id: import.meta.env.VITE_OIDC_CLIENT_ID as string,
    redirect_uri: `${redirectOrigin}/callback`,
    response_type: 'code',
    scope: SCOPES,
    automaticSilentRenew: true,
    userStore: new WebStorageStateStore({ store: window.sessionStorage }),
  };
}
