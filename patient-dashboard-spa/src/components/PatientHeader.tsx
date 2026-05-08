import { useQuery } from '@tanstack/react-query';
import { fetchPatient, formatPatientName, extractMrn } from '../api/fhir';

interface PatientHeaderProps {
  patientId: string;
}

function formatDate(iso: string): string {
  const date = new Date(iso + 'T00:00:00');
  return date.toLocaleDateString('en-US', {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
  });
}

export function PatientHeader({ patientId }: PatientHeaderProps) {
  const {
    data: patient,
    isLoading,
    isError,
  } = useQuery({
    queryKey: ['patient', patientId],
    queryFn: () => fetchPatient(patientId),
  });

  if (isLoading) {
    return (
      <div className="bg-light border-bottom sticky-top p-2">
        <div className="container d-flex align-items-center">
          <div className="spinner-border spinner-border-sm me-2" role="status">
            <span className="visually-hidden">Loading...</span>
          </div>
          Loading patient...
        </div>
      </div>
    );
  }

  if (isError || !patient) {
    return (
      <div className="bg-light border-bottom sticky-top p-2">
        <div className="container">
          <span className="text-danger">Failed to load patient data.</span>
        </div>
      </div>
    );
  }

  const mrn = extractMrn(patient);

  return (
    <div className="bg-light border-bottom sticky-top p-2">
      <div className="container d-flex flex-wrap align-items-center gap-3">
        <h5 className="mb-0 me-2">{formatPatientName(patient)}</h5>

        {patient.birthDate && (
          <span className="text-muted">
            <strong>DOB:</strong> {formatDate(patient.birthDate)}
          </span>
        )}

        {patient.gender && (
          <span className="text-muted">
            <strong>Sex:</strong> {patient.gender}
          </span>
        )}

        {mrn && (
          <span className="text-muted">
            <strong>MRN:</strong> {mrn}
          </span>
        )}

        <span
          className={`badge ${patient.active !== false ? 'bg-success' : 'bg-danger'}`}
        >
          {patient.active !== false ? 'Active' : 'Inactive'}
        </span>
      </div>
    </div>
  );
}
