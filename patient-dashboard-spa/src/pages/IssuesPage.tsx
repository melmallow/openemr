import { useState } from 'react';
import { useParams, useSearchParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { fetchIssues, type Issue } from '../api/issues';
import { LegacyFrameModal } from '../components/LegacyFrameModal';

type Category = 'all' | 'allergy' | 'medical_problem' | 'medication';
type StatusFilter = 'active' | 'inactive' | 'all';

const CATEGORIES: Array<{ value: Category; label: string }> = [
  { value: 'all', label: 'All' },
  { value: 'allergy', label: 'Allergies' },
  { value: 'medical_problem', label: 'Medical Problems' },
  { value: 'medication', label: 'Medications' },
];

function getStatusFromIssue(issue: Issue): 'active' | 'inactive' {
  return issue.activity === 1 ? 'active' : 'inactive';
}

function formatDate(dateStr?: string): string {
  if (!dateStr) return '';
  try {
    return new Date(dateStr).toLocaleDateString('en-US');
  } catch {
    return dateStr;
  }
}

export function IssuesPage() {
  const { patientId } = useParams<{ patientId: string }>();
  const [searchParams, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();
  const [expandedRows, setExpandedRows] = useState<Set<string>>(new Set());

  const categoryParam = (searchParams.get('category') ?? 'all') as Category;
  const [category, setCategory] = useState<Category>(
    CATEGORIES.some((c) => c.value === categoryParam) ? categoryParam : 'all',
  );
  const [statusFilter, setStatusFilter] = useState<StatusFilter>('active');
  const [modalSrc, setModalSrc] = useState<{ src: string; title: string } | null>(null);

  const { data, isLoading, isError } = useQuery({
    queryKey: ['issues', patientId],
    queryFn: () => fetchIssues(patientId!),
    enabled: !!patientId,
  });

  const issues = data?.data ?? [];

  const filtered = issues.filter((issue) => {
    if (category !== 'all' && issue.type !== category) return false;
    if (statusFilter === 'active' && getStatusFromIssue(issue) !== 'active') return false;
    if (statusFilter === 'inactive' && getStatusFromIssue(issue) !== 'inactive') return false;
    return true;
  });

  function handleCategoryChange(cat: Category) {
    setCategory(cat);
    setSearchParams(cat === 'all' ? {} : { category: cat });
  }

  function openEdit(issue: Issue) {
    const pid = encodeURIComponent(patientId!);
    setModalSrc({
      src: `/interface/patient_file/summary/add_edit_issue.php?issue=${encodeURIComponent(issue.id)}&thistype=${encodeURIComponent(issue.type)}&thispid=${pid}&spa_embed=1`,
      title: `Edit Issue: ${issue.title}`,
    });
  }

  function openAdd() {
    const type = category === 'all' ? 'medical_problem' : category;
    const pid = encodeURIComponent(patientId!);
    setModalSrc({
      src: `/interface/patient_file/summary/add_edit_issue.php?issue=0&thistype=${encodeURIComponent(type)}&thispid=${pid}&spa_embed=1`,
      title: 'Add Issue',
    });
  }

  function toggleRow(id: string) {
    setExpandedRows((prev) => {
      const next = new Set(prev);
      if (next.has(id)) {
        next.delete(id);
      } else {
        next.add(id);
      }
      return next;
    });
  }

  function closeModal() {
    setModalSrc(null);
    queryClient.invalidateQueries({ queryKey: ['issues', patientId] });
    queryClient.invalidateQueries({ queryKey: ['allergies', patientId] });
    queryClient.invalidateQueries({ queryKey: ['conditions', patientId] });
    queryClient.invalidateQueries({ queryKey: ['medicationRequests', patientId] });
  }

  if (!patientId) return null;

  return (
    <div className="container-fluid mt-3 px-4">
      {/* Category filter bar */}
      <div className="btn-group mb-3" role="group">
        {CATEGORIES.map((cat) => (
          <button
            key={cat.value}
            type="button"
            className={`btn btn-sm ${category === cat.value ? 'btn-primary' : 'btn-outline-primary'}`}
            onClick={() => handleCategoryChange(cat.value)}
          >
            {cat.label}
          </button>
        ))}
      </div>

      {/* Status filter & action bar */}
      <div className="d-flex justify-content-between align-items-center mb-3">
        <div className="btn-group btn-group-sm" role="group">
          {(['active', 'inactive', 'all'] as StatusFilter[]).map((s) => (
            <button
              key={s}
              type="button"
              className={`btn ${statusFilter === s ? 'btn-secondary' : 'btn-outline-secondary'}`}
              onClick={() => setStatusFilter(s)}
            >
              {s.charAt(0).toUpperCase() + s.slice(1)}
            </button>
          ))}
        </div>
        <button type="button" className="btn btn-sm btn-success" onClick={openAdd}>
          + Add
        </button>
      </div>

      {/* Issues table */}
      {isLoading && (
        <div className="text-center p-4">
          <div className="spinner-border spinner-border-sm" role="status">
            <span className="visually-hidden">Loading...</span>
          </div>
        </div>
      )}

      {isError && <div className="alert alert-danger">Failed to load issues.</div>}

      {!isLoading && !isError && filtered.length === 0 && (
        <div className="text-muted p-3">No issues found.</div>
      )}

      {!isLoading && !isError && filtered.length > 0 && (
        <table className="table table-sm table-hover">
          <thead>
            <tr>
              <th style={{ width: '2rem' }}></th>
              <th>Title</th>
              <th>Type</th>
              <th>Status</th>
              <th>Reaction</th>
              <th>Severity</th>
              <th>Occurrence</th>
            </tr>
          </thead>
          <tbody>
            {filtered.map((issue) => {
              const isExpanded = expandedRows.has(issue.id);
              const hasDetails = !!(issue.modifydate || issue.begdate || issue.verification || issue.comments || issue.codeInfo);
              return (
                <tr key={issue.id}>
                  <td style={{ verticalAlign: 'top', paddingTop: '0.55rem' }}>
                    {hasDetails && (
                      <i
                        className={`fas fa-chevron-${isExpanded ? 'down' : 'right'} fa-xs`}
                        style={{ cursor: 'pointer' }}
                        onClick={() => toggleRow(issue.id)}
                      />
                    )}
                  </td>
                  <td>
                    <div>
                      <a
                        href="#"
                        onClick={(e) => { e.preventDefault(); openEdit(issue); }}
                        style={{ color: '#1d4ed8' }}
                      >
                        {issue.title}
                      </a>
                    </div>
                    {isExpanded && (
                      <>
                        <div className="d-flex gap-4 mt-1 text-muted" style={{ fontSize: '0.85em' }}>
                          {issue.modifydate && (
                            <div>
                              <strong className="text-dark">Last Modified</strong>
                              <div>{formatDate(issue.modifydate)}</div>
                            </div>
                          )}
                          {issue.begdate && (
                            <div>
                              <strong className="text-dark">Start Date</strong>
                              <div>{formatDate(issue.begdate)}</div>
                            </div>
                          )}
                          {issue.verification && (
                            <div>
                              <strong className="text-dark">Verification</strong>
                              <div>{issue.verification}</div>
                            </div>
                          )}
                          {issue.comments && (
                            <div>
                              <strong className="text-dark">Comments</strong>
                              <div>{issue.comments}</div>
                            </div>
                          )}
                        </div>
                        {issue.codeInfo && (
                          <div className="mt-1" style={{ fontSize: '0.85em', color: '#1d4ed8' }}>
                            {issue.codeInfo}
                          </div>
                        )}
                      </>
                    )}
                  </td>
                  <td>
                    <span className="badge bg-secondary">
                      {issue.type.replace('_', ' ')}
                    </span>
                  </td>
                  <td>
                    <span className={`badge ${getStatusFromIssue(issue) === 'active' ? 'bg-success' : 'bg-warning text-dark'}`}>
                      {getStatusFromIssue(issue) === 'active' ? 'Active' : 'Inactive'}
                    </span>
                  </td>
                  <td>{issue.reaction ?? ''}</td>
                  <td>{issue.severity_al ?? ''}</td>
                  <td>{issue.occurrence ?? ''}</td>
                </tr>
              );
            })}
          </tbody>
        </table>
      )}

      {modalSrc && (
        <LegacyFrameModal
          src={modalSrc.src}
          title={modalSrc.title}
          onClose={closeModal}
        />
      )}
    </div>
  );
}
