import { useState } from 'react';
import { useParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useAuth } from 'react-oidc-context';
import { ApiRequestError } from '../api/client';
import { fetchPatientHistory, type PatientHistory } from '../api/history';
import { resolveLegacyPid } from '../api/legacyPid';
import { LegacyFrameModal } from '../components/LegacyFrameModal';

interface SectionProps {
  title: string;
  items: Array<{ label: string; value?: string }>;
  defaultOpen?: boolean;
}

function HistorySection({ title, items, defaultOpen = false }: SectionProps) {
  const [open, setOpen] = useState(defaultOpen);
  const hasData = items.some((item) => item.value && item.value.trim() !== '');

  return (
    <div className="card mb-2">
      <div
        className="card-header py-2 d-flex justify-content-between align-items-center"
        style={{ cursor: 'pointer' }}
        onClick={() => setOpen(!open)}
      >
        <h6 className="mb-0 fw-semibold">{title}</h6>
        <i className={`fas fa-chevron-${open ? 'up' : 'down'} fa-sm`} />
      </div>
      {open && (
        <div className="card-body py-2">
          {!hasData ? (
            <p className="text-muted mb-0">No data recorded</p>
          ) : (
            <table className="table table-sm table-borderless mb-0">
              <tbody>
                {items
                  .filter((item) => item.value && item.value.trim() !== '')
                  .map((item) => (
                    <tr key={item.label}>
                      <td className="text-muted" style={{ width: '200px' }}>{item.label}</td>
                      <td>{item.value}</td>
                    </tr>
                  ))}
              </tbody>
            </table>
          )}
        </div>
      )}
    </div>
  );
}

function buildSections(history: PatientHistory): SectionProps[] {
  return [
    {
      title: 'Lifestyle',
      defaultOpen: true,
      items: [
        { label: 'Tobacco', value: history.tobacco },
        { label: 'Alcohol', value: history.alcohol },
        { label: 'Recreational Drugs', value: history.recreational_drugs },
        { label: 'Exercise', value: history.exercise_patterns },
        { label: 'Hazardous Activities', value: history.hazardous_activities },
        { label: 'Sleep Patterns', value: history.sleep_patterns },
        { label: 'Seatbelt Use', value: history.seatbelt_use },
        { label: 'Counseling', value: history.counseling },
        { label: 'Coffee', value: history.coffee },
      ],
    },
    {
      title: 'Family History',
      items: [
        { label: 'Father', value: history.history_father },
        { label: 'Mother', value: history.history_mother },
        { label: 'Siblings', value: history.history_siblings },
        { label: 'Offspring', value: history.history_offspring },
        { label: 'Spouse', value: history.history_spouse },
      ],
    },
    {
      title: 'Relatives with Conditions',
      items: [
        { label: 'Cancer', value: history.relatives_cancer },
        { label: 'Tuberculosis', value: history.relatives_tuberculosis },
        { label: 'Diabetes', value: history.relatives_diabetes },
        { label: 'High Blood Pressure', value: history.relatives_high_blood_pressure },
        { label: 'Heart Problems', value: history.relatives_heart_problems },
        { label: 'Stroke', value: history.relatives_stroke },
        { label: 'Epilepsy', value: history.relatives_epilepsy },
        { label: 'Mental Illness', value: history.relatives_mental_illness },
        { label: 'Suicide', value: history.relatives_suicide },
      ],
    },
  ];
}

export function HistoryPage() {
  const auth = useAuth();
  const { patientId } = useParams<{ patientId: string }>();
  const queryClient = useQueryClient();
  const [showEditModal, setShowEditModal] = useState(false);

  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['history', patientId],
    queryFn: () => fetchPatientHistory(patientId!),
    enabled: !!patientId,
  });

  const legacyPidQuery = useQuery({
    queryKey: ['legacyPid', patientId, auth.user?.access_token],
    queryFn: () => resolveLegacyPid(patientId!, auth.user!.access_token!),
    enabled:
      !!patientId &&
      !!auth.user?.access_token &&
      !auth.isLoading &&
      auth.isAuthenticated,
  });

  if (!patientId) return null;

  const history = data?.data?.[0];

  function closeModal() {
    setShowEditModal(false);
    queryClient.invalidateQueries({ queryKey: ['history', patientId] });
  }

  return (
    <div className="container-fluid mt-3 px-4">
      <div className="d-flex justify-content-between align-items-center mb-3">
        <h5 className="mb-0">Patient History</h5>
        <button
          type="button"
          className="btn btn-sm btn-outline-primary"
          onClick={() => setShowEditModal(true)}
        >
          <i className="fas fa-pencil-alt fa-sm me-1" /> Edit
        </button>
      </div>

      {isLoading && (
        <div className="text-center p-4">
          <div className="spinner-border spinner-border-sm" role="status">
            <span className="visually-hidden">Loading...</span>
          </div>
        </div>
      )}

      {isError && (
        <div className="alert alert-danger">
          Failed to load history.
          {error instanceof ApiRequestError ? (
            <span className="d-block small mt-1 text-break">{error.message}</span>
          ) : error instanceof Error ? (
            <span className="d-block small mt-1 text-break">{error.message}</span>
          ) : null}
          <span className="d-block small mt-2">
            If you see a scope or permission error, sign out and back in after your OAuth client includes{' '}
            <code className="user-select-all">user/history.rs</code> (standard API social history).
          </span>
        </div>
      )}

      {!isLoading && !isError && !history && (
        <div className="text-muted p-3">No history data recorded.</div>
      )}

      {!isLoading && !isError && history && (
        <>
          {buildSections(history).map((section) => (
            <HistorySection key={section.title} {...section} />
          ))}
        </>
      )}

      {showEditModal && legacyPidQuery.data && (
        <LegacyFrameModal
          src={`/interface/patient_file/history/history_full.php?pid=${encodeURIComponent(legacyPidQuery.data)}`}
          title="Edit Patient History"
          onClose={closeModal}
        />
      )}
      {showEditModal && !legacyPidQuery.data && (legacyPidQuery.isLoading || legacyPidQuery.isError) && (
        <div
          className="position-fixed top-0 start-0 w-100 h-100 d-flex align-items-center justify-content-center bg-dark bg-opacity-25"
          style={{ zIndex: 1055 }}
        >
          <div className="bg-white p-4 rounded shadow text-center" style={{ minWidth: '280px' }}>
            {legacyPidQuery.isLoading ? (
              <>
                <div className="spinner-border spinner-border-sm text-primary mb-2" role="status">
                  <span className="visually-hidden">Loading editor…</span>
                </div>
                <p className="small text-muted mb-2">Preparing history editor…</p>
              </>
            ) : (
              <p className="small text-danger mb-2">
                Could not resolve legacy patient id.
                {legacyPidQuery.error instanceof Error ? ` ${legacyPidQuery.error.message}` : ''}
              </p>
            )}
            <button type="button" className="btn btn-sm btn-outline-secondary" onClick={closeModal}>
              Cancel
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
