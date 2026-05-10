import { useQuery } from '@tanstack/react-query';
import { fetchPatient, formatPatientName, extractMrn } from '../api/fhir';

interface PatientHeaderProps {
  patientId: string;
}

function calcAge(iso: string): number {
  const birth = new Date(iso + 'T00:00:00');
  const today = new Date();
  let age = today.getFullYear() - birth.getFullYear();
  const m = today.getMonth() - birth.getMonth();
  if (m < 0 || (m === 0 && today.getDate() < birth.getDate())) {
    age--;
  }
  return age;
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
      <div className="bg-white border-bottom sticky-top p-2">
        <div className="container-fluid d-flex align-items-center">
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
      <div className="bg-white border-bottom sticky-top p-2">
        <div className="container-fluid">
          <span className="text-danger">Failed to load patient data.</span>
        </div>
      </div>
    );
  }

  const mrn = extractMrn(patient);

  return (
    <div className="bg-white sticky-top" style={{ padding: '14px 24px 14px 12px' }}>
      <div className="d-flex align-items-start justify-content-between">

        {/* Left: avatar + name + demographics */}
        <div className="d-flex align-items-center gap-2">
          {/* Patient picture */}
          <img
            src="/public/images/patient-picture-default.png"
            alt="Patient"
            className="img-thumbnail"
            style={{ height: 75, width: 75, objectFit: 'cover', flexShrink: 0 }}
          />

          {/* Name + demographics */}
          <div>
            <div className="d-flex align-items-baseline gap-1">
              <span
                style={{
                  color: '#1d4ed8',
                  fontWeight: 500,
                  fontSize: '1.75rem',
                  lineHeight: 1.2,
                }}
              >
                {formatPatientName(patient)}
              </span>
              {mrn && (
                <span className="text-muted" style={{ fontSize: '1.5rem' }}>
                  ({mrn})
                </span>
              )}
              {/* Close patient context button */}
              <span
                className="text-muted ms-1"
                style={{ cursor: 'pointer', fontSize: '1.5rem' }}
                title="Close patient"
              >
                ×
              </span>
            </div>
            <div style={{ fontSize: '1rem', color: '#111827' }}>
              DOB: {patient.birthDate ?? 'Unknown'}
              {patient.birthDate && <> Age: {calcAge(patient.birthDate)}</>}
              {' | '}Sex: {patient.gender ? patient.gender.charAt(0).toUpperCase() + patient.gender.slice(1) : 'Unknown'}
              {' | '}Status: <span style={{ color: patient.active === false ? '#dc3545' : '#198754', fontWeight: 500 }}>
                {patient.active === false ? 'Inactive' : 'Active'}
              </span>
            </div>
          </div>
        </div>

        {/* Right: encounter controls */}
        <div className="d-flex flex-column align-items-end gap-1" style={{ fontSize: '0.85rem', marginTop: '16px' }}>
          <div className="d-flex gap-1">
            <button
              className="btn btn-sm btn-outline-secondary d-flex align-items-center gap-1"
              style={{ fontSize: '0.8rem', padding: '2px 8px' }}
              title="Select Encounter"
            >
              <i className="fas fa-history fa-xs"></i>
              Select Encounter (5)
              <i className="fas fa-caret-down fa-xs ms-1"></i>
            </button>
            <button
              className="btn btn-sm btn-outline-secondary"
              style={{ fontSize: '0.8rem', padding: '2px 6px' }}
              title="New encounter"
            >
              +
            </button>
          </div>
          <span className="text-muted">Open Encounter: None</span>
        </div>
      </div>
    </div>
  );
}
