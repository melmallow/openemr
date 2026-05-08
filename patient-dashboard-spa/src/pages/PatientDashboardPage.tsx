import { useParams } from 'react-router-dom';
import { PatientProvider } from '../context/PatientContext';
import { PatientHeader } from '../components/PatientHeader';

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
            <section className="card">
              <div className="card-body p-1">
                <h6 className="card-title p-2 mb-0">Allergies</h6>
                <div className="card-text p-2 text-muted">
                  Coming soon...
                </div>
              </div>
            </section>
          </div>
          <div className="col-md-6 mb-3">
            <section className="card">
              <div className="card-body p-1">
                <h6 className="card-title p-2 mb-0">Problem List</h6>
                <div className="card-text p-2 text-muted">
                  Coming soon...
                </div>
              </div>
            </section>
          </div>
          <div className="col-md-6 mb-3">
            <section className="card">
              <div className="card-body p-1">
                <h6 className="card-title p-2 mb-0">Medications</h6>
                <div className="card-text p-2 text-muted">
                  Coming soon...
                </div>
              </div>
            </section>
          </div>
          <div className="col-md-6 mb-3">
            <section className="card">
              <div className="card-body p-1">
                <h6 className="card-title p-2 mb-0">Prescriptions</h6>
                <div className="card-text p-2 text-muted">
                  Coming soon...
                </div>
              </div>
            </section>
          </div>
          <div className="col-md-6 mb-3">
            <section className="card">
              <div className="card-body p-1">
                <h6 className="card-title p-2 mb-0">Care Team</h6>
                <div className="card-text p-2 text-muted">
                  Coming soon...
                </div>
              </div>
            </section>
          </div>
          <div className="col-md-6 mb-3">
            <section className="card">
              <div className="card-body p-1">
                <h6 className="card-title p-2 mb-0">Encounter History</h6>
                <div className="card-text p-2 text-muted">
                  Coming soon...
                </div>
              </div>
            </section>
          </div>
        </div>
      </div>
    </PatientProvider>
  );
}
