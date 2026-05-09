import { useState } from 'react';
import { useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { Responsive, WidthProvider } from 'react-grid-layout/legacy';
import type { LayoutItem, ResponsiveLayouts } from 'react-grid-layout';
import 'react-grid-layout/css/styles.css';
import { PatientProvider } from '../context/PatientContext';
import { FrameTabBar } from '../components/FrameTabBar';
import { PatientHeader } from '../components/PatientHeader';
import { AllergiesCard } from '../components/AllergiesCard';
import { ProblemListCard } from '../components/ProblemListCard';
import { MedicationsCard } from '../components/MedicationsCard';
import { PrescriptionsCard } from '../components/PrescriptionsCard';
import { CareTeamCard } from '../components/CareTeamCard';
import { EncounterHistoryCard } from '../components/EncounterHistoryCard';
import { fetchPatient, formatPatientName } from '../api/fhir';

const ResponsiveGridLayout = WidthProvider(Responsive);

const LAYOUT_KEY = 'patient-dashboard-grid-layout';

type GridLayouts = ResponsiveLayouts<string>;

const DEFAULT_LAYOUTS: GridLayouts = {
  lg: [
    { i: 'allergies',     x: 0, y: 0,  w: 4, h: 7,  minW: 2, minH: 3 },
    { i: 'problems',      x: 4, y: 0,  w: 4, h: 7,  minW: 2, minH: 3 },
    { i: 'medications',   x: 8, y: 0,  w: 4, h: 7,  minW: 2, minH: 3 },
    { i: 'prescriptions', x: 0, y: 7,  w: 8, h: 12, minW: 4, minH: 4 },
    { i: 'encounters',    x: 8, y: 7,  w: 4, h: 12, minW: 2, minH: 4 },
    { i: 'careteam',      x: 0, y: 19, w: 4, h: 7,  minW: 2, minH: 3 },
  ],
};

function loadLayouts(): GridLayouts {
  try {
    const saved = localStorage.getItem(LAYOUT_KEY);
    if (saved) {
      const parsed = JSON.parse(saved) as GridLayouts;
      const defaultIds = new Set(DEFAULT_LAYOUTS.lg!.map((l) => l.i));
      if (
        parsed.lg?.every((l) => defaultIds.has(l.i)) &&
        parsed.lg.length === DEFAULT_LAYOUTS.lg!.length
      ) {
        return parsed;
      }
    }
  } catch {
    // ignore
  }
  return DEFAULT_LAYOUTS;
}

export function PatientDashboardPage() {
  const { patientId } = useParams<{ patientId: string }>();
  const [layouts, setLayouts] = useState<GridLayouts>(loadLayouts);

  if (!patientId) {
    return (
      <div className="container mt-4">
        <div className="alert alert-danger">No patient ID provided.</div>
      </div>
    );
  }

  const { data: patient } = useQuery({
    queryKey: ['patient', patientId],
    queryFn: () => fetchPatient(patientId),
  });

  const patientName = patient ? formatPatientName(patient) : '';

  const subNavItems = [
    { label: 'Dashboard', active: true },
    { label: 'History' },
    { label: 'Assessments', dropdown: true },
    { label: 'Report' },
    { label: 'Documents' },
    { label: 'Transactions' },
    { label: 'Issues' },
    { label: 'Ledger' },
    { label: 'External Data' },
  ];

  function handleLayoutChange(_current: LayoutItem[], all: GridLayouts) {
    setLayouts(all);
    localStorage.setItem(LAYOUT_KEY, JSON.stringify(all));
  }

  return (
    <PatientProvider patientId={patientId}>
      <PatientHeader patientId={patientId} />
      <FrameTabBar />
      {patientName && (
        <div
          className="bg-white border-bottom px-3 py-2"
          style={{ fontSize: '0.95rem' }}
        >
          <div className="d-flex justify-content-between align-items-center">
            <span style={{ fontWeight: 400 }}>
              Medical Record Dashboard - {patientName}
            </span>
            <div className="d-flex gap-3" style={{ color: '#888' }}>
              <i
                className="fas fa-expand"
                style={{ cursor: 'pointer' }}
                title="Expand"
              />
              <i
                className="fas fa-question-circle"
                style={{ cursor: 'pointer' }}
                title="Help"
              />
            </div>
          </div>
        </div>
      )}
      <div className="bg-white border-bottom px-3 py-1">
        <nav style={{ fontSize: '0.9rem' }}>
          {subNavItems.map((item, i) => (
            <a
              key={item.label}
              href="#"
              onClick={(e) => e.preventDefault()}
              className={item.active ? 'text-dark fw-semibold' : 'text-muted'}
              style={{
                textDecoration: 'none',
                marginRight: i < subNavItems.length - 1 ? '16px' : 0,
              }}
              title={item.active ? undefined : 'Not yet migrated'}
            >
              {item.label}
              {item.dropdown && (
                <> <i className="fas fa-caret-down fa-xs" /></>
              )}
            </a>
          ))}
        </nav>
      </div>

      <div className="container-fluid mt-3 px-4">
        <ResponsiveGridLayout
          layouts={layouts}
          breakpoints={{ lg: 1200, md: 996, sm: 768, xs: 480, xxs: 0 }}
          cols={{ lg: 12, md: 12, sm: 6, xs: 4, xxs: 2 }}
          rowHeight={30}
          margin={[12, 12]}
          containerPadding={[0, 0]}
          onLayoutChange={handleLayoutChange}
          draggableHandle=".card-drag-handle"
          isResizable
          resizeHandles={['se']}
        >
          <div key="allergies" style={{ overflow: 'hidden' }}>
            <AllergiesCard patientId={patientId} />
          </div>
          <div key="problems" style={{ overflow: 'hidden' }}>
            <ProblemListCard patientId={patientId} />
          </div>
          <div key="medications" style={{ overflow: 'hidden' }}>
            <MedicationsCard patientId={patientId} />
          </div>
          <div key="prescriptions" style={{ overflow: 'hidden' }}>
            <PrescriptionsCard patientId={patientId} />
          </div>
          <div key="encounters" style={{ overflow: 'hidden' }}>
            <EncounterHistoryCard patientId={patientId} />
          </div>
          <div key="careteam" style={{ overflow: 'hidden' }}>
            <CareTeamCard patientId={patientId} />
          </div>
        </ResponsiveGridLayout>
      </div>
    </PatientProvider>
  );
}
