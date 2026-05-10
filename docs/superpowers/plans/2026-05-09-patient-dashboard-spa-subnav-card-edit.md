# Patient Dashboard SPA — Sub-Nav & Card Edit Migration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Extend the patient-dashboard-spa with functional sub-nav routing (Issues, History, Documents, and remaining tabs), iframe bridge components for legacy forms, and wired-up card edit pencils.

**Architecture:** Layout route with `<Outlet />` provides persistent patient header + sub-nav across all tabs. React pages for Issues and History (high-value read views). `LegacyFrame` and `LegacyFrameModal` components embed legacy PHP pages via iframes for write forms and lower-priority tabs. Card edit pencils navigate to Issues page or open iframe modals.

**Tech Stack:** React 19, React Router 7, React Query 5, TypeScript 5, Bootstrap 5, Vite 6

---

## File Structure

### New Files

| File | Responsibility |
|------|---------------|
| `src/layouts/PatientLayout.tsx` | Layout route: renders PatientHeader, FrameTabBar, sub-nav bar, title bar, and `<Outlet />` for child routes |
| `src/components/SubNav.tsx` | Sub-nav bar with `NavLink` items for all tabs |
| `src/components/LegacyFrame.tsx` | Full-page iframe embed for legacy PHP tabs |
| `src/components/LegacyFrameModal.tsx` | Modal iframe embed for legacy edit forms |
| `src/pages/IssuesPage.tsx` | Issues page with category/status filters and issues table |
| `src/pages/HistoryPage.tsx` | History page with collapsible sections |
| `src/pages/LegacyTabPage.tsx` | Generic wrapper that reads route params and renders `LegacyFrame` with the correct URL |
| `src/api/issues.ts` | REST API functions for issues (surgery, dental — not covered by FHIR) |
| `src/api/history.ts` | REST API function for patient history data |

### Modified Files

| File | Changes |
|------|---------|
| `src/App.tsx` | Replace flat routes with nested layout route under `/patient/:patientId` |
| `src/pages/PatientDashboardPage.tsx` | Remove PatientHeader, FrameTabBar, sub-nav, and title bar (moved to layout). Add `onEdit` props to cards. |
| `src/components/AllergiesCard.tsx` | Accept `onEdit` prop, wire pencil icon |
| `src/components/ProblemListCard.tsx` | Accept `onEdit` prop, wire pencil icon |
| `src/components/MedicationsCard.tsx` | Accept `onEdit` prop, wire pencil icon |
| `src/components/PrescriptionsCard.tsx` | Accept `onEdit` prop, wire pencil icon |
| `src/components/EncounterHistoryCard.tsx` | Accept `onEdit` prop, wire pencil icon |
| `src/components/CareTeamCard.tsx` | Accept `onEdit` prop, wire pencil icon |
| `vite.config.ts` | Add `/interface` and `/controller.php` proxy rules for iframe URLs |

---

## Task 1: Vite Proxy & Legacy Base URL

**Files:**
- Modify: `patient-dashboard-spa/vite.config.ts`

This task adds proxy rules so iframes loading legacy OpenEMR pages work in dev mode.

- [ ] **Step 1: Add proxy rules for legacy URLs**

Update `vite.config.ts` to proxy `/interface` and `/controller.php` to the OpenEMR backend:

```ts
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    proxy: {
      '/apis': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/oauth2': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/public': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/interface': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
      '/controller.php': {
        target: 'https://localhost:9300',
        changeOrigin: true,
        secure: false,
      },
    },
  },
})
```

- [ ] **Step 2: Verify dev server starts**

Run: `cd patient-dashboard-spa && npm run dev`
Expected: Dev server starts on port 5173 without errors.

- [ ] **Step 3: Commit**

```bash
git add patient-dashboard-spa/vite.config.ts
git commit -m "feat(dashboard-spa): add vite proxy rules for legacy iframe URLs"
```

---

## Task 2: SubNav Component

**Files:**
- Create: `patient-dashboard-spa/src/components/SubNav.tsx`

A reusable sub-nav bar that renders `NavLink` elements for all patient tabs. Active tab is styled automatically by React Router.

- [ ] **Step 1: Create SubNav component**

