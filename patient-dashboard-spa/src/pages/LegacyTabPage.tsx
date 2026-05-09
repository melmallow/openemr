import { useParams } from 'react-router-dom';
import { LegacyFrame } from '../components/LegacyFrame';

const TAB_URLS: Record<string, (pid: string) => string> = {
  documents: (pid) => `/controller.php?document&list&patient_id=${pid}`,
  report: (pid) => `/interface/patient_file/report/patient_report.php?pid=${pid}`,
  assessments: (pid) => `/interface/patient_file/history/history_sdoh_widget.php?pid=${pid}`,
  transactions: (pid) => `/interface/patient_file/transaction/transactions.php?pid=${pid}`,
  ledger: (pid) => `/interface/reports/pat_ledger.php?patient_id=${pid}`,
  'external-data': (pid) => `/interface/reports/external_data.php?pid=${pid}`,
};

export function LegacyTabPage() {
  const { patientId, tab } = useParams<{ patientId: string; tab: string }>();

  if (!patientId || !tab || !TAB_URLS[tab]) {
    return (
      <div className="container mt-4">
        <div className="alert alert-warning">Unknown tab or missing patient.</div>
      </div>
    );
  }

  const src = TAB_URLS[tab](patientId);
  const title = tab.charAt(0).toUpperCase() + tab.slice(1).replace('-', ' ');

  return <LegacyFrame src={src} title={title} />;
}
