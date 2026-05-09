# Patient Dashboard SPA — Sub-Nav & Card Edit Migration Design

**Date:** 2026-05-08
**Branch:** feat/modernize-fe-framework
**Status:** Approved

## Overview

Extend the existing patient-dashboard-spa (React/TypeScript) to support all sub-nav tabs (History, Issues, Documents, etc.) and wire up card edit pencil actions. Uses a hybrid approach: React pages for high-value read views, iframe bridge for complex legacy write forms and lower-priority tabs.

## Architecture: Hybrid React + Iframe Bridge

- **React pages** for read-heavy views where we benefit from SPA UX (Dashboard, Issues, History)
- **Iframe modals** (`LegacyFrameModal`) for complex write forms (Add/Edit Issue, Prescription editor, Care Team editor)
- **Iframe full-page** (`LegacyFrame`) for lower-priority tabs shipped as-is (Documents, Report, Assessments, Transactions, Ledger, External Data)

## Routing

All routes are nested under `/patient/:patientId/`. The patient header and sub-nav bar persist across all tabs via a layout route with `<Outlet />`.

| Tab | Route | Implementation | Tier |
|-----|-------|---------------|------|
| Dashboard | `/patient/:id` (index) | Existing grid cards | Done |
| Issues | `/patient/:id/issues` | React page | 1 |
| History | `/patient/:id/history` | React page | 1 |
| Documents | `/patient/:id/documents` | LegacyFrame iframe | 1 |
| Report | `/patient/:id/report` | LegacyFrame iframe | 2 |
| Assessments | `/patient/:id/assessments` | LegacyFrame iframe | 2 |
| Transactions | `/patient/:id/transactions` | LegacyFrame iframe | 2 |
| Ledger | `/patient/:id/ledger` | LegacyFrame iframe | 3 |
| External Data | `/patient/:id/external-data` | LegacyFrame iframe | 3 |

### Sub-Nav Bar

The existing sub-nav in `PatientDashboardPage.tsx` becomes a shared layout component. Each tab renders as a React Router `NavLink` with active styling. Disabled/placeholder tabs are removed — all tabs become functional.

## Iframe Bridge Components

### LegacyFrame (Full-Page Embed)

For sub-nav tabs that render legacy PHP pages.

```tsx
<LegacyFrame src="/interface/reports/pat_ledger.php?patient_id=100" />
```

**Responsibilities:**
- Renders an `<iframe>` that fills the content area below the sub-nav
- Auto-sizes height to iframe content to avoid double scrollbars (falls back to min-height if cross-origin blocks detection)
- Authentication: relies on shared session cookies (same origin via Vite proxy in dev, same domain in production)

### LegacyFrameModal (Modal Embed)

For edit forms (Add/Edit Issue, Prescription editor, etc.).

```tsx
<LegacyFrameModal
  src="/interface/patient_file/summary/add_edit_issue.php?issue=0&type=allergy"
  title="Add/Edit Issue"
  onClose={() => queryClient.invalidateQueries({ queryKey: ['allergies', patientId] })}
/>
```

**Responsibilities:**
- Renders a Bootstrap modal containing an `<iframe>`
- Listens for `postMessage` from the iframe to detect save events
- On close (save or cancel): calls `onClose` callback to invalidate React Query caches
- Fallback: always refetch on modal close regardless of whether a `postMessage` was received

### Iframe-to-SPA Communication

- Legacy forms that need to signal the SPA inject a small script that calls `window.parent.postMessage({ type: 'form-saved', resource: 'allergy' }, '*')` on submit
- The `LegacyFrameModal` component listens for `message` events and invalidates the appropriate queries
- Safety net: on modal close, always invalidate relevant queries

## Issues Page (React)

The highest-value new page. Powers both the "Issues" sub-nav tab and card edit pencil navigation for Allergies, Medical Problems, and Medications.

### URL

`/patient/:id/issues?category=allergy|medical_problem|medication|surgery|dental&status=active|inactive|all`

### Layout

- **Category filter bar** — button group: All, Allergies, Medical Problems, Medications, Surgery, Dental. Pre-selected when navigated from a card edit pencil via `?category=` query param.
- **Status filter** — toggle: Active (default), Inactive, All
- **Action bar** — "+ Add" button (opens LegacyFrameModal with `add_edit_issue.php?issue=0&type={category}`), "Delete" button (bulk delete selected rows)
- **Issues table** — columns:
  - Checkbox (bulk select)
  - Expand arrow (toggles inline detail panel)
  - Title (clickable, opens LegacyFrameModal with `add_edit_issue.php?issue={id}&type={type}`)
  - Status badge (Active/Inactive/Resolved)
  - Severity
  - Reaction (for allergies)
  - Occurrence
  - Last Modified date

