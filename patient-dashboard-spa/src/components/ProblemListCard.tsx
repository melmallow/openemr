import { useQuery } from '@tanstack/react-query';
import { fetchConditions, type FhirCondition } from '../api/fhir';

interface ProblemListCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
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

export function ProblemListCard({ patientId, collapsed, onToggleCollapse, onEdit }: ProblemListCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['conditions', patientId],
    queryFn: () => fetchConditions(patientId),
  });

  const allConditions = data?.entry?.map((e) => e.resource) ?? [];
  const activeConditions = allConditions.filter(isActive);
  const hasAnyConditions = allConditions.length > 0;

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i className="fas fa-pencil-alt fa-sm" style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }} title="Edit" onClick={onEdit} />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Medical Problems{' '}
            <i
              className={`fas ${collapsed ? 'fa-expand' : 'fa-compress'} fa-xs`}
              style={{ cursor: 'pointer' }}
              title={collapsed ? 'Expand' : 'Collapse'}
              onMouseDown={(e) => e.stopPropagation()} onClick={onToggleCollapse}
            />
          </h6>
        </div>

        {!collapsed && isLoading && (
          <div className="p-2 text-center">
            <div
              className="spinner-border spinner-border-sm"
              role="status"
            >
              <span className="visually-hidden">Loading...</span>
            </div>
          </div>
        )}

        {!collapsed && isError && (
          <div className="p-2 text-danger">
            Failed to load problem list.
          </div>
        )}

        {!collapsed && !isLoading && !isError && !hasAnyConditions && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed &&
          !isLoading &&
          !isError &&
          hasAnyConditions &&
          activeConditions.length === 0 && (
            <div className="p-2 text-muted">None</div>
          )}

        {!collapsed && !isLoading && !isError && activeConditions.length > 0 && (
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
