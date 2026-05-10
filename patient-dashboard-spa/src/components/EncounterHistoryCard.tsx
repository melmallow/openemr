import { useQuery } from '@tanstack/react-query';
import { fetchEncounters, type FhirEncounter } from '../api/fhir';

interface EncounterHistoryCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}

function getEncounterType(encounter: FhirEncounter): string {
  return (
    encounter.type?.[0]?.text ??
    encounter.type?.[0]?.coding?.[0]?.display ??
    'Unknown'
  );
}

function formatDate(dateString: string | undefined): string {
  if (!dateString) {
    return 'Unknown';
  }
  try {
    const date = new Date(dateString);
    return date.toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'short',
      day: 'numeric',
    });
  } catch {
    return dateString;
  }
}

function sortEncountersByDateDesc(encounters: FhirEncounter[]): FhirEncounter[] {
  return [...encounters].sort((a, b) => {
    const dateA = a.period?.start ?? '';
    const dateB = b.period?.start ?? '';
    return dateB.localeCompare(dateA);
  });
}

export function EncounterHistoryCard({ patientId, collapsed, onToggleCollapse, onEdit }: EncounterHistoryCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['encounters', patientId],
    queryFn: () => fetchEncounters(patientId),
  });

  const encounters = sortEncountersByDateDesc(
    data?.entry?.map((e) => e.resource) ?? [],
  );

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i className="fas fa-pencil-alt fa-sm" style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }} title="Edit" onClick={onEdit} />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Encounter History{' '}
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
            Failed to load encounters.
          </div>
        )}

        {!collapsed && !isLoading && !isError && encounters.length === 0 && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed && !isLoading && !isError && encounters.length > 0 && (
          <div className="list-group list-group-flush">
            {encounters.map((encounter) => {
              const type = getEncounterType(encounter);
              const date = formatDate(encounter.period?.start);
              const reason = encounter.reasonCode?.[0]?.text;

              return (
                <div
                  key={encounter.id}
                  className="list-group-item p-1"
                >
                  <div className="d-flex w-100 justify-content-between">
                    <div className="flex-fill">
                      <span className="font-weight-normal">{type}</span>
                      {' '}
                      <small className="text-muted">{date}</small>
                    </div>
                    <span className="badge bg-secondary align-self-center">
                      {encounter.status ?? 'unknown'}
                    </span>
                  </div>
                  {reason && (
                    <small className="text-muted">
                      Reason: {reason}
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
