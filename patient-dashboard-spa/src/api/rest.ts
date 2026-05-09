import { restFetch } from './client';

export interface RestApiResponse<T> {
  validationErrors: string[];
  internalErrors: string[];
  data: T[];
}

export interface Medication {
  id: string;
  title: string;
  drug_dosage_instructions?: string;
  list_option_title?: string;
  begdate?: string;
  enddate?: string;
}

export interface Prescription {
  id: string;
  drug: string;
  dosage?: string;
  date_added?: string;
  quantity?: string;
  refills?: string;
}

export async function fetchMedications(
  patientId: string,
): Promise<RestApiResponse<Medication>> {
  const response = await restFetch(`/patient/${patientId}/medication`);
  return response.json() as Promise<RestApiResponse<Medication>>;
}

export async function fetchPrescriptions(
  patientId: string,
): Promise<RestApiResponse<Prescription>> {
  const response = await restFetch(`/patient/${patientId}/prescription`);
  return response.json() as Promise<RestApiResponse<Prescription>>;
}
