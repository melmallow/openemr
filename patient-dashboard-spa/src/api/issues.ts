import { restFetch } from './client';

export interface Issue {
  id: number;
  title: string;
  type: string;
  subtype?: string;
  diagnosis?: string;
  begdate?: string;
  enddate?: string;
  occurrence?: string;
  outcome?: string;
  severity_al?: string;
  reaction?: string;
  comments?: string;
  activity?: number;
  modifydate?: string;
}

interface IssuesResponse {
  validationErrors: string[];
  internalErrors: string[];
  data: Issue[];
}

export async function fetchIssues(patientId: string): Promise<IssuesResponse> {
  const response = await restFetch(`/patient/${patientId}/issue`);
  return response.json() as Promise<IssuesResponse>;
}
