import { ApiRequestError, fhirFetch } from './client';

/** Minimal FHIR types used by the dashboard. */

export interface FhirHumanName {
  use?: string;
  text?: string;
  family?: string;
  given?: string[];
}

export interface FhirIdentifier {
  system?: string;
  value?: string;
  type?: {
    coding?: Array<{ system?: string; code?: string }>;
  };
}

export interface FhirPatient {
  resourceType: 'Patient';
  id: string;
  active?: boolean;
  name?: FhirHumanName[];
  birthDate?: string;
  gender?: string;
  identifier?: FhirIdentifier[];
}

export interface FhirBundle<T> {
  resourceType: 'Bundle';
  type: string;
  total?: number;
  entry?: Array<{ resource: T }>;
}

export interface FhirAllergyIntolerance {
  resourceType: 'AllergyIntolerance';
  id: string;
  meta?: { lastUpdated?: string; versionId?: string };
  text?: { status?: string; div?: string };
  code?: { text?: string; coding?: Array<{ system?: string; code?: string; display?: string }> };
  clinicalStatus?: { coding?: Array<{ code?: string }> };
  verificationStatus?: { coding?: Array<{ system?: string; code?: string; display?: string }> };
  category?: string[];
  criticality?: string;
  onsetDateTime?: string;
  reaction?: Array<{
    severity?: string;
    manifestation?: Array<{ text?: string; coding?: Array<{ display?: string }> }>;
  }>;
}

export interface FhirCondition {
  resourceType: 'Condition';
  id: string;
  meta?: { lastUpdated?: string; versionId?: string };
  code?: { text?: string; coding?: Array<{ system?: string; code?: string; display?: string }> };
  clinicalStatus?: { coding?: Array<{ code?: string }> };
  verificationStatus?: { coding?: Array<{ system?: string; code?: string; display?: string }> };
  onsetDateTime?: string;
  note?: Array<{ text?: string }>;
}

// ---- Helper functions ----

export async function fetchPatient(id: string): Promise<FhirPatient> {
  const response = await fhirFetch(`/Patient/${id}`);
  return response.json() as Promise<FhirPatient>;
}

export async function searchPatients(
  name: string,
): Promise<FhirBundle<FhirPatient>> {
  const response = await fhirFetch(
    `/Patient?name=${encodeURIComponent(name)}`,
  );
  return response.json() as Promise<FhirBundle<FhirPatient>>;
}

/** Max patients to load in one request for the directory list (FHIR `_count`). */
export const PATIENT_LIST_PAGE_SIZE = 500;

/**
 * Paged patient directory: OpenEMR allows `GET /Patient` with only `_count` / `_offset` / `_sort`
 * (no `name` filter required).
 */
export async function fetchPatientsList(options?: {
  count?: number;
  offset?: number;
  sort?: string;
}): Promise<FhirBundle<FhirPatient>> {
  const count = options?.count ?? PATIENT_LIST_PAGE_SIZE;
  const offset = options?.offset ?? 0;
  const sort = options?.sort ?? 'family';
  const params = new URLSearchParams({
    _count: String(count),
    _offset: String(offset),
    _sort: sort,
  });
  try {
    const response = await fhirFetch(`/Patient?${params.toString()}`);
    return response.json() as Promise<FhirBundle<FhirPatient>>;
  } catch (e) {
    if (e instanceof ApiRequestError && e.status === 400) {
      params.delete('_sort');
      const response = await fhirFetch(`/Patient?${params.toString()}`);
      return response.json() as Promise<FhirBundle<FhirPatient>>;
    }
    throw e;
  }
}

export async function fetchAllergyIntolerances(
  patientId: string,
): Promise<FhirBundle<FhirAllergyIntolerance>> {
  const response = await fhirFetch(
    `/AllergyIntolerance?patient=${patientId}`,
  );
  return response.json() as Promise<FhirBundle<FhirAllergyIntolerance>>;
}

export async function fetchConditions(
  patientId: string,
): Promise<FhirBundle<FhirCondition>> {
  const response = await fhirFetch(`/Condition?patient=${patientId}`);
  return response.json() as Promise<FhirBundle<FhirCondition>>;
}

export interface FhirCareTeam {
  resourceType: 'CareTeam';
  id: string;
  status?: string;
  name?: string;
  participant?: Array<{
    role?: Array<{ text?: string; coding?: Array<{ display?: string }> }>;
    member?: { reference?: string; display?: string };
  }>;
}