```tsx
import { NavLink, useParams } from 'react-router-dom';

interface SubNavItem {
  label: string;
  to: string;
}

export function SubNav() {
  const { patientId } = useParams<{ patientId: string }>();
  const base = `/patient/${patientId}`;

  const items: SubNavItem[] = [
    { label: 'Dashboard', to: base },
    { label: 'History', to: `${base}/history` },
    { label: 'Issues', to: `${base}/issues` },
    { label: 'Documents', to: `${base}/documents` },
    { label: 'Report', to: `${base}/report` },
    { label: 'Assessments', to: `${base}/assessments` },
    { label: 'Transactions', to: `${base}/transactions` },
    { label: 'Ledger', to: `${base}/ledger` },
    { label: 'External Data', to: `${base}/external-data` },
  ];

  return (
    <div className="bg-white border-bottom px-3 py-1">
      <nav style={{ fontSize: '0.9rem' }}>
        {items.map((item, i) => (
          <NavLink
            key={item.label}
            to={item.to}
            end={item.to === base}
            style={({ isActive }) => ({
              textDecoration: 'none',
              marginRight: i < items.length - 1 ? '16px' : 0,
              color: isActive ? '#212529' : '#6c757d',
              fontWeight: isActive ? 600 : 400,
            })}
          >
            {item.label}
          </NavLink>
        ))}
      </nav>
    </div>
  );
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/components/SubNav.tsx
git commit -m "feat(dashboard-spa): add SubNav component with NavLink routing"
```

---

## Task 3: PatientLayout (Layout Route)

**Files:**
- Create: `patient-dashboard-spa/src/layouts/PatientLayout.tsx`
- Modify: `patient-dashboard-spa/src/pages/PatientDashboardPage.tsx`
- Modify: `patient-dashboard-spa/src/App.tsx`

Extract the patient header, FrameTabBar, title bar, and sub-nav from `PatientDashboardPage` into a shared layout route. The dashboard page becomes a child route that only renders the grid.

- [ ] **Step 1: Create PatientLayout component**

```tsx
import { Outlet, useParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { PatientProvider } from '../context/PatientContext';
import { PatientHeader } from '../components/PatientHeader';
import { FrameTabBar } from '../components/FrameTabBar';
import { SubNav } from '../components/SubNav';
import { fetchPatient, formatPatientName } from '../api/fhir';

export function PatientLayout() {
  const { patientId } = useParams<{ patientId: string }>();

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
      <SubNav />
      <Outlet />
    </PatientProvider>
  );
}
```

- [ ] **Step 2: Simplify PatientDashboardPage**

Remove `PatientProvider`, `PatientHeader`, `FrameTabBar`, title bar, sub-nav, and the `!patientId` guard from `PatientDashboardPage`. It should only render the grid. The patient query for the title bar now lives in `PatientLayout`.

The updated `PatientDashboardPage` should look like this (full file):

```tsx
import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { Responsive, WidthProvider } from 'react-grid-layout/legacy';
import type { LayoutItem, ResponsiveLayouts } from 'react-grid-layout';
import 'react-grid-layout/css/styles.css';
import { AllergiesCard } from '../components/AllergiesCard';
import { ProblemListCard } from '../components/ProblemListCard';
import { MedicationsCard } from '../components/MedicationsCard';
import { PrescriptionsCard } from '../components/PrescriptionsCard';
import { CareTeamCard } from '../components/CareTeamCard';
import { EncounterHistoryCard } from '../components/EncounterHistoryCard';

const ResponsiveGridLayout = WidthProvider(Responsive);

const LAYOUT_KEY = 'patient-dashboard-grid-layout';
const COLLAPSED_KEY = 'patient-dashboard-collapsed';

type GridLayouts = ResponsiveLayouts<string>;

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
  const navigate = useNavigate();
  const [layouts, setLayouts] = useState<GridLayouts>(loadLayouts);
  const [collapsed, setCollapsed] = useState<Set<string>>(loadCollapsed);
  const [savedHeights, setSavedHeights] = useState<Record<string, number>>({});

  function toggleCollapse(cardId: string) {
    const isCollapsed = collapsed.has(cardId);
    const newCollapsed = new Set(collapsed);

    setLayouts((prev) => {
      const lg = prev.lg ?? DEFAULT_LAYOUTS.lg!;
      const updated = lg.map((item) => {
        if (item.i !== cardId) return item;
        if (isCollapsed) {
          return { ...item, h: savedHeights[cardId] ?? DEFAULT_LAYOUTS.lg!.find((d) => d.i === cardId)?.h ?? 7 };
        } else {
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
          <PrescriptionsCard patientId={patientId} collapsed={collapsed.has('prescriptions')} onToggleCollapse={() => toggleCollapse('prescriptions')} />
        </div>
        <div key="encounters" style={{ overflow: 'hidden' }}>
          <EncounterHistoryCard patientId={patientId} collapsed={collapsed.has('encounters')} onToggleCollapse={() => toggleCollapse('encounters')} />
        </div>
        <div key="careteam" style={{ overflow: 'hidden' }}>
          <CareTeamCard patientId={patientId} collapsed={collapsed.has('careteam')} onToggleCollapse={() => toggleCollapse('careteam')} />
        </div>
      </ResponsiveGridLayout>
    </div>
  );
}
```

