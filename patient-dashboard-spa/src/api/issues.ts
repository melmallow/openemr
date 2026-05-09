import {
  fetchAllergyIntolerances,
  fetchConditions,
  fetchMedicationRequests,
  type FhirAllergyIntolerance,
  type FhirCondition,
  type FhirMedicationRequest,
} from './fhir';

export interface Issue {
  id: string;
  title: string;
  type: string;
  severity_al?: string;
  reaction?: string;
  occurrence?: string;
  activity: number;
  modifydate?: string;
  begdate?: string;
  verification?: string;
  comments?: string;
  codeInfo?: string;
}

function extractTextFromDiv(div?: string): string | undefined {
  if (!div) return undefined;
  return div.replace(/<[^>]*>/g, '').trim() || undefined;
}

function getCodeDisplay(code?: { text?: string; coding?: Array<{ system?: string; code?: string; display?: string }> }, textDiv?: string): string {
  const coding = code?.coding?.[0];
  const isRealCode = coding?.system !== 'http://terminology.hl7.org/CodeSystem/data-absent-reason';
  if (isRealCode && coding?.display) {
    return coding.display;
  }
  return code?.text ?? extractTextFromDiv(textDiv) ?? 'Unknown';
}

function capitalize(s: string): string {
  return s.charAt(0).toUpperCase() + s.slice(1);
}

function mapAllergy(r: FhirAllergyIntolerance): Issue {
  const status = r.clinicalStatus?.coding?.[0]?.code;
  const reactionSeverity = r.reaction?.[0]?.severity;
  let severity: string | undefined;
  if (reactionSeverity) {
    severity = capitalize(reactionSeverity);
  } else if (r.criticality) {
    switch (r.criticality.toLowerCase()) {
      case 'high': severity = 'Severe'; break;
      case 'low': severity = 'Mild'; break;
      case 'unable-to-assess': severity = 'Moderate'; break;
      default: severity = capitalize(r.criticality);
    }
  }
  const verificationCode = r.verificationStatus?.coding?.[0]?.code;
  const verificationDisplay = r.verificationStatus?.coding?.[0]?.display;

  return {
    id: r.id,
    title: getCodeDisplay(r.code, r.text?.div),
    type: 'allergy',
    severity_al: severity,
    reaction: (r.reaction ?? [])
      .flatMap((rx) => rx.manifestation ?? [])
      .map((m) => m.text ?? m.coding?.[0]?.display)
      .filter(Boolean)
      .join(', ') || undefined,
    activity: status === 'active' ? 1 : 0,
    modifydate: r.meta?.lastUpdated,
    begdate: r.onsetDateTime,
    verification: verificationDisplay ?? verificationCode,
  };
}

function getCodeInfo(coding?: Array<{ system?: string; code?: string; display?: string }>): string | undefined {
  const entry = coding?.[0];
  if (!entry?.system || !entry?.code) return undefined;
  if (entry.system === 'http://terminology.hl7.org/CodeSystem/data-absent-reason') return undefined;
  if (entry.system.includes('icd10') || entry.system.includes('ICD10')) {
    return `ICD10:${entry.code}`;
  }
  if (entry.system.includes('rxnorm') || entry.system.includes('RXNORM')) {
    return `RXNORM:${entry.code}`;
  }
  if (entry.system.includes('snomed') || entry.system.includes('SNOMED')) {
    return `SNOMED:${entry.code}`;
  }
  return `${entry.code}`;
}

function mapCondition(r: FhirCondition): Issue {
  const status = r.clinicalStatus?.coding?.[0]?.code;
  const verificationCode = r.verificationStatus?.coding?.[0]?.code;
  const verificationDisplay = r.verificationStatus?.coding?.[0]?.display;
  const comments = r.note?.map((n) => n.text).filter(Boolean).join('; ') || undefined;
  return {
    id: r.id,
    title: getCodeDisplay(r.code),
    type: 'medical_problem',
    activity: status === 'active' ? 1 : 0,
    modifydate: r.meta?.lastUpdated,
    begdate: r.onsetDateTime,
    verification: verificationDisplay ?? verificationCode,
    comments,
    codeInfo: getCodeInfo(r.code?.coding),
  };
}

function mapMedication(r: FhirMedicationRequest): Issue {
  const comments = r.note?.map((n) => n.text).filter(Boolean).join('; ') || undefined;
  return {
    id: r.id,
    title: r.medicationCodeableConcept?.text
      ?? r.medicationCodeableConcept?.coding?.[0]?.display
      ?? r.medicationReference?.display
      ?? 'Unknown',
    type: 'medication',
    activity: r.status === 'active' ? 1 : 0,
    modifydate: r.meta?.lastUpdated,
    begdate: r.authoredOn,
    occurrence: r.authoredOn,
    comments,
    codeInfo: getCodeInfo(r.medicationCodeableConcept?.coding),
  };
}

export async function fetchIssues(patientId: string): Promise<{ data: Issue[] }> {
  const [allergies, conditions, medications] = await Promise.all([
    fetchAllergyIntolerances(patientId),
    fetchConditions(patientId),
    fetchMedicationRequests(patientId),
  ]);

  const all: Issue[] = [
    ...(allergies.entry ?? []).map((e) => mapAllergy(e.resource)),
    ...(conditions.entry ?? []).map((e) => mapCondition(e.resource)),
    ...(medications.entry ?? []).map((e) => mapMedication(e.resource)),
  ];

  // Deduplicate by type + normalized title (seed data creates entries in
  // both the prescriptions and lists tables, producing near-duplicate
  // MedicationRequest resources like "Warfarin 5mg tablet" and "Warfarin 5mg").
  const seen = new Set<string>();
  const data = all.filter((issue) => {
    const key = `${issue.type}:${issue.title.toLowerCase().replace(/\s*tablet\s*/g, '')}`;
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });

  return { data };
}
