import { useQuery } from '@tanstack/react-query';
import { fetchMedications } from '../api/rest';

interface MedicationsCardProps {
  patientId: string;
}

export function MedicationsCard({ patientId }: MedicationsCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['medications', patientId],
    queryFn: () => fetchMedications(patientId),
  });

  const medications = data?.data ?? [];
  const listTouched = medications.length > 0;

  return (
    <section className="card">
      <div className="card-body p-1">
        <h6 className="card-title p-2 mb-0">Medications</h6>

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
            Failed to load medications.
          </div>
        )}

        {!isLoading && !isError && medications.length === 0 && (
          <div className="p-2 text-muted">
            {listTouched ? 'None' : 'Nothing Recorded'}
          </div>
        )}

        {!isLoading && !isError && medications.length > 0 && (
          <div className="list-group list-group-flush">
            {medications.map((medication) => (
              <div
                key={medication.id}
                className="list-group-item p-0 pl-1"
              >
                <span className="font-weight-normal">
                  {medication.title}
                </span>
                {medication.drug_dosage_instructions && (
                  <>
                    {' '}
                    <span>{medication.drug_dosage_instructions}</span>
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
