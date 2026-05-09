import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { Responsive, WidthProvider } from 'react-grid-layout/legacy';
import type { LayoutItem, ResponsiveLayouts } from 'react-grid-layout';
import 'react-grid-layout/css/styles.css';
import { AllergiesCard } from '../components/AllergiesCard';
import { ProblemListCard } from '../components/ProblemListCard';
import { MedicationsCard } from '../components/MedicationsCard';
import { PrescriptionsCard } from '../components/PrescriptionsCard';
import { CareTeamCard } from '../components/CareTeamCard';
import { EncounterHistoryCard } from '../components/EncounterHistoryCard';
import { LegacyFrameModal } from '../components/LegacyFrameModal';

const ResponsiveGridLayout = WidthProvider(Responsive);

const LAYOUT_KEY = 'patient-dashboard-grid-layout';
const COLLAPSED_KEY = 'patient-dashboard-collapsed';

type GridLayouts = ResponsiveLayouts<string>;

// Height (in grid rows) to use when a card is collapsed — just enough for the title bar.
const COLLAPSED_H = 2;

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

function loadCollapsed(): Set<string> {
  try {
    const saved = localStorage.getItem(COLLAPSED_KEY);
    if (saved) return new Set(JSON.parse(saved) as string[]);
  } catch { /* ignore */ }
  return new Set();
}

export function PatientDashboardPage() {
  const { patientId } = useParams<{ patientId: string }>();
  const [layouts, setLayouts] = useState<GridLayouts>(loadLayouts);
  const [collapsed, setCollapsed] = useState<Set<string>>(loadCollapsed);
  // Saved heights before collapsing, so we can restore them on expand.
  const [savedHeights, setSavedHeights] = useState<Record<string, number>>({});
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [modalSrc, setModalSrc] = useState<{ src: string; title: string } | null>(null);

  function openModal(src: string, title: string) {
    setModalSrc({ src, title });
  }

  function closeModal() {
    setModalSrc(null);
    queryClient.invalidateQueries({ queryKey: ['patient', patientId] });
  }

  function toggleCollapse(cardId: string) {
    const isCollapsed = collapsed.has(cardId);
    const newCollapsed = new Set(collapsed);

    setLayouts((prev) => {
      const lg = prev.lg ?? DEFAULT_LAYOUTS.lg!;
      const updated = lg.map((item) => {
        if (item.i !== cardId) return item;
        if (isCollapsed) {
          // Expanding: restore saved height
          return { ...item, h: savedHeights[cardId] ?? DEFAULT_LAYOUTS.lg!.find((d) => d.i === cardId)?.h ?? 7 };
        } else {
          // Collapsing: save current height, set to collapsed height
          setSavedHeights((sh) => ({ ...sh, [cardId]: item.h }));
          return { ...item, h: COLLAPSED_H, minH: COLLAPSED_H };
        }
      });
      const next = { ...prev, lg: updated };
      localStorage.setItem(LAYOUT_KEY, JSON.stringify(next));
      return next;
    });

    if (isCollapsed) {
      newCollapsed.delete(cardId);
    } else {
      newCollapsed.add(cardId);
    }
    setCollapsed(newCollapsed);
    localStorage.setItem(COLLAPSED_KEY, JSON.stringify([...newCollapsed]));
  }

  if (!patientId) return null;

  function handleLayoutChange(_current: LayoutItem[], all: GridLayouts) {
    setLayouts(all);
    localStorage.setItem(LAYOUT_KEY, JSON.stringify(all));
  }

  return (
    <>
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
          <AllergiesCard patientId={patientId} collapsed={collapsed.has('allergies')} onToggleCollapse={() => toggleCollapse('allergies')} onEdit={() => navigate(`/patient/${patientId}/issues?category=allergy`)} />
        </div>
        <div key="problems" style={{ overflow: 'hidden' }}>
          <ProblemListCard patientId={patientId} collapsed={collapsed.has('problems')} onToggleCollapse={() => toggleCollapse('problems')} onEdit={() => navigate(`/patient/${patientId}/issues?category=medical_problem`)} />
        </div>
        <div key="medications" style={{ overflow: 'hidden' }}>
          <MedicationsCard patientId={patientId} collapsed={collapsed.has('medications')} onToggleCollapse={() => toggleCollapse('medications')} onEdit={() => navigate(`/patient/${patientId}/issues?category=medication`)} />
        </div>
        <div key="prescriptions" style={{ overflow: 'hidden' }}>
          <PrescriptionsCard patientId={patientId} collapsed={collapsed.has('prescriptions')} onToggleCollapse={() => toggleCollapse('prescriptions')} onEdit={() => openModal(`/interface/patient_file/summary/rx_frameset.php?pid=${patientId}`, 'Prescriptions')} />
        </div>
        <div key="encounters" style={{ overflow: 'hidden' }}>
          <EncounterHistoryCard patientId={patientId} collapsed={collapsed.has('encounters')} onToggleCollapse={() => toggleCollapse('encounters')} onEdit={() => openModal(`/interface/patient_file/encounter/encounter_top.php?set_pid=${patientId}`, 'Encounters')} />
        </div>
        <div key="careteam" style={{ overflow: 'hidden' }}>
          <CareTeamCard patientId={patientId} collapsed={collapsed.has('careteam')} onToggleCollapse={() => toggleCollapse('careteam')} onEdit={() => openModal(`/interface/patient_file/summary/care_team.php?pid=${patientId}`, 'Care Team')} />
        </div>
      </ResponsiveGridLayout>
    </div>
    {modalSrc && (
      <LegacyFrameModal
        src={modalSrc.src}
        title={modalSrc.title}
        onClose={closeModal}
      />
    )}
    </>
  );
}
