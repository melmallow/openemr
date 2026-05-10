import { WebStorageStateStore } from 'oidc-client-ts';
import type { UserManagerSettings } from 'oidc-client-ts';

const SCOPES =
  'openid fhirUser offline_access api:fhir api:oemr user/Patient.rs user/AllergyIntolerance.rs user/Condition.rs user/MedicationRequest.rs user/CareTeam.rs user/Encounter.rs user/Practitioner.rs user/Observation.rs';

/**
 * Returns true when the SPA is loaded inside the OpenEMR legacy frame
 * (i.e. served under /patient-dashboard/).
 */
export function isEmbeddedMode(): boolean {
  return (
    typeof window !== 'undefined' &&
    window.location.pathname.startsWith('/patient-dashboard/')
  );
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

export function createUserManagerSettings(): UserManagerSettings {
  const redirectOrigin =
    typeof window !== 'undefined' ? window.location.origin : 'http://localhost:5173';

  if (isEmbeddedMode()) {
    const clientId =
      (import.meta.env.VITE_OIDC_EMBEDDED_CLIENT_ID as string | undefined) ??
      (import.meta.env.VITE_OIDC_CLIENT_ID as string);

    return {
      authority: resolveIssuer(),
      client_id: clientId,
      redirect_uri: `${redirectOrigin}/patient-dashboard/callback`,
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