- [ ] **Step 3: Update App.tsx routing to use layout route**

Replace the flat `/patient/:patientId` route with a nested layout route. The full updated `App.tsx`:

```tsx
import { useEffect, useState, useRef, useCallback } from 'react';
import { Routes, Route, Navigate, Link, useLocation, useNavigate } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useAuth } from 'react-oidc-context';
import { AuthProvider } from './auth/AuthProvider';
import { CallbackPage } from './auth/CallbackPage';
import { LoginPage } from './auth/LoginPage';
import { ProtectedRoute } from './auth/ProtectedRoute';
import { setTokenAccessor } from './api/client';
import { PatientSearchPage } from './pages/PatientSearchPage';
import { PatientDashboardPage } from './pages/PatientDashboardPage';
import { PatientLayout } from './layouts/PatientLayout';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 5 * 60 * 1000,
      retry: 1,
    },
  },
});

const LEGACY_BASE = import.meta.env.VITE_REST_BASE?.replace('/apis/default/api', '') ?? 'https://localhost:9300';

// ... (NavDropdown, menuConfig, and Navbar stay exactly the same — no changes) ...

function AppRoutes() {
  const auth = useAuth();

  useEffect(() => {
    setTokenAccessor(() => auth.user?.access_token);
  }, [auth.user]);

  return (
    <>
    <Navbar />
    <Routes>
      <Route path="/" element={<Navigate to="/patients" replace />} />
      <Route path="/callback" element={<CallbackPage />} />
      <Route path="/login" element={<LoginPage />} />
      <Route
        path="/patients"
        element={
          <ProtectedRoute>
            <PatientSearchPage />
          </ProtectedRoute>
        }
      />
      <Route
        path="/patient/:patientId"
        element={
          <ProtectedRoute>
            <PatientLayout />
          </ProtectedRoute>
        }
      >
        <Route index element={<PatientDashboardPage />} />
      </Route>
    </Routes>
    </>
  );
}

// ... (App component stays exactly the same) ...
```

Key change: the `/patient/:patientId` route now renders `<PatientLayout />` and uses `<Route index>` for the dashboard. We'll add more child routes in later tasks.

- [ ] **Step 4: Verify the app loads and the dashboard renders correctly**

Run: `cd patient-dashboard-spa && npm run dev`
Navigate to `http://localhost:5173/patient/1` (or a valid patient ID).
Expected: Patient header, FrameTabBar, title bar, sub-nav, and grid cards all render. Sub-nav items are clickable links (non-dashboard links will show blank content area since no child routes exist yet).

- [ ] **Step 5: Verify TypeScript compiles**

Run: `cd patient-dashboard-spa && npx tsc --noEmit`
Expected: No type errors.

- [ ] **Step 6: Commit**

```bash
git add patient-dashboard-spa/src/layouts/PatientLayout.tsx \
       patient-dashboard-spa/src/pages/PatientDashboardPage.tsx \
       patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): extract PatientLayout with Outlet routing and SubNav"
```

---

## Task 4: LegacyFrame Component

**Files:**
- Create: `patient-dashboard-spa/src/components/LegacyFrame.tsx`

A full-page iframe embed for legacy PHP tabs. Auto-sizes height to avoid double scrollbars.

