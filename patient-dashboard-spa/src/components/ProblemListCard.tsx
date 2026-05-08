import { useQuery } from '@tanstack/react-query';
import { fetchConditions, type FhirCondition } from '../api/fhir';

interface ProblemListCardProps {
  patientId: string;
}

function getConditionDisplay(condition: FhirCondition): string {
  return (
    condition.code?.text ??
    condition.code?.coding?.[0]?.display ??
    'Unknown'
  );
}

function isActive(condition: FhirCondition): boolean {
  return condition.clinicalStatus?.coding?.[0]?.code === 'active';
}

export function ProblemListCard({ patientId }: ProblemListCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['conditions', patientId],
    queryFn: () => fetchConditions(patientId),
  });

  const allConditions = data?.entry?.map((e) => e.resource) ?? [];
  const activeConditions = allConditions.filter(isActive);
  const hasAnyConditions = allConditions.length > 0;

  return (
    <section className="card">
      <div className="card-body p-1">
        <h6 className="card-title p-2 mb-0">Problem List</h6>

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
            Failed to load problem list.
          </div>
        )}

        {!isLoading && !isError && !hasAnyConditions && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!isLoading &&
          !isError &&
          hasAnyConditions &&
          activeConditions.length === 0 && (
            <div className="p-2 text-muted">None</div>
          )}

        {!isLoading && !isError && activeConditions.length > 0 && (
          <div className="list-group list-group-flush">
            {activeConditions.map((condition) => (
              <div
                key={condition.id}
                className="list-group-item py-1 px-1"
              >
                {getConditionDisplay(condition)}
              </div>
            ))}
          </div>
        )}
      </div>
    </section>
  );
}
