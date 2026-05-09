import { useQuery } from '@tanstack/react-query';
import { fetchPrescriptions } from '../api/rest';

interface PrescriptionsCardProps {
  patientId: string;
}

export function PrescriptionsCard({ patientId }: PrescriptionsCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['prescriptions', patientId],
    queryFn: () => fetchPrescriptions(patientId),
  });

  const prescriptions = data?.data ?? [];
  const listTouched = prescriptions.length > 0;

  return (
    <section className="card">
      <div className="card-body p-1">
        <h6 className="card-title p-2 mb-0">Prescriptions</h6>

        {isLoading && (
          <div className="p-2 text-center">
            <div
              className="spinner-border spinner-border-sm"
              role="status"
            >
              <span className="visually-hidden">Loading...</span>
            </div>
          </div>
        )}

        {isError && (
          <div className="p-2 text-danger">
            Failed to load prescriptions.
          </div>
        )}

        {!isLoading && !isError && prescriptions.length === 0 && (
          <div className="p-2 text-muted">
            {listTouched ? 'None' : 'Nothing Recorded'}
          </div>
        )}

        {!isLoading && !isError && prescriptions.length > 0 && (
          <div className="list-group list-group-flush">
            {prescriptions.map((rx) => (
              <div
                key={rx.id}
                className="list-group-item p-0 pl-1"
              >
                <span className="font-weight-normal">{rx.drug}</span>
                {rx.dosage && (
                  <>
                    {' '}
                    <span>{rx.dosage}</span>
                  </>
                )}
                {rx.date_added && (
                  <>
                    {' '}
                    <small className="text-muted">{rx.date_added}</small>
                  </>
                )}
              </div>
            ))}
          </div>
        )}
      </div>
    </section>
  );
}