- [ ] **Step 1: Create LegacyFrame component**

```tsx
import { useRef, useEffect, useState } from 'react';

interface LegacyFrameProps {
  src: string;
  title?: string;
  minHeight?: number;
}

export function LegacyFrame({ src, title = 'Legacy content', minHeight = 600 }: LegacyFrameProps) {
  const iframeRef = useRef<HTMLIFrameElement>(null);
  const [height, setHeight] = useState(minHeight);

  useEffect(() => {
    const iframe = iframeRef.current;
    if (!iframe) return;

    function handleLoad() {
      try {
        const body = iframe!.contentDocument?.body;
        if (body) {
          setHeight(Math.max(body.scrollHeight + 32, minHeight));
        }
      } catch {
        // Cross-origin: fall back to minHeight
      }
    }

    iframe.addEventListener('load', handleLoad);
    return () => iframe.removeEventListener('load', handleLoad);
  }, [minHeight]);

  return (
    <iframe
      ref={iframeRef}
      src={src}
      title={title}
      style={{
        width: '100%',
        height: `${height}px`,
        border: 'none',
        display: 'block',
      }}
    />
  );
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/components/LegacyFrame.tsx
git commit -m "feat(dashboard-spa): add LegacyFrame component for iframe page embeds"
```

---

## Task 5: LegacyFrameModal Component

**Files:**
- Create: `patient-dashboard-spa/src/components/LegacyFrameModal.tsx`

A Bootstrap modal containing an iframe for legacy edit forms. Listens for `postMessage` from the iframe to detect save events and invalidates React Query caches on close.

- [ ] **Step 1: Create LegacyFrameModal component**

```tsx
import { useEffect, useRef, useCallback } from 'react';

interface LegacyFrameModalProps {
  src: string;
  title: string;
  onClose: () => void;
}

export function LegacyFrameModal({ src, title, onClose }: LegacyFrameModalProps) {
  const backdropRef = useRef<HTMLDivElement>(null);

  const handleMessage = useCallback(
    (event: MessageEvent) => {
      if (event.data?.type === 'form-saved') {
        onClose();
      }
    },
    [onClose],
  );

  useEffect(() => {
    window.addEventListener('message', handleMessage);
    return () => window.removeEventListener('message', handleMessage);
  }, [handleMessage]);

  function handleBackdropClick(e: React.MouseEvent) {
    if (e.target === backdropRef.current) {
      onClose();
    }
  }

  return (
    <div
      ref={backdropRef}
      className="modal d-block"
      tabIndex={-1}
      style={{ backgroundColor: 'rgba(0, 0, 0, 0.5)' }}
      onClick={handleBackdropClick}
    >
      <div className="modal-dialog modal-xl modal-dialog-centered" style={{ maxWidth: '90vw' }}>
        <div className="modal-content">
          <div className="modal-header py-2">
            <h6 className="modal-title">{title}</h6>
            <button type="button" className="btn-close" onClick={onClose} aria-label="Close" />
          </div>
          <div className="modal-body p-0">
            <iframe
              src={src}
              title={title}
              style={{
                width: '100%',
                height: '70vh',
                border: 'none',
                display: 'block',
              }}
            />
          </div>
        </div>
      </div>
    </div>
  );
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/components/LegacyFrameModal.tsx
git commit -m "feat(dashboard-spa): add LegacyFrameModal component for iframe edit forms"
```

---

## Task 6: LegacyTabPage (Generic Iframe Tab)

**Files:**
- Create: `patient-dashboard-spa/src/pages/LegacyTabPage.tsx`
- Modify: `patient-dashboard-spa/src/App.tsx`

A generic page component that maps a route to a legacy PHP URL and renders it in a `LegacyFrame`.

- [ ] **Step 1: Create LegacyTabPage component**

```tsx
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
```

- [ ] **Step 2: Add child routes for all legacy tabs in App.tsx**

In `App.tsx`, add the following child `<Route>` elements inside the `/patient/:patientId` layout route (after the existing `<Route index>` element):

```tsx
import { LegacyTabPage } from './pages/LegacyTabPage';

// Inside the <Route path="/patient/:patientId" ...> element, after <Route index>:
<Route path=":tab" element={<LegacyTabPage />} />
```

