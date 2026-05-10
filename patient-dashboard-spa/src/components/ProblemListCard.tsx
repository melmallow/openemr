import { useState } from 'react';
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

  const [query, setQuery] = useState('');

  const allConditions = data?.entry?.map((e) => e.resource) ?? [];
  const activeConditions = allConditions.filter(isActive);
  const hasAnyConditions = allConditions.length > 0;

  const filtered = query.trim() === ''
    ? activeConditions
    : activeConditions.filter((c) =>
        getConditionDisplay(c).toLowerCase().includes(query.toLowerCase()),
      );

  return (
    <section className="card" style={{ position: 'relative', height: '100%', overflow: 'hidden', display: 'flex', flexDirection: 'column' }}>
      <div className="card-body p-1" style={{ display: 'flex', flexDirection: 'column', flex: 1, overflow: 'hidden' }}>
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
            <div className="spinner-border spinner-border-sm" role="status">
              <span className="visually-hidden">Loading...</span>
            </div>
          </div>
        )}

        {!collapsed && isError && (
          <div className="p-2 text-danger">Failed to load problem list.</div>
        )}

        {!collapsed && !isLoading && !isError && !hasAnyConditions && (
          <div className="p-2 text-muted">Nothing Recorded</div>
        )}

        {!collapsed && !isLoading && !isError && hasAnyConditions && activeConditions.length === 0 && (
          <div className="p-2 text-muted">None</div>
        )}

        {!collapsed && !isLoading && !isError && activeConditions.length > 0 && (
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
                  placeholder="Filter problems…"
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
                <div className="list-group list-group-flush">
                  {filtered.map((condition) => {
                    const display = getConditionDisplay(condition);
                    const matchStart = query
                      ? display.toLowerCase().indexOf(query.toLowerCase())
                      : -1;

                    return (
                      <div key={condition.id} className="list-group-item py-1 px-2">
                        {matchStart >= 0 ? (
                          <>
                            {display.slice(0, matchStart)}
                            <mark style={{ backgroundColor: '#fef08a', padding: 0, borderRadius: '2px' }}>
                              {display.slice(matchStart, matchStart + query.length)}
                            </mark>
                            {display.slice(matchStart + query.length)}
                          </>
                        ) : display}
                      </div>
                    );
                  })}
                </div>
              )}
            </div>

            {/* Footer count */}
            {query && (
              <div style={{ padding: '4px 10px', fontSize: '0.68rem', color: '#94a3b8', borderTop: '1px solid #f0f0f0', flexShrink: 0 }}>
                {filtered.length} of {activeConditions.length} problems
              </div>
            )}
          </>
        )}
      </div>
    </section>
  );
}
