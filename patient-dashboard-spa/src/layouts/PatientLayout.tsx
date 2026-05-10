import { useEffect, useState } from 'react';
import { Outlet, useLocation, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { useAuth } from 'react-oidc-context';
import { PatientProvider } from '../context/PatientContext';
import { PatientHeader } from '../components/PatientHeader';
import { FrameTabBar } from '../components/FrameTabBar';
import { SubNav } from '../components/SubNav';
import { MedicalDashboardHelpModal } from '../components/MedicalDashboardHelpModal';
import { fetchPatient, formatPatientName, extractMrn } from '../api/fhir';
import type { FhirPatient } from '../api/fhir';
import { isEmbeddedMode } from '../auth/oidcSettings';
import { resolveLegacyPid } from '../api/legacyPid';

function calculateAge(birthDate: string): number {
  const today = new Date();
  const dob = new Date(birthDate);
  let age = today.getFullYear() - dob.getFullYear();
  const monthDiff = today.getMonth() - dob.getMonth();
  if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < dob.getDate())) {
    age--;
  }
  return age;
}

/**
 * Populate the parent frame's Knockout patient header without calling setPatient(),
 * which has side effects (navigates to encounters tab, closes tabs).
 */
async function syncParentPatientHeader(
  patient: FhirPatient,
  patientRouteId: string,
  accessToken: string,
): Promise<void> {
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const w = window.parent as any;
  const ko = w.ko;
  const appVm = w.app_view_model;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const PatientVm = w.patient_data_view_model as (new (...args: any[]) => any) | undefined;

  if (!ko || !appVm || !PatientVm) return;

  try {
    const pid = await resolveLegacyPid(patientRouteId, accessToken);
    const pname = formatPatientName(patient);
    const pubpid = extractMrn(patient) ?? pid;
    const dob = patient.birthDate ?? '';
    const age = dob ? calculateAge(dob) : '';
    const strDob = dob ? ` DOB: ${dob} Age: ${age}` : '';

    // Check if patient is already set with the same pid
    const currentPatient = appVm.application_data?.patient?.();
    if (currentPatient && String(currentPatient.pid?.()) === String(pid)) {
      // Update existing observables
      currentPatient.pname(pname);
      currentPatient.pubpid(pubpid);
      currentPatient.str_dob(strDob);
      return;
    }

    // Create new view model and set it
    const vm = new PatientVm(pname, pid, pubpid, strDob);
    appVm.application_data.patient(vm);
    appVm.attendant_template_type('patient-data-template');
  } catch (e) {
    console.warn('[PatientLayout] Could not sync parent patient header:', e);
  }
}

export function PatientLayout() {
  const { patientId } = useParams<{ patientId: string }>();
  const location = useLocation();
  const [headerCollapsed, setHeaderCollapsed] = useState(false);
  const [expanded, setExpanded] = useState(false);
  const [helpOpen, setHelpOpen] = useState(false);

  const embedded = isEmbeddedMode();
  const auth = useAuth();
  const { data: patient } = useQuery({
    queryKey: ['patient', patientId ?? ''],
    queryFn: () => fetchPatient(patientId!),
    enabled: !!patientId,
  });

  // In embedded mode, populate the parent frame's Knockout patient header
  // by directly setting the view model (avoids setPatient side effects like tab navigation).
  useEffect(() => {
    if (!embedded || !patient || !patientId || !auth.user?.access_token) return;

    syncParentPatientHeader(patient, patientId, auth.user.access_token);
  }, [embedded, patient, patientId, auth.user?.access_token]);

  if (!patientId) {
    return (
      <div className="container mt-4">
        <div className="alert alert-danger">No patient ID provided.</div>
      </div>
    );
  }
  const patientName = patient ? formatPatientName(patient) : '';
  // Match pathname directly so encoded/decoded patient segments cannot desync from useParams.
  const isCalendarView = /^\/patient\/[^/]+\/calendar\/?$/.test(location.pathname);
  const isVisitHistoryFrame = /^\/patient\/[^/]+\/visit-history\/?$/.test(location.pathname);
  const hideDashboardChrome = isCalendarView || isVisitHistoryFrame;

  return (
    <PatientProvider patientId={patientId}>
      {helpOpen && <MedicalDashboardHelpModal onClose={() => setHelpOpen(false)} />}

      {!embedded && (
        <div
          style={{
            overflow: 'hidden',
            maxHeight: headerCollapsed ? '0px' : '200px',
            opacity: headerCollapsed ? 0 : 1,
            transition: 'max-height 0.5s ease, opacity 0.4s ease',
          }}
        >
          <PatientHeader patientId={patientId} />
        </div>
      )}
      {!embedded && <FrameTabBar collapsed={headerCollapsed} onToggleCollapse={() => setHeaderCollapsed(c => !c)} />}
      <div
        style={{
          margin: expanded ? '0 auto' : '0',
          maxWidth: expanded ? '1200px' : 'none',
          paddingTop: hideDashboardChrome ? '14px' : '0',
          paddingLeft: expanded ? '40px' : '0',
          paddingRight: expanded ? '40px' : '0',
          transition: 'max-width 0.4s ease, padding 0.4s ease',
        }}
      >
        {!hideDashboardChrome && (
          <>
            <div
              className="bg-white px-3"
              style={{ fontSize: '1.25rem', padding: '20px 16px 12px' }}
            >
              <div className="d-flex justify-content-between align-items-center">
                <span style={{ fontWeight: 400 }}>
                  Medical Record Dashboard
                  {patientName ? ` - ${patientName}` : ''}
                </span>
                <div className="d-flex gap-2 align-items-center">
                  <button
                    type="button"
                    className="btn btn-link p-1 border-0 text-secondary"
                    title={expanded ? 'Collapse' : 'Expand'}
                    aria-expanded={expanded}
                    aria-label={expanded ? 'Collapse dashboard width' : 'Expand dashboard width'}
                    onClick={() => setExpanded(e => !e)}
                  >
                    <i className={`fas ${expanded ? 'fa-compress' : 'fa-expand'} fa-lg`} aria-hidden />
                  </button>
                  <button
                    type="button"
                    className="btn btn-sm rounded-circle border-0 d-inline-flex align-items-center justify-content-center p-0"
                    style={{ backgroundColor: '#adb5bd', color: '#fff', width: '2rem', height: '2rem' }}
                    title="Medical Dashboard Help"
                    aria-haspopup="dialog"
                    aria-label="Open Medical Dashboard Help"
                    onClick={() => setHelpOpen(true)}
                  >
                    <i className="fas fa-question" aria-hidden />
                  </button>
                </div>
              </div>
            </div>
            <SubNav />
          </>
        )}
        <Outlet />
      </div>
    </PatientProvider>
  );
}