export interface FhirPractitioner {
  resourceType: 'Practitioner';
  id: string;
  name?: Array<{ text?: string; family?: string; given?: string[] }>;
}

export interface FhirEncounter {
  resourceType: 'Encounter';
  id: string;
  status?: string;
  type?: Array<{ text?: string; coding?: Array<{ display?: string }> }>;
  period?: { start?: string; end?: string };
  reasonCode?: Array<{ text?: string }>;
}

export async function fetchCareTeams(
  patientId: string,
): Promise<FhirBundle<FhirCareTeam>> {
  const response = await fhirFetch(`/CareTeam?patient=${patientId}`);
  return response.json() as Promise<FhirBundle<FhirCareTeam>>;
}

export async function fetchPractitioner(
  id: string,
): Promise<FhirPractitioner> {
  const response = await fhirFetch(`/Practitioner/${id}`);
  return response.json() as Promise<FhirPractitioner>;
}

export async function fetchEncounters(
  patientId: string,
): Promise<FhirBundle<FhirEncounter>> {
  const response = await fhirFetch(`/Encounter?patient=${patientId}`);
  return response.json() as Promise<FhirBundle<FhirEncounter>>;
}

export interface FhirMedicationRequest {
  resourceType: 'MedicationRequest';
  id: string;
  status?: string;
  intent?: string;
  meta?: { lastUpdated?: string; versionId?: string };
  medicationCodeableConcept?: { text?: string; coding?: Array<{ system?: string; code?: string; display?: string }> };
  medicationReference?: { reference?: string; display?: string };
  dosageInstruction?: Array<{ text?: string }>;
  dispenseRequest?: {
    quantity?: { value?: number; unit?: string };
    numberOfRepeatsAllowed?: number;
  };
  authoredOn?: string;
  category?: Array<{ coding?: Array<{ code?: string }> }>;
  note?: Array<{ text?: string }>;
}

export async function fetchMedicationRequests(
  patientId: string,
): Promise<FhirBundle<FhirMedicationRequest>> {
  const response = await fhirFetch(`/MedicationRequest?patient=${patientId}`);
  return response.json() as Promise<FhirBundle<FhirMedicationRequest>>;
}

export interface FhirObservation {
  resourceType: 'Observation';
  id: string;
  status?: string;
  code?: { text?: string; coding?: Array<{ system?: string; code?: string; display?: string }> };
  effectiveDateTime?: string;
  effectivePeriod?: { start?: string; end?: string };
  valueQuantity?: { value?: number; unit?: string };
  valueString?: string;
  /** Panel observation that only links other Observation resources via hasMember */
  hasMember?: Array<{ reference?: string; display?: string }>;
  component?: Array<{
    code?: { text?: string; coding?: Array<{ code?: string; display?: string }> };
    valueQuantity?: { value?: number; unit?: string };
  }>;
}

export async function fetchVitals(
  patientId: string,
): Promise<FhirBundle<FhirObservation>> {
  const patient = encodeURIComponent(patientId);
  const withSort = `/Observation?patient=${patient}&category=vital-signs&_sort=-date&_count=100`;
  const withoutSort = `/Observation?patient=${patient}&category=vital-signs&_count=100`;

  try {
    const response = await fhirFetch(withSort);
    return response.json() as Promise<FhirBundle<FhirObservation>>;
  } catch (e) {
    if (e instanceof ApiRequestError && e.status === 400) {
      const response = await fhirFetch(withoutSort);
      return response.json() as Promise<FhirBundle<FhirObservation>>;
    }
    throw e;
  }
}

// ---- Display helpers ----

export function formatPatientName(patient: FhirPatient): string {
  const name = patient.name?.[0];
  if (!name) {
    return 'Unknown';
  }
  if (name.text) {
    return name.text;
  }
  const given = name.given?.join(' ') ?? '';
  const family = name.family ?? '';
  if (family && given) {
    return `${given} ${family}`;
  }
  return family || given || 'Unknown';
}

export function extractMrn(patient: FhirPatient): string | undefined {
  for (const id of patient.identifier ?? []) {
    const code = id.type?.coding?.[0]?.code;
    if (code === 'MR') {
      return id.value;
    }
    if (id.system?.includes('urn:oid')) {
      return id.value;
    }
  }
  return patient.identifier?.[0]?.value;
}
