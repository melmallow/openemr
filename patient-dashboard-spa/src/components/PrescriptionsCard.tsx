import { useState } from 'react';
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

function highlight(text: string, query: string) {
  if (!query) return text;
  const idx = text.toLowerCase().indexOf(query.toLowerCase());
  if (idx === -1) return text;
  return (
    <>
      {text.slice(0, idx)}
      <mark style={{ backgroundColor: '#fef08a', padding: 0, borderRadius: '2px' }}>
        {text.slice(idx, idx + query.length)}
      </mark>
      {text.slice(idx + query.length)}
    </>
  );
}

export function PrescriptionsCard({ patientId, collapsed, onToggleCollapse, onEdit }: PrescriptionsCardProps) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['prescriptions', patientId],
    queryFn: () => fetchMedicationRequests(patientId),
  });

  const [query, setQuery] = useState('');

  const prescriptions = (data?.entry?.map((e) => e.resource) ?? []).filter(
    (rx) => rx.intent === 'order',
  );

  const filtered = query.trim() === ''
    ? prescriptions
    : prescriptions.filter((rx) =>
        getMedicationName(rx).toLowerCase().includes(query.toLowerCase()),
      );

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden', display: 'flex', flexDirection: 'column' }}>
      <div className="card-body p-1" style={{ display: 'flex', flexDirection: 'column', flex: 1, overflow: 'hidden' }}>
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
            <div className="spinner-border spinner-border-sm" role="status">
              <span className="visually-hidden">Loading...</span>
            </div>
          </div>
        )}

        {!collapsed && isError && (
          <div className="p-2 text-danger">Failed to load prescriptions.</div>
        )}

        {!collapsed && !isLoading && !isError && prescriptions.length === 0 && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed && !isLoading && !isError && prescriptions.length > 0 && (
          <>
            {/* Search input */}
            <div className="px-2 pb-1">
              <div style={{ position: 'relative', width: '50%' }}>
                <i
                  className="fas fa-search"
                  style={{
                    position: 'absolute', left: '8px', top: '50%',
                    transform: 'translateY(-50%)',
                    fontSize: '0.65rem', color: '#94a3b8', pointerEvents: 'none',
                  }}
                />
                <input
                  type="text"
                  value={query}
                  onChange={(e) => setQuery(e.target.value)}
                  placeholder="Filter prescriptions…"
                  style={{
                    width: '100%',
                    fontSize: '0.75rem',
                    padding: '4px 8px 4px 24px',
                    border: '1px solid #e2e8f0',
                    borderRadius: '6px',
                    outline: 'none',
                    color: '#334155',
                    backgroundColor: '#f8fafc',
                  }}
                />
                {query && (
                  <button
                    onClick={() => setQuery('')}
                    style={{
                      position: 'absolute', right: '6px', top: '50%',
                      transform: 'translateY(-50%)',
                      background: 'none', border: 'none', padding: 0,
                      fontSize: '0.7rem', color: '#94a3b8', cursor: 'pointer', lineHeight: 1,
                    }}
                  >×</button>
                )}
              </div>
            </div>

            {/* Results */}
            <div style={{ overflowY: 'auto', flex: 1 }}>
              {filtered.length === 0 ? (
                <div className="px-2 py-2" style={{ fontSize: '0.8rem', color: '#94a3b8' }}>
                  No matches for "{query}"
                </div>
              ) : (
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
                      {filtered.map((rx) => (
                        <tr key={rx.id} className="border-bottom">
                          <td className="ps-1">{highlight(getMedicationName(rx), query)}</td>
                          <td>{rx.dosageInstruction?.[0]?.text ?? ''}</td>
                          <td className="text-end">{rx.dispenseRequest?.quantity?.value ?? ''}</td>
                          <td className="text-end">{rx.dispenseRequest?.numberOfRepeatsAllowed ?? ''}</td>
                          <td className="text-end pe-1">{formatDate(rx.authoredOn)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>

            {/* Footer count */}
            {query && (
              <div style={{ padding: '4px 10px', fontSize: '0.68rem', color: '#94a3b8', borderTop: '1px solid #f0f0f0', flexShrink: 0 }}>
                {filtered.length} of {prescriptions.length} prescriptions
              </div>
            )}
          </>
        )}
      </div>
    </section>
  );
}
