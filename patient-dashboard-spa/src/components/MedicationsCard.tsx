import { useQuery } from '@tanstack/react-query';
import { fetchMedicationRequests, type FhirMedicationRequest } from '../api/fhir';

interface MedicationsCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}

function getMedicationName(med: FhirMedicationRequest): string {
  return (
    med.medicationCodeableConcept?.text ??
    med.medicationCodeableConcept?.coding?.[0]?.display ??
    med.medicationReference?.display ??
    'Unknown'
  );
}

/** Remove entries whose name (case-insensitive) has already been seen. */
function deduplicateByName(meds: FhirMedicationRequest[]): FhirMedicationRequest[] {
  const seen = new Set<string>();
  return meds.filter((med) => {
    const key = getMedicationName(med).toLowerCase();
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });
}

export function MedicationsCard({ patientId, collapsed, onToggleCollapse, onEdit }: MedicationsCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['medications', patientId],
    queryFn: () => fetchMedicationRequests(patientId),
  });

  // Medication list items have intent='plan'; intent='order' are prescriptions
  // (handled separately by PrescriptionsCard). Exclude orders here to avoid
  // duplicates, then deduplicate any remaining by name as a safety net.
  const medications = (data?.entry?.map((e) => e.resource) ?? []).filter(
    (med) => med.intent !== 'order',
  );

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i className="fas fa-pencil-alt fa-sm" style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }} title="Edit" onClick={onEdit} />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Medications{' '}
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
            Failed to load medications.
          </div>
        )}

        {!collapsed && !isLoading && !isError && medications.length === 0 && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed && !isLoading && !isError && medications.length > 0 && (
          <div className="list-group list-group-flush">
            {deduplicateByName(medications).map((med) => (
              <div
                key={med.id}
                className="list-group-item p-0 pl-1"
              >
                <span className="font-weight-normal">
                  {getMedicationName(med)}
                </span>
              </div>
            ))}
          </div>
        )}
      </div>
    </section>
  );
}
