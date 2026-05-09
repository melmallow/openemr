import { useState } from 'react';
import { useParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { fetchPatientHistory, type PatientHistory } from '../api/history';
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
        { label: 'Diet', value: history.diet },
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
  const { patientId } = useParams<{ patientId: string }>();
  const queryClient = useQueryClient();
  const [showEditModal, setShowEditModal] = useState(false);

  const { data, isLoading, isError } = useQuery({
    queryKey: ['history', patientId],
    queryFn: () => fetchPatientHistory(patientId!),
    enabled: !!patientId,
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

      {isError && <div className="alert alert-danger">Failed to load history.</div>}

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

      {showEditModal && (
        <LegacyFrameModal
          src={`/interface/patient_file/history/history_full.php?pid=${patientId}`}
          title="Edit Patient History"
          onClose={closeModal}
        />
      )}
    </div>
  );
}
