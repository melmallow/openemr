import { useQuery } from '@tanstack/react-query';
import {
  fetchAllergyIntolerances,
  type FhirAllergyIntolerance,
} from '../api/fhir';

interface AllergiesCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}

function extractTextFromDiv(div?: string): string | undefined {
  if (!div) return undefined;
  // Strip HTML tags to get plain text from narrative div
  return div.replace(/<[^>]*>/g, '').trim() || undefined;
}

function getAllergyDisplay(allergy: FhirAllergyIntolerance): string {
  // code.coding may contain data-absent-reason "Unknown" — skip it
  const coding = allergy.code?.coding?.[0];
  const isRealCode = coding?.system !== 'http://terminology.hl7.org/CodeSystem/data-absent-reason';
  if (isRealCode && coding?.display) {
    return coding.display;
  }
  return (
    allergy.code?.text ??
    extractTextFromDiv(allergy.text?.div) ??
    'Unknown'
  );
}

function capitalize(s: string): string {
  return s.charAt(0).toUpperCase() + s.slice(1);
}

function getSeverityDisplay(
  allergy: FhirAllergyIntolerance,
): string | undefined {
  // Prefer per-reaction severity (mild/moderate/severe) over criticality
  const reactionSeverity = allergy.reaction?.[0]?.severity;
  if (reactionSeverity) {
    return capitalize(reactionSeverity);
  }
  // Fall back to criticality when no reaction-level severity is present
  if (!allergy.criticality) return undefined;
  switch (allergy.criticality.toLowerCase()) {
    case 'high': return 'Severe';
    case 'low': return 'Mild';
    case 'unable-to-assess': return 'Moderate';
    default: return capitalize(allergy.criticality);
  }
}

function isSeveritySevere(severity: string): boolean {
  return severity === 'Severe';
}

export function AllergiesCard({ patientId, collapsed, onToggleCollapse, onEdit }: AllergiesCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['allergies', patientId],
    queryFn: () => fetchAllergyIntolerances(patientId),
  });

  const allergies = data?.entry?.map((e) => e.resource) ?? [];

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i className="fas fa-pencil-alt fa-sm" style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }} title="Edit" onClick={onEdit} />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Allergies{' '}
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
            Failed to load allergies.
          </div>
        )}

        {!collapsed && !isLoading && !isError && allergies.length === 0 && (
          <div className="p-2 text-muted">No Known Allergies</div>
        )}

        {!collapsed && !isLoading && !isError && allergies.length > 0 && (
          <div className="list-group list-group-flush">
            {allergies.map((allergy) => {
              const title = getAllergyDisplay(allergy);
              const severity = getSeverityDisplay(allergy);

              return (
                <div
                  key={allergy.id}
                  className="list-group-item p-1"
                >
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
              );
            })}
          </div>
        )}
      </div>
    </section>
  );
}
