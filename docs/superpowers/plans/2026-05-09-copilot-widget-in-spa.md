# Mount Clinical Co-Pilot Widget Inside Patient Dashboard SPA — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Restore the Clinical Co-Pilot floating chat widget on the patient view now that the SPA replaces the legacy `demographics.php` dashboard. The widget must appear bottom-right on every SPA route under `/patient-dashboard/patient/:patientId/*` while reusing the existing 3,357-line vanilla JS widget verbatim.

**Architecture:** The SPA mounts a thin React wrapper component (`<CopilotWidget>`) inside `PatientLayout`. On first mount, the wrapper lazy-injects the existing widget assets (`copilot-chat.css`, `copilot-chat-utils.js`, `copilot-chat.js`) from the OpenEMR webroot into the SPA's `document`, plus a `<div id="clinical-copilot-root">` carrying `data-pid` / `data-api-csrf` / `data-web-root`. The widget IIFE finds that root and renders the same fixed-position floating panel it produced under the legacy dashboard. Patient switches inside the SPA call `window.ClinicalCopilot.reinit(pid, apiCsrf)` (the existing reinit contract from `CopilotController::renderWidget`). To get the API CSRF token, `interface/session_bridge.php` is extended to return it alongside the existing `pid` and `patient_uuid` fields.

**Supersedes:** [`docs/superpowers/specs/2026-05-09-copilot-spa-integration-design.md`](../specs/2026-05-09-copilot-spa-integration-design.md) (full React port). That earlier spec proposed re-implementing every widget feature as React components — we chose asset reuse instead because the existing JS already implements chat, citations, PDF viewer with bbox highlights, document upload, history, briefing, feedback, suggested prompts, and minimize/expand state. Porting all of that to React is an order of magnitude more work for no user-visible benefit on the SPA-only deployment.

**Tech Stack:** React 19, TypeScript 5.7, existing vanilla JS widget (`oe-module-clinical-copilot/public/`), OpenEMR session bridge (`interface/session_bridge.php`), `CsrfUtils::collectCsrfToken($session, 'api')`.

---

## Scope

### In Scope

- Lazy-load the existing widget assets into the SPA `document` once per page load
- Mount `<div id="clinical-copilot-root">` with the dataset attributes the widget IIFE reads
- Wire patient-switch reinit
- Extend `session_bridge.php` to return `api_csrf`
- Plumb `api_csrf` through `sessionBridgeFlight.ts` so the SPA can hand it to the widget

### Out of Scope

- Any change to `copilot-chat.js`, `copilot-chat-utils.js`, `copilot-chat.css`, or `copilot-chat-utils.test.js` / `copilot-chat.test.js`
- Any change to `Bootstrap.php` (its `EVENT_RENDER_POST_PAGELOAD` listener still works for any non-SPA page that fires it — kept as a fallback)
- Any change to `CopilotController::renderWidget` (still used by the legacy injection path)
- Cross-tab persistence: per option B, the widget appears only on the SPA dashboard iframe. Clicking other OpenEMR top-tab targets (Encounter, Documents, etc.) unloads the iframe → widget gone, by design
- Porting the widget to React (explicitly rejected — see Supersedes note)
- Changes to the Python sidecar
- New copilot features

---

## File Map

| Action | File | Responsibility |
|--------|------|----------------|
| Create | `patient-dashboard-spa/src/components/CopilotWidget.tsx` | React wrapper that creates `#clinical-copilot-root`, lazy-loads widget assets, calls reinit on prop change |
| Create | `patient-dashboard-spa/src/api/copilotWidgetAssets.ts` | Module-singleton helper that loads CSS link + 2 script tags exactly once per page load |
| Modify | `patient-dashboard-spa/src/auth/sessionBridgeFlight.ts` | Extend `BridgeResult` with `apiCsrf?: string`; parse `api_csrf` from JSON response |
| Modify | `patient-dashboard-spa/src/layouts/PatientLayout.tsx` | Mount `<CopilotWidget pid={legacyPid} apiCsrf={apiCsrf} />` once those are resolved |
| Modify | `interface/session_bridge.php` | Add `api_csrf` to both the `status: ok` and `status: launch` response payloads using `CsrfUtils::collectCsrfToken($session, 'api')` |
| Create | `patient-dashboard-spa/src/components/CopilotWidget.test.tsx` | Vitest tests: assets load once across remounts, reinit fires on pid change, root div carries the right dataset |

