import { userManager } from '../auth/userManager';

const FHIR_BASE = import.meta.env.VITE_FHIR_BASE;
const REST_BASE = import.meta.env.VITE_REST_BASE;

let _getToken: (() => string | undefined) | null = null;

/** Failed REST/FHIR response with HTTP status and optional response body text. */
export class ApiRequestError extends Error {
  readonly status: number;

  readonly bodyText?: string;

  constructor(message: string, status: number, bodyText?: string) {
    super(message);
    this.name = 'ApiRequestError';
    this.status = status;
    this.bodyText = bodyText;
  }
}

function extractOperationOutcomeDiagnostics(bodyText: string): string | undefined {
  try {
    const parsed = JSON.parse(bodyText) as {
      resourceType?: string;
      issue?: Array<{ diagnostics?: string; details?: { text?: string } }>;
    };
    if (parsed.resourceType !== 'OperationOutcome' || !parsed.issue?.length) {
      return undefined;
    }
    const first = parsed.issue[0];
    return first.diagnostics ?? first.details?.text;
  } catch {
    return undefined;
  }
}

/**
 * Register the token accessor so the API client can attach
 * Authorization headers. Called once from App.tsx.
 */
export function setTokenAccessor(accessor: () => string | undefined): void {
  _getToken = accessor;
}

async function resolveAccessToken(): Promise<string | undefined> {
  const fromAccessor = _getToken?.();
  if (fromAccessor) {
    return fromAccessor;
  }
  // Child components' queries can run their fetch before the parent AppRoutes
  // useEffect runs (React runs effects inner-to-outer). Fall back to the same
  // UserManager instance so the first request still has a Bearer token.
  const user = await userManager.getUser();
  return user?.access_token;
}

async function apiFetch(base: string, path: string, init?: RequestInit): Promise<Response> {
  const token = await resolveAccessToken();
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
    const bodyText = await response.text();
    const diagnostics = extractOperationOutcomeDiagnostics(bodyText);
    const summary = `API request failed: ${response.status} ${response.statusText}`;
    throw new ApiRequestError(diagnostics ? `${summary}. ${diagnostics}` : summary, response.status, bodyText);
  }

  return response;
}

export async function fhirFetch(path: string, init?: RequestInit): Promise<Response> {
  return apiFetch(FHIR_BASE, path, init);
}

export async function restFetch(path: string, init?: RequestInit): Promise<Response> {
  return apiFetch(REST_BASE, path, init);
}
