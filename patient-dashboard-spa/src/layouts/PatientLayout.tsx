import { Outlet, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { PatientProvider } from '../context/PatientContext';
import { PatientHeader } from '../components/PatientHeader';
import { FrameTabBar } from '../components/FrameTabBar';
import { SubNav } from '../components/SubNav';
import { fetchPatient, formatPatientName } from '../api/fhir';

export function PatientLayout() {
  const { patientId } = useParams<{ patientId: string }>();

  const { data: patient } = useQuery({
    queryKey: ['patient', patientId ?? ''],
    queryFn: () => fetchPatient(patientId!),
    enabled: !!patientId,
  });

  if (!patientId) {
    return (
      <div className="container mt-4">
        <div className="alert alert-danger">No patient ID provided.</div>
      </div>
    );
  }

  const patientName = patient ? formatPatientName(patient) : '';

  return (
    <PatientProvider patientId={patientId}>
      <PatientHeader patientId={patientId} />
      <FrameTabBar />
      {patientName && (
        <div
          className="bg-white border-bottom px-3 py-2"
          style={{ fontSize: '0.95rem' }}
        >
          <div className="d-flex justify-content-between align-items-center">
            <span style={{ fontWeight: 400 }}>
              Medical Record Dashboard - {patientName}
            </span>
            <div className="d-flex gap-3" style={{ color: '#888' }}>
              <i
                className="fas fa-expand"
                style={{ cursor: 'pointer' }}
                title="Expand"
              />
              <i
                className="fas fa-question-circle"
                style={{ cursor: 'pointer' }}
                title="Help"
              />
            </div>
          </div>
        </div>
      )}
      <SubNav />
      <Outlet />
    </PatientProvider>
  );
}