---

### Task 1: Extend session_bridge.php to return the API CSRF token

**Files:**
- Modify: `interface/session_bridge.php`

The legacy widget pulls its CSRF token from `data-api-csrf` on `#clinical-copilot-root`, populated server-side via `CsrfUtils::collectCsrfToken($session, 'api')`. The SPA can't read PHP server-side, so the same token must flow through `session_bridge.php` (which is already called by the SPA on every patient-view load and which already calls `CsrfUtils::setupCsrfKey($session)`).

- [ ] **Step 1.1: Compute the API CSRF token after CSRF key setup**

In both response branches (the `status: ok` early-return for valid existing sessions, and the `status: ok` path after `AuthUtils::setUserSessionVariables`), call `CsrfUtils::collectCsrfToken($session, 'api')` and merge into the JSON output:

```php
$apiCsrf = CsrfUtils::collectCsrfToken($session, 'api');
header('Content-Type: application/json');
echo json_encode(array_merge(
    ['status' => 'ok', 'api_csrf' => $apiCsrf],
    $resolveSessionPatient(),
));
exit;
```

The `status: launch` branch (for users without a token but with a valid PHP session who need a SMART launch token) does NOT need `api_csrf` — the SPA will redo the bridge call after OIDC completes.

- [ ] **Step 1.2: Sanity check via PHP-fpm**

```bash
docker compose exec openemr php -l interface/session_bridge.php
```

---

### Task 2: Plumb api_csrf through sessionBridgeFlight.ts

**Files:**
- Modify: `patient-dashboard-spa/src/auth/sessionBridgeFlight.ts`

- [ ] **Step 2.1: Extend `BridgeResult`**

```typescript
type BridgeResult = {
  ok: boolean;
  status: number;
  bridgeError?: string;
  patientUuid?: string;
  pid?: string;
  apiCsrf?: string;
};
```

- [ ] **Step 2.2: Extend the response parser**

Update `parseBridgeResponse` return type and the `body?.status === 'ok'` branch:

```typescript
if (body?.status === 'ok') {
  return {
    ok: true,
    status: res.status,
    patientUuid: body.patient_uuid,
    pid: body.pid,
    apiCsrf: typeof body.api_csrf === 'string' ? body.api_csrf : undefined,
  };
}
```

The field is optional so older OpenEMR builds (without Task 1 deployed) don't break the SPA.

---

### Task 3: Module-singleton asset loader

**Files:**
- Create: `patient-dashboard-spa/src/api/copilotWidgetAssets.ts`

The widget IIFE in `copilot-chat.js` registers itself as `window.ClinicalCopilot` and looks for `#clinical-copilot-root`. Loading the script twice would create two widget instances. We need a module-singleton that loads each asset exactly once per page lifetime, keyed by the URL we computed.

- [ ] **Step 3.1: Implement the loader**

```typescript
// patient-dashboard-spa/src/api/copilotWidgetAssets.ts

const COPILOT_BASE = '/interface/modules/custom_modules/oe-module-clinical-copilot/public';

let loadPromise: Promise<void> | null = null;

/**
 * Lazy-load the legacy copilot-chat widget assets exactly once per page.
 *
 * Loading more than once would re-execute the IIFE in copilot-chat.js and
 * create a second widget tree. The returned Promise resolves after both
 * scripts have fired their onload events.
 */
export function loadCopilotWidgetAssets(): Promise<void> {
  if (loadPromise) {
    return loadPromise;
  }

  loadPromise = (async () => {
    if (!document.getElementById('clinical-copilot-css')) {
      const link = document.createElement('link');
      link.id = 'clinical-copilot-css';
      link.rel = 'stylesheet';
      link.href = `${COPILOT_BASE}/css/copilot-chat.css`;
      document.head.appendChild(link);
    }

    await loadScript(`${COPILOT_BASE}/js/copilot-chat-utils.js`, 'clinical-copilot-utils');
    await loadScript(`${COPILOT_BASE}/js/copilot-chat.js`, 'clinical-copilot-main');
  })();

  return loadPromise;
}

function loadScript(src: string, id: string): Promise<void> {
  return new Promise((resolve, reject) => {
    if (document.getElementById(id)) {
      resolve();
      return;
    }
    const s = document.createElement('script');
    s.id = id;
    s.src = src;
    s.async = false; // preserve execution order: utils before main
    s.onload = () => resolve();
    s.onerror = () => reject(new Error(`Failed to load ${src}`));
    document.body.appendChild(s);
  });
}
```

