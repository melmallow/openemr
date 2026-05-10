import { useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { useAuth } from 'react-oidc-context';

import { resolveLegacyPid } from '../api/legacyPid';
import { LegacyFrame } from '../components/LegacyFrame';

const TAB_URLS: Record<string, (legacyPid: string) => string> = {
  documents: (legacyPid) => `/controller.php?document&list&patient_id=${legacyPid}`,
  report: (legacyPid) => `/interface/patient_file/report/patient_report.php?pid=${legacyPid}`,
  assessments: (legacyPid) => `/interface/patient_file/history/history_sdoh_widget.php?pid=${legacyPid}`,
  transactions: (legacyPid) => `/interface/patient_file/transaction/transactions.php?pid=${legacyPid}`,
  ledger: (legacyPid) => `/interface/reports/pat_ledger.php?patient_id=${legacyPid}`,
  'external-data': (legacyPid) => `/interface/reports/external_data.php?pid=${legacyPid}`,
};

export function LegacyTabPage() {
  const auth = useAuth();
  const { patientId, tab } = useParams<{ patientId: string; tab: string }>();

  const legacyPidQuery = useQuery({
    queryKey: ['legacyPid', patientId, auth.user?.access_token],
    queryFn: () => resolveLegacyPid(patientId!, auth.user!.access_token!),
    enabled:
      !!patientId &&
      !!tab &&
      !!TAB_URLS[tab] &&
      !!auth.user?.access_token &&
      !auth.isLoading &&
      auth.isAuthenticated,
  });

  if (!patientId || !tab || !TAB_URLS[tab]) {
    return (
      <div className="container mt-4">
        <div className="alert alert-warning">Unknown tab or missing patient.</div>
      </div>
    );
  }

  if (auth.isLoading) {
    return (
      <div className="text-center p-4">
        <div className="spinner-border spinner-border-sm" role="status">
          <span className="visually-hidden">Loading…</span>
        </div>
      </div>
    );
  }

  if (!auth.isAuthenticated || !auth.user?.access_token) {
    return (
      <div className="alert alert-warning m-3">Sign in required to load this view.</div>
    );
  }

  if (legacyPidQuery.isLoading) {
    return (
      <div className="text-center p-4">
        <div className="spinner-border spinner-border-sm" role="status">
          <span className="visually-hidden">Loading…</span>
        </div>
      </div>
    );
  }

  if (legacyPidQuery.isError) {
    return (
      <div className="alert alert-danger m-3">
        Could not load legacy view:{' '}
        {legacyPidQuery.error instanceof Error ? legacyPidQuery.error.message : 'Unknown error'}
      </div>
    );
  }

  const src = TAB_URLS[tab](legacyPidQuery.data!);
  const title = tab.charAt(0).toUpperCase() + tab.slice(1).replace('-', ' ');

  return <LegacyFrame src={src} title={title} />;
}
