import { useParams } from 'react-router-dom';
import { PatientProvider } from '../context/PatientContext';
import { PatientHeader } from '../components/PatientHeader';
import { AllergiesCard } from '../components/AllergiesCard';
import { ProblemListCard } from '../components/ProblemListCard';
import { MedicationsCard } from '../components/MedicationsCard';
import { PrescriptionsCard } from '../components/PrescriptionsCard';
import { CareTeamCard } from '../components/CareTeamCard';
import { EncounterHistoryCard } from '../components/EncounterHistoryCard';

export function PatientDashboardPage() {
  const { patientId } = useParams<{ patientId: string }>();

  if (!patientId) {
    return (
      <div className="container mt-4">
        <div className="alert alert-danger">No patient ID provided.</div>
      </div>
    );
  }

  return (
    <PatientProvider patientId={patientId}>
      <PatientHeader patientId={patientId} />
      <div className="container mt-4">
        <div className="row">
          <div className="col-md-6 mb-3">
            <AllergiesCard patientId={patientId} />
          </div>
          <div className="col-md-6 mb-3">
            <ProblemListCard patientId={patientId} />
          </div>
          <div className="col-md-6 mb-3">
            <MedicationsCard patientId={patientId} />
          </div>
          <div className="col-md-6 mb-3">
            <PrescriptionsCard patientId={patientId} />
          </div>
          <div className="col-md-6 mb-3">
            <CareTeamCard patientId={patientId} />
          </div>
          <div className="col-md-6 mb-3">
            <EncounterHistoryCard patientId={patientId} />
          </div>
        </div>
      </div>
    </PatientProvider>
  );
}
