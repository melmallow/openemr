import { useQuery } from '@tanstack/react-query';
import {
  fetchAllergyIntolerances,
  type FhirAllergyIntolerance,
} from '../api/fhir';

interface AllergiesCardProps {
  patientId: string;
}

function getAllergyDisplay(allergy: FhirAllergyIntolerance): string {
  return (
    allergy.code?.coding?.[0]?.display ?? allergy.code?.text ?? 'Unknown'
  );
}

function getSeverityDisplay(
  allergy: FhirAllergyIntolerance,
): string | undefined {
  return allergy.criticality;
}

function isSeveritySevere(criticality: string): boolean {
  const severe = ['high', 'severe', 'life-threatening', 'fatal'];
  return severe.includes(criticality.toLowerCase());
}

function getReactionDisplay(
  allergy: FhirAllergyIntolerance,
): string | undefined {
  return allergy.reaction?.[0]?.manifestation?.[0]?.coding?.[0]?.display;
}

export function AllergiesCard({ patientId }: AllergiesCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['allergies', patientId],
    queryFn: () => fetchAllergyIntolerances(patientId),
  });

  const allergies = data?.entry?.map((e) => e.resource) ?? [];

  return (
    <section className="card">
      <div className="card-body p-1">
        <h6 className="card-title p-2 mb-0">Allergies</h6>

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
            Failed to load allergies.
          </div>
        )}

        {!isLoading && !isError && allergies.length === 0 && (
          <div className="p-2 text-muted">No Known Allergies</div>
        )}

        {!isLoading && !isError && allergies.length > 0 && (
          <div className="list-group list-group-flush">
            {allergies.map((allergy) => {
              const title = getAllergyDisplay(allergy);
              const severity = getSeverityDisplay(allergy);
              const reaction = getReactionDisplay(allergy);

              return (
                <div
                  key={allergy.id}
                  className="list-group-item p-1"
                >
                  <div className="d-flex w-100 justify-content-between">
                    <div className="flex-fill">
                      {title}
                      {severity && (
                        <>
                          {' '}
                          (
                          <span
                            className={
                              isSeveritySevere(severity)
                                ? 'fw-bold bg-warning'
                                : 'fw-bold'
                            }
                          >
                            {severity}
                          </span>
                          )
                        </>
                      )}
                    </div>
                  </div>
                  {reaction && (
                    <small className="text-muted">
                      Reaction: {reaction}
                    </small>
                  )}
                </div>
              );
            })}
          </div>
        )}
      </div>
    </section>
  );
}