### Data Sources

- Allergies: FHIR `AllergyIntolerance?patient={id}`
- Medical Problems: FHIR `Condition?patient={id}`
- Medications: FHIR `MedicationRequest?patient={id}`
- Surgery, Dental, other types: REST API `/api/patient/{id}/issue` (FHIR doesn't cover these cleanly)

### Interaction Flow

1. Card edit pencil click → `navigate('/patient/:id/issues?category=allergy')`
2. Page reads `category` query param, pre-selects filter
3. Click row title → `LegacyFrameModal` with `add_edit_issue.php?issue={id}&type={type}`
4. Click "+ Add" → `LegacyFrameModal` with `add_edit_issue.php?issue=0&type={category}`
5. On modal close → invalidate React Query caches (both Issues page queries and Dashboard card queries)

## History Page (React)

Read-only display of patient lifestyle and medical history, mirroring `history.php`.

### URL

`/patient/:id/history`

### Layout

Sections organized by category, each collapsible:

- **Exams** — Breast Exam, Cardiac Echo, ECG, Mammogram, Physical Exam, Prostate Exam, Retinal Exam, etc. Each shows status (Normal/Abnormal/N/A) and date.
- **Vaccinations** — Flu, Pneumonia. Same status/date pattern.
- **Lab Results** — LDL, Hemoglobin, PSA with values and dates.
- **Lifestyle** — Smoking, alcohol, drug use, exercise, diet.
- **Family History** — Structured family medical history.
- **Surgical History** — Past surgeries with dates.

Sections with no data show "No data recorded" and collapse by default.

### Data Source

REST API: `/api/patient/{id}/history` (the FHIR resources don't map cleanly to OpenEMR's `history_data` table structure).

### Edit Flow

"Edit" button at top of page → `LegacyFrameModal` with `history.php` in edit mode. On close, invalidate history query.

## Iframe Sub-Nav Tabs (Tier 2 & 3)

Each renders `<LegacyFrame>` with the appropriate legacy URL:

| Tab | Legacy URL |
|-----|-----------|
| Documents | `/controller.php?document&list&patient_id={pid}` |
| Report | `/interface/patient_file/report/patient_report.php?pid={pid}` |
| Assessments | `/interface/patient_file/history/history_sdoh_widget.php?pid={pid}` |
| Transactions | `/interface/patient_file/transaction/transactions.php?pid={pid}` |
| Ledger | `/interface/reports/pat_ledger.php?patient_id={pid}` |
| External Data | `/interface/reports/external_data.php?pid={pid}` |

## Card Edit Pencil Mapping

| Card | Action Type | Target |
|------|------------|--------|
| Allergies | Navigate | `/patient/:id/issues?category=allergy` |
| Medical Problems | Navigate | `/patient/:id/issues?category=medical_problem` |
| Medications | Navigate | `/patient/:id/issues?category=medication` |
| Prescriptions | Iframe modal | Legacy prescription editor via `LegacyFrameModal` |
| Encounter History | Iframe modal | Legacy encounter page via `LegacyFrameModal` (future: native encounter view) |
| Care Team | Iframe modal | Legacy care team edit form via `LegacyFrameModal` |

Each card component receives an `onEdit` prop. `PatientDashboardPage` wires it to either `navigate()` or a modal open function.

## Data Refresh Strategy

- **Iframe modal close** → `queryClient.invalidateQueries()` for the relevant resource keys
- **Navigation back to Dashboard** → React Query stale time (5 min) handles background refresh
- **Issues page saves** → invalidate both Issues page queries and Dashboard card queries for immediate consistency

## Implementation Tiers

### Tier 1 (Ship First)
1. Refactor routing: layout route with `<Outlet />`, shared sub-nav component
2. Build `LegacyFrame` and `LegacyFrameModal` components
3. Build Issues page (React) with category/status filters and iframe modal for Add/Edit
4. Build History page (React) with iframe modal for Edit
5. Wire Documents tab as `LegacyFrame` iframe
6. Wire card edit pencils (`onEdit` props)

### Tier 2
7. Wire Report, Assessments, Transactions tabs as `LegacyFrame` iframes

### Tier 3
8. Wire Ledger, External Data tabs as `LegacyFrame` iframes

### Future (Beyond This Spec)
- Replace iframe forms with native React forms
- Native encounter view/editor
- Replace iframe tabs with React pages as needed
