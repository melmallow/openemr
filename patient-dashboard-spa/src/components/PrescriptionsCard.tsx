import { useQuery } from '@tanstack/react-query';
import { fetchMedicationRequests, type FhirMedicationRequest } from '../api/fhir';

interface PrescriptionsCardProps {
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

/** Return just the YYYY-MM-DD portion of an ISO date string. */
function formatDate(dateStr?: string): string {
  if (!dateStr) return '';
  return dateStr.slice(0, 10);
}

export function PrescriptionsCard({ patientId, collapsed, onToggleCollapse, onEdit }: PrescriptionsCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['prescriptions', patientId],
    queryFn: () => fetchMedicationRequests(patientId),
  });

  // Only show prescription orders (intent='order'); medication-list entries
  // (intent='plan') belong in the Medications card.
  const prescriptions = (data?.entry?.map((e) => e.resource) ?? []).filter(
    (rx) => rx.intent === 'order',
  );

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden' }}>
      <div className="card-body p-1">
        <i className="fas fa-pencil-alt fa-sm" style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }} title="Edit" onClick={onEdit} />
        <div className="card-drag-handle d-flex align-items-center p-2 mb-0" style={{ cursor: 'grab' }}>
          <h6 className="card-title mb-0 fw-bolder" style={{ color: '#1d4ed8' }}>
            Prescriptions{' '}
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
            Failed to load prescriptions.
          </div>
        )}

        {!collapsed && !isLoading && !isError && prescriptions.length === 0 && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed && !isLoading && !isError && prescriptions.length > 0 && (
          <div className="table-responsive">
            <table className="table table-sm table-borderless mb-0" style={{ fontSize: '0.85rem' }}>
              <thead>
                <tr className="border-bottom">
                  <th className="fw-semibold ps-1">Drug</th>
                  <th className="fw-semibold">Details</th>
                  <th className="fw-semibold text-end">Qty</th>
                  <th className="fw-semibold text-end">Refills</th>
                  <th className="fw-semibold text-end pe-1">Filled</th>
                </tr>
              </thead>
              <tbody>
                {prescriptions.map((rx) => (
                  <tr key={rx.id} className="border-bottom">
                    <td className="ps-1">{getMedicationName(rx)}</td>
                    <td>{rx.dosageInstruction?.[0]?.text ?? ''}</td>
                    <td className="text-end">
                      {rx.dispenseRequest?.quantity?.value ?? ''}
                    </td>
                    <td className="text-end">
                      {rx.dispenseRequest?.numberOfRepeatsAllowed ?? ''}
                    </td>
                    <td className="text-end pe-1">
                      {formatDate(rx.authoredOn)}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </section>
  );
}