`async = false` matters: the IIFE in `copilot-chat.js` references `window.CopilotChatUtils` set up by `copilot-chat-utils.js`, so the order is non-negotiable.

---

### Task 4: CopilotWidget React component

**Files:**
- Create: `patient-dashboard-spa/src/components/CopilotWidget.tsx`

The component is intentionally small. It manages two side effects:
1. Mounting `#clinical-copilot-root` with the right dataset and triggering asset load
2. Calling `window.ClinicalCopilot.reinit(pid, apiCsrf)` when those props change

- [ ] **Step 4.1: Implement the wrapper**

```typescript
// patient-dashboard-spa/src/components/CopilotWidget.tsx

import { useEffect } from 'react';

import { loadCopilotWidgetAssets } from '../api/copilotWidgetAssets';

interface ClinicalCopilotApi {
  reinit?: (pid: string, apiCsrf: string) => void;
}

declare global {
  interface Window {
    ClinicalCopilot?: ClinicalCopilotApi;
  }
}

interface Props {
  /** Numeric OpenEMR pid (the widget's API endpoints expect this, not the FHIR UUID). */
  pid: string;
  /** API CSRF token from session_bridge.php (subject "api"). */
  apiCsrf: string;
  /** Path prefix the widget prepends to /controller.php?... and /apis/default/...; '' = same origin root. */
  webRoot?: string;
}

const ROOT_ID = 'clinical-copilot-root';

export function CopilotWidget({ pid, apiCsrf, webRoot = '' }: Props): null {
  // Stage 1: ensure the root div exists with the latest dataset attributes.
  // The widget IIFE reads these on first init; reinit handles subsequent
  // updates without touching the dataset (it accepts pid + csrf as args).
  useEffect(() => {
    let root = document.getElementById(ROOT_ID);
    if (!root) {
      root = document.createElement('div');
      root.id = ROOT_ID;
      document.body.appendChild(root);
    }
    root.dataset.pid = pid;
    root.dataset.apiCsrf = apiCsrf;
    root.dataset.webRoot = webRoot;

    let cancelled = false;

    loadCopilotWidgetAssets().then(() => {
      if (cancelled) return;
      // If the IIFE has already mounted (subsequent renders or remounts),
      // reinit it for the new patient/csrf without reloading scripts.
      window.ClinicalCopilot?.reinit?.(pid, apiCsrf);
    }).catch(() => {
      // Asset load failure is non-fatal — the widget simply won't appear.
      // Errors are surfaced by the existing widget's own error handling
      // once any of its API calls run.
    });

    return () => {
      cancelled = true;
    };
  }, [pid, apiCsrf, webRoot]);

  // Headless: the widget creates and styles its own DOM. We do not render
  // anything via React.
  return null;
}
```

The cleanup intentionally does NOT remove the root div or scripts. The legacy widget's IIFE registers global handlers, listeners, sessionStorage keys, and a fixed-position panel; tearing those down on unmount risks orphaned listeners or duplicate widgets if the user re-enters the SPA. Hiding/showing is handled by the widget's own minimize state.

If the user navigates to a non-patient SPA route the widget remains visible bottom-right — this matches the legacy behavior where the widget persisted across patient pages. Navigating to a different patient updates the dataset + calls `reinit`.

---

### Task 5: Mount in PatientLayout

**Files:**
- Modify: `patient-dashboard-spa/src/layouts/PatientLayout.tsx`

Mounting at the layout (not at `PatientDashboardPage`) means the widget survives navigation between Dashboard / History / Issues / LegacyTabPage inside the SPA — same UX as a sidebar that follows the patient context.

- [ ] **Step 5.1: Resolve legacyPid and apiCsrf at the layout level**

`PatientDashboardPage` already runs `legacyPidQuery`. Lift the same query into `PatientLayout` (or its parent) so the layout can read both values. The `apiCsrf` comes from the existing session-bridge call (Task 2).

The simplest plumbing: the existing `App.tsx` (or wherever `fetchSessionBridgeOnce` is invoked after auth) already stores its `BridgeResult` somewhere. Surface `apiCsrf` from that store to `PatientLayout` via context or a small hook (`useApiCsrf()`).

- [ ] **Step 5.2: Render the widget**

