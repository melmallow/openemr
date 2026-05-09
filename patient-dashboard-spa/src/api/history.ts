import { restFetch } from './client';

export interface PatientHistory {
  id?: string;
  tobacco?: string;
  alcohol?: string;
  recreational_drugs?: string;
  exercise_patterns?: string;
  hazardous_activities?: string;
  sleep_patterns?: string;
  seatbelt_use?: string;
  counseling?: string;
  diet?: string;
  coffee?: string;
  history_father?: string;
  history_mother?: string;
  history_siblings?: string;
  history_offspring?: string;
  history_spouse?: string;
  relatives_cancer?: string;
  relatives_tuberculosis?: string;
  relatives_diabetes?: string;
  relatives_high_blood_pressure?: string;
  relatives_heart_problems?: string;
  relatives_stroke?: string;
  relatives_epilepsy?: string;
  relatives_mental_illness?: string;
  relatives_suicide?: string;
  [key: string]: string | undefined;
}

interface HistoryResponse {
  validationErrors: string[];
  internalErrors: string[];
  data: PatientHistory[];
}

export async function fetchPatientHistory(patientId: string): Promise<HistoryResponse> {
  const response = await restFetch(`/patient/${patientId}/history`);
  return response.json() as Promise<HistoryResponse>;
}
