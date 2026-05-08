const FHIR_BASE = import.meta.env.VITE_FHIR_BASE;
const REST_BASE = import.meta.env.VITE_REST_BASE;

let _getToken: (() => string | undefined) | null = null;

/**
 * Register the token accessor so the API client can attach
 * Authorization headers. Called once from App.tsx.
 */
export function setTokenAccessor(accessor: () => string | undefined): void {
  _getToken = accessor;
}

async function apiFetch(base: string, path: string, init?: RequestInit): Promise<Response> {
  const token = _getToken?.();
  const headers = new Headers(init?.headers);

  if (token) {
    headers.set('Authorization', `Bearer ${token}`);
  }

  headers.set('Accept', 'application/json');

  const response = await fetch(`${base}${path}`, {
    ...init,
    headers,
  });

  if (!response.ok) {
    throw new Error(`API request failed: ${response.status} ${response.statusText}`);
  }

  return response;
}

export async function fhirFetch(path: string, init?: RequestInit): Promise<Response> {
  return apiFetch(FHIR_BASE, path, init);
}

export async function restFetch(path: string, init?: RequestInit): Promise<Response> {
  return apiFetch(REST_BASE, path, init);
}