**Important:** This catch-all `:tab` route must come **after** all specific child routes (issues, history). We'll add those specific routes in later tasks. For now this catch-all handles: documents, report, assessments, transactions, ledger, external-data.

- [ ] **Step 3: Verify a legacy tab loads**

Run: `cd patient-dashboard-spa && npm run dev`
Navigate to `http://localhost:5173/patient/1/documents`
Expected: The Documents tab is active in the sub-nav. The legacy documents page loads inside an iframe below the sub-nav. (The content may require OpenEMR session auth — if you see a login page in the iframe, that's expected for now since the iframe uses session cookies, not the OIDC token.)

- [ ] **Step 4: Commit**

```bash
git add patient-dashboard-spa/src/pages/LegacyTabPage.tsx \
       patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): add LegacyTabPage and wire iframe routes for all legacy tabs"
```

---

## Task 7: Card Edit Pencil Wiring

**Files:**
- Modify: `patient-dashboard-spa/src/components/AllergiesCard.tsx`
- Modify: `patient-dashboard-spa/src/components/ProblemListCard.tsx`
- Modify: `patient-dashboard-spa/src/components/MedicationsCard.tsx`
- Modify: `patient-dashboard-spa/src/components/PrescriptionsCard.tsx`
- Modify: `patient-dashboard-spa/src/components/EncounterHistoryCard.tsx`
- Modify: `patient-dashboard-spa/src/components/CareTeamCard.tsx`

Add an optional `onEdit` callback prop to each card. When provided, the pencil icon calls it. Cards that navigate to the Issues page (Allergies, Problems, Medications) receive `onEdit` from `PatientDashboardPage` (already wired in Task 3 Step 2). Cards that open iframe modals (Prescriptions, Encounters, CareTeam) will open `LegacyFrameModal` directly.

- [ ] **Step 1: Update AllergiesCard to accept onEdit**

In `AllergiesCard.tsx`, add `onEdit?: () => void` to the `AllergiesCardProps` interface:

```tsx
interface AllergiesCardProps {
  patientId: string;
  collapsed: boolean;
  onToggleCollapse: () => void;
  onEdit?: () => void;
}
```

Update the pencil icon to call `onEdit`:

```tsx
<i
  className="fas fa-pencil-alt fa-sm"
  style={{ position: 'absolute', top: '8px', right: '8px', cursor: 'pointer', color: '#1d4ed8' }}
  title="Edit"
  onClick={onEdit}
/>
```

- [ ] **Step 2: Update ProblemListCard to accept onEdit**

Same pattern as Step 1. Add `onEdit?: () => void` to props interface. Wire the pencil icon's `onClick` to `onEdit`.

- [ ] **Step 3: Update MedicationsCard to accept onEdit**

Same pattern as Step 1. Add `onEdit?: () => void` to props interface. Wire the pencil icon's `onClick` to `onEdit`.

- [ ] **Step 4: Update PrescriptionsCard with LegacyFrameModal for edit**

Add `onEdit?: () => void` to props. Wire pencil icon to `onEdit`. The modal integration for Prescriptions, Encounters, and CareTeam will be handled in `PatientDashboardPage` in the next step.

- [ ] **Step 5: Update EncounterHistoryCard with onEdit prop**

Same pattern. Add `onEdit?: () => void` to props. Wire pencil icon to `onEdit`.

- [ ] **Step 6: Update CareTeamCard with onEdit prop**

Same pattern. Add `onEdit?: () => void` to props. Wire pencil icon to `onEdit`.

- [ ] **Step 7: Wire modal-based edit actions in PatientDashboardPage**

In `PatientDashboardPage.tsx`, add state for modal and wire `onEdit` for Prescriptions, Encounters, and CareTeam cards.

Add imports and state at the top of the component:

```tsx
import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { LegacyFrameModal } from '../components/LegacyFrameModal';

// Inside PatientDashboardPage:
const queryClient = useQueryClient();
const [modalSrc, setModalSrc] = useState<{ src: string; title: string } | null>(null);

function openModal(src: string, title: string) {
  setModalSrc({ src, title });
}

function closeModal() {
  setModalSrc(null);
  // Safety net: invalidate all patient queries on any modal close
  queryClient.invalidateQueries({ queryKey: ['patient', patientId] });
}
```

Wire the card `onEdit` props:

```tsx
<PrescriptionsCard
  patientId={patientId}
  collapsed={collapsed.has('prescriptions')}
  onToggleCollapse={() => toggleCollapse('prescriptions')}
  onEdit={() => openModal(`/interface/patient_file/summary/rx_frameset.php?pid=${patientId}`, 'Prescriptions')}
/>
<EncounterHistoryCard
  patientId={patientId}
  collapsed={collapsed.has('encounters')}
  onToggleCollapse={() => toggleCollapse('encounters')}
  onEdit={() => openModal(`/interface/patient_file/encounter/encounter_top.php?set_pid=${patientId}`, 'Encounters')}
/>
<CareTeamCard
  patientId={patientId}
  collapsed={collapsed.has('careteam')}
  onToggleCollapse={() => toggleCollapse('careteam')}
  onEdit={() => openModal(`/interface/patient_file/summary/care_team.php?pid=${patientId}`, 'Care Team')}
/>
```

Add the modal render at the bottom of the component return, after the closing `</div>` of the grid container:

```tsx
{modalSrc && (
  <LegacyFrameModal
    src={modalSrc.src}
    title={modalSrc.title}
    onClose={closeModal}
  />
)}
```

- [ ] **Step 8: Verify TypeScript compiles**

Run: `cd patient-dashboard-spa && npx tsc --noEmit`
Expected: No type errors.

- [ ] **Step 9: Commit**

```bash
git add patient-dashboard-spa/src/components/AllergiesCard.tsx \
       patient-dashboard-spa/src/components/ProblemListCard.tsx \
       patient-dashboard-spa/src/components/MedicationsCard.tsx \
       patient-dashboard-spa/src/components/PrescriptionsCard.tsx \
       patient-dashboard-spa/src/components/EncounterHistoryCard.tsx \
       patient-dashboard-spa/src/components/CareTeamCard.tsx \
       patient-dashboard-spa/src/pages/PatientDashboardPage.tsx
git commit -m "feat(dashboard-spa): wire card edit pencil icons to navigation and iframe modals"
```

---

## Task 8: Issues API Layer

**Files:**
- Create: `patient-dashboard-spa/src/api/issues.ts`

REST API functions for fetching issues. FHIR handles allergies, conditions, and medications, but surgery and dental issues need the REST `/api/patient/:id/issue` endpoint.

- [ ] **Step 1: Create issues API**

```tsx
import { restFetch } from './client';

export interface Issue {
  id: number;
  title: string;
  type: string;
  subtype?: string;
  diagnosis?: string;
  begdate?: string;
  enddate?: string;
  occurrence?: string;
  outcome?: string;
  severity_al?: string;
  reaction?: string;
  comments?: string;
  activity?: number;
  modifydate?: string;
}

interface IssuesResponse {
  validationErrors: string[];
  internalErrors: string[];
  data: Issue[];
}

export async function fetchIssues(patientId: string): Promise<IssuesResponse> {
  const response = await restFetch(`/patient/${patientId}/issue`);
  return response.json() as Promise<IssuesResponse>;
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/api/issues.ts
git commit -m "feat(dashboard-spa): add REST API client for patient issues"
```

---

## Task 9: Issues Page

**Files:**
- Create: `patient-dashboard-spa/src/pages/IssuesPage.tsx`
- Modify: `patient-dashboard-spa/src/App.tsx`

The Issues page shows a filterable table of patient issues (allergies, medical problems, medications, surgery, dental). Category and status filters come from URL query params. Clicking a row title opens a `LegacyFrameModal` for editing. "+ Add" opens the same modal for creating.

- [ ] **Step 1: Create IssuesPage component**

```tsx
import { useState } from 'react';
import { useParams, useSearchParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { fetchIssues, type Issue } from '../api/issues';
import { LegacyFrameModal } from '../components/LegacyFrameModal';

type Category = 'all' | 'allergy' | 'medical_problem' | 'medication' | 'surgery' | 'dental';
type StatusFilter = 'active' | 'inactive' | 'all';

const CATEGORIES: Array<{ value: Category; label: string }> = [
  { value: 'all', label: 'All' },
  { value: 'allergy', label: 'Allergies' },
  { value: 'medical_problem', label: 'Medical Problems' },
  { value: 'medication', label: 'Medications' },
  { value: 'surgery', label: 'Surgery' },
  { value: 'dental', label: 'Dental' },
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
    setModalSrc({
      src: `/interface/patient_file/summary/add_edit_issue.php?issue=${issue.id}&type=${issue.type}`,
      title: `Edit Issue: ${issue.title}`,
    });
  }

  function openAdd() {
    const type = category === 'all' ? 'medical_problem' : category;
    setModalSrc({
      src: `/interface/patient_file/summary/add_edit_issue.php?issue=0&type=${type}`,
      title: 'Add Issue',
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
              <th>Title</th>
              <th>Type</th>
              <th>Status</th>
              <th>Severity</th>
              <th>Occurrence</th>
              <th>Last Modified</th>
            </tr>
          </thead>
          <tbody>
            {filtered.map((issue) => (
              <tr key={issue.id}>
                <td>
                  <a
                    href="#"
                    onClick={(e) => { e.preventDefault(); openEdit(issue); }}
                    style={{ color: '#1d4ed8' }}
                  >
                    {issue.title}
                  </a>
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
                <td>{issue.severity_al ?? ''}</td>
                <td>{issue.occurrence ?? ''}</td>
                <td>{formatDate(issue.modifydate)}</td>
              </tr>
            ))}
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
```

- [ ] **Step 2: Add Issues route in App.tsx**

Inside the `/patient/:patientId` layout route, add a specific route for issues **before** the catch-all `:tab` route:

```tsx
import { IssuesPage } from './pages/IssuesPage';

// Inside the layout route children, before <Route path=":tab">:
<Route path="issues" element={<IssuesPage />} />
```

- [ ] **Step 3: Verify the Issues page loads**

Run: `cd patient-dashboard-spa && npm run dev`
Navigate to `http://localhost:5173/patient/1/issues`
Expected: Issues tab is active in sub-nav. Category and status filter buttons render. If API is available, issues table populates.

Navigate to `http://localhost:5173/patient/1/issues?category=allergy`
Expected: "Allergies" category button is pre-selected.

- [ ] **Step 4: Verify TypeScript compiles**

Run: `cd patient-dashboard-spa && npx tsc --noEmit`
Expected: No type errors.

- [ ] **Step 5: Commit**

```bash
git add patient-dashboard-spa/src/pages/IssuesPage.tsx \
       patient-dashboard-spa/src/api/issues.ts \
       patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): add Issues page with category/status filters and iframe modal editing"
```

---

## Task 10: History API Layer

**Files:**
- Create: `patient-dashboard-spa/src/api/history.ts`

REST API function for fetching patient history data.

- [ ] **Step 1: Create history API**

```tsx
import { restFetch } from './client';

export interface PatientHistory {
  id?: string;
  tobacco?: string;
  alcohol?: string;
  recreational_drugs?: string;
  exercise_patterns?: string;
  hazardous_activities?: string;
  sleep_patterns?: string;
  seatbelt_use?: string;
  counseling?: string;
  diet?: string;
  coffee?: string;
  history_father?: string;
  history_mother?: string;
  history_siblings?: string;
  history_offspring?: string;
  history_spouse?: string;
  relatives_cancer?: string;
  relatives_tuberculosis?: string;
  relatives_diabetes?: string;
  relatives_high_blood_pressure?: string;
  relatives_heart_problems?: string;
  relatives_stroke?: string;
  relatives_epilepsy?: string;
  relatives_mental_illness?: string;
  relatives_suicide?: string;
  [key: string]: string | undefined;
}

interface HistoryResponse {
  validationErrors: string[];
  internalErrors: string[];
  data: PatientHistory[];
}

export async function fetchPatientHistory(patientId: string): Promise<HistoryResponse> {
  const response = await restFetch(`/patient/${patientId}/history`);
  return response.json() as Promise<HistoryResponse>;
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/api/history.ts
git commit -m "feat(dashboard-spa): add REST API client for patient history"
```

---

## Task 11: History Page

**Files:**
- Create: `patient-dashboard-spa/src/pages/HistoryPage.tsx`
- Modify: `patient-dashboard-spa/src/App.tsx`

Read-only display of patient history data with collapsible sections. "Edit" button opens a `LegacyFrameModal` with the legacy history editor.

- [ ] **Step 1: Create HistoryPage component**

```tsx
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
```

- [ ] **Step 2: Add History route in App.tsx**

Inside the `/patient/:patientId` layout route children, add before the catch-all `:tab` route:

```tsx
import { HistoryPage } from './pages/HistoryPage';

// Inside the layout route children:
<Route path="history" element={<HistoryPage />} />
```

- [ ] **Step 3: Verify the History page loads**

Run: `cd patient-dashboard-spa && npm run dev`
Navigate to `http://localhost:5173/patient/1/history`
Expected: History tab is active in sub-nav. Collapsible sections render with patient history data. "Edit" button opens a modal.

- [ ] **Step 4: Verify TypeScript compiles**

Run: `cd patient-dashboard-spa && npx tsc --noEmit`
Expected: No type errors.

- [ ] **Step 5: Commit**

```bash
git add patient-dashboard-spa/src/pages/HistoryPage.tsx \
       patient-dashboard-spa/src/api/history.ts \
       patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): add History page with collapsible sections and iframe edit modal"
```

---

## Task 12: Final App.tsx Route Assembly & Verification

**Files:**
- Modify: `patient-dashboard-spa/src/App.tsx`

Ensure all routes are correctly assembled in the right order and the full app works end-to-end.

- [ ] **Step 1: Verify the final route structure in App.tsx**

The routes inside the `AppRoutes` component should look like this (other code unchanged):

```tsx
<Routes>
  <Route path="/" element={<Navigate to="/patients" replace />} />
  <Route path="/callback" element={<CallbackPage />} />
  <Route path="/login" element={<LoginPage />} />
  <Route
    path="/patients"
    element={
      <ProtectedRoute>
        <PatientSearchPage />
      </ProtectedRoute>
    }
  />
  <Route
    path="/patient/:patientId"
    element={
      <ProtectedRoute>
        <PatientLayout />
      </ProtectedRoute>
    }
  >
    <Route index element={<PatientDashboardPage />} />
    <Route path="issues" element={<IssuesPage />} />
    <Route path="history" element={<HistoryPage />} />
    <Route path=":tab" element={<LegacyTabPage />} />
  </Route>
</Routes>
```

- [ ] **Step 2: Full end-to-end manual verification**

Run: `cd patient-dashboard-spa && npm run dev`

Test the following flows:
1. `/patient/1` — Dashboard with grid cards renders
2. Click Allergies pencil icon → navigates to `/patient/1/issues?category=allergy`
3. Click Problems pencil icon → navigates to `/patient/1/issues?category=medical_problem`
4. Click Medications pencil icon → navigates to `/patient/1/issues?category=medication`
5. Click Prescriptions pencil icon → opens iframe modal
6. Click Encounters pencil icon → opens iframe modal
7. Click CareTeam pencil icon → opens iframe modal
8. Sub-nav: click History → `/patient/1/history` with sections
9. Sub-nav: click Documents → `/patient/1/documents` with iframe
10. Sub-nav: click each other tab → iframe renders

- [ ] **Step 3: Verify production build**

Run: `cd patient-dashboard-spa && npm run build`
Expected: Build completes without errors. Output in `dist/`.

- [ ] **Step 4: Commit**

```bash
git add patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): finalize route assembly for all sub-nav tabs and card edit actions"
```

---

## Summary of Routes (Final State)

| Route | Component | Type |
|-------|-----------|------|
| `/patient/:id` (index) | `PatientDashboardPage` | React grid |
| `/patient/:id/issues` | `IssuesPage` | React page |
| `/patient/:id/history` | `HistoryPage` | React page |
| `/patient/:id/documents` | `LegacyTabPage` → `LegacyFrame` | Iframe |
| `/patient/:id/report` | `LegacyTabPage` → `LegacyFrame` | Iframe |
| `/patient/:id/assessments` | `LegacyTabPage` → `LegacyFrame` | Iframe |
| `/patient/:id/transactions` | `LegacyTabPage` → `LegacyFrame` | Iframe |
| `/patient/:id/ledger` | `LegacyTabPage` → `LegacyFrame` | Iframe |
| `/patient/:id/external-data` | `LegacyTabPage` → `LegacyFrame` | Iframe |