```tsx
// inside PatientLayout, after the JSX block that renders <Outlet />:
{legacyPid && apiCsrf && (
  <CopilotWidget pid={legacyPid} apiCsrf={apiCsrf} />
)}
```

- [ ] **Step 5.3: Confirm `embedded` mode does not interfere**

`PatientLayout` already checks `isEmbeddedMode()` to hide the SPA's own header / FrameTabBar when embedded. The CopilotWidget is independent of that flag — render it in both standalone and embedded modes.

---

### Task 6: Component tests

**Files:**
- Create: `patient-dashboard-spa/src/components/CopilotWidget.test.tsx`

Run via the SPA's existing Vitest setup. Tests stub `loadCopilotWidgetAssets` and `window.ClinicalCopilot` to avoid a real network fetch.

- [ ] **Step 6.1: Test 1 — root div is created with correct dataset**

```tsx
it('creates #clinical-copilot-root with pid and apiCsrf datasets', () => {
  render(<CopilotWidget pid="42" apiCsrf="abc123" />);
  const root = document.getElementById('clinical-copilot-root');
  expect(root).not.toBeNull();
  expect(root!.dataset.pid).toBe('42');
  expect(root!.dataset.apiCsrf).toBe('abc123');
});
```

- [ ] **Step 6.2: Test 2 — assets load exactly once across remounts**

Mock `loadCopilotWidgetAssets` to count calls. Render and unmount the component twice. Assert call count is 2 (the function is called every effect; the singleton inside is what dedups). Assert no duplicate `<script id="clinical-copilot-main">` is appended to `document.body`.

- [ ] **Step 6.3: Test 3 — reinit fires on pid change after assets are loaded**

Stub `window.ClinicalCopilot = { reinit: vi.fn() }`. Render with `pid="1"`, then re-render with `pid="2"`. After the next microtask, assert `reinit` was called with `('2', ...)`.

- [ ] **Step 6.4: Test 4 — reinit is NOT called when assets failed to load**

Mock `loadCopilotWidgetAssets` to reject. Assert `window.ClinicalCopilot.reinit` is never called and no error escapes (the `.catch()` swallows it).

---

### Task 7: Manual smoke test

- [ ] **Step 7.1:** Build the SPA: `cd patient-dashboard-spa && VITE_BASE_PATH=/patient-dashboard npm run build`
- [ ] **Step 7.2:** Deploy to OpenEMR (rm -rf existing; copy `dist/*`)
- [ ] **Step 7.3:** Open https://localhost:9300, log in, select a patient
- [ ] **Step 7.4:** Confirm copilot panel appears bottom-right when the Dashboard tab loads
- [ ] **Step 7.5:** Click "Brief me on this patient" — confirm response renders with citations
- [ ] **Step 7.6:** Switch to a different patient — confirm widget persists and reflects the new patient (briefing for the new patient, conversation history scoped to new pid)
- [ ] **Step 7.7:** Navigate within the SPA (Dashboard → History) — confirm widget remains visible and conversation state is preserved
- [ ] **Step 7.8:** Click another top-level OpenEMR tab (Encounter / Documents / etc.) — confirm widget disappears (expected — option B)
- [ ] **Step 7.9:** Return to the Dashboard tab — confirm widget reappears with the same conversation state restored from localStorage

---

## Risks and Notes

- **Asset path coupling:** `COPILOT_BASE` is hardcoded in `copilotWidgetAssets.ts`. If the OpenEMR module path changes, the SPA breaks silently. Acceptable trade-off — the path is stable and changing it would break the legacy injection path too.
- **CORS / same-origin assumption:** The asset URLs are same-origin because the SPA is served from `/patient-dashboard/` on the same OpenEMR host. Standalone Railway deployment of the SPA (separate origin) would not have these assets — the widget simply won't load there. If standalone-mode copilot becomes a requirement, revisit the React-port spec.
- **CSRF token rotation:** The api CSRF token is a deterministic HMAC of `'api'` against the session's `csrf_private_key`, which is stable across the session. No rotation handling needed within a session.
- **Bootstrap.php fallback:** Left intact intentionally. Any OpenEMR page that still loads `demographics.php` (e.g. linking to a patient without going through the SPA-rendered Dashboard) continues to inject the widget at top-level the legacy way. The two paths do not collide because each instantiates its own `#clinical-copilot-root` only if missing.
