# Embed Clinical Copilot in Patient Dashboard SPA — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Load the existing vanilla JS clinical copilot chat widget inside the React patient dashboard SPA so it appears as a floating panel on the dashboard page.

**Architecture:** A React wrapper component (`ClinicalCopilot.tsx`) injects the copilot's CSS and JS files via DOM manipulation in a `useEffect`. The PHP session bridge is extended to return an API CSRF token so the widget can authenticate its API calls. No changes to the copilot's own JS/CSS/backend code.

**Tech Stack:** React 19, TypeScript, vanilla JS (existing widget), PHP (session bridge)

---

### Task 1: Add CSRF token to session bridge PHP response

The copilot widget needs an `APICSRFTOKEN` header on every API call. The session bridge already establishes the PHP session and initializes CSRF keys, but doesn't return the token. Add it.

**Files:**
- Modify: `interface/session_bridge.php` (lines 101-105, 216-217, 239-240)

- [ ] **Step 1: Add the CSRF token to the launch-token response (line 101-105)**

In `interface/session_bridge.php`, find:

```php
        header('Content-Type: application/json');
        echo json_encode(array_merge(
            ['status' => 'launch', 'launch' => $serialized],
            $patientInfo
        ));
```

Replace with:

```php
        header('Content-Type: application/json');
        echo json_encode(array_merge(
            [
                'status' => 'launch',
                'launch' => $serialized,
                'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api'),
            ],
            $patientInfo
        ));
```

- [ ] **Step 2: Add the CSRF token to the session-already-valid response (line 216-217)**

Find:

```php
    header('Content-Type: application/json');
    echo json_encode(array_merge(['status' => 'ok'], $resolveSessionPatient()));
```

(This is the first `'status' => 'ok'` block, inside the `if ($session->get('authUser') === $userRow['username']...)` check.)

Replace with:

```php
    header('Content-Type: application/json');
    echo json_encode(array_merge(
        ['status' => 'ok', 'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api')],
        $resolveSessionPatient()
    ));
```

- [ ] **Step 3: Add the CSRF token to the new-session response (line 239-240)**

Find (at the end of the file):

```php
header('Content-Type: application/json');
echo json_encode(array_merge(['status' => 'ok'], $resolveSessionPatient()));
```

Replace with:

```php
header('Content-Type: application/json');
echo json_encode(array_merge(
    ['status' => 'ok', 'api_csrf_token' => CsrfUtils::collectCsrfToken($session, 'api')],
    $resolveSessionPatient()
));
```

- [ ] **Step 4: Verify the change works**

Run:

```bash
curl -s -X POST https://localhost:9300/interface/session_bridge.php \
  -H "Authorization: Bearer <token>" \
  -d "token=<token>" -k | python3 -m json.tool
```

Expected: JSON response includes `"api_csrf_token": "<some-hash-string>"` alongside `status`, `pid`, `patient_uuid`.

- [ ] **Step 5: Commit**

```bash
git add interface/session_bridge.php
git commit -m "feat(session-bridge): include api_csrf_token in JSON response for copilot widget"
```

---

### Task 2: Expose CSRF token in session bridge TypeScript client

Add `apiCsrfToken` to the `BridgeResult` type and parse it from the response.

**Files:**
- Modify: `patient-dashboard-spa/src/auth/sessionBridgeFlight.ts`

- [ ] **Step 1: Add `apiCsrfToken` to the `BridgeResult` type (line 7)**

In `patient-dashboard-spa/src/auth/sessionBridgeFlight.ts`, find:

```typescript
type BridgeResult = { ok: boolean; status: number; bridgeError?: string; patientUuid?: string; pid?: string };
```

Replace with:

```typescript
type BridgeResult = { ok: boolean; status: number; bridgeError?: string; patientUuid?: string; pid?: string; apiCsrfToken?: string };
```

- [ ] **Step 2: Add `api_csrf_token` to the parsed response type (line 25-28)**

Find:

```typescript
function parseBridgeResponse(text: string): { status?: string; error?: string; patient_uuid?: string; pid?: string } | null {
  try {
    return JSON.parse(text) as { status?: string; error?: string; patient_uuid?: string; pid?: string };
```

Replace with:

```typescript
function parseBridgeResponse(text: string): { status?: string; error?: string; patient_uuid?: string; pid?: string; api_csrf_token?: string } | null {
  try {
    return JSON.parse(text) as { status?: string; error?: string; patient_uuid?: string; pid?: string; api_csrf_token?: string };
```

- [ ] **Step 3: Include `apiCsrfToken` in the success return (line 64-65)**

Find:

```typescript
      if (body?.status === 'ok') {
        return { ok: true, status: res.status, patientUuid: body.patient_uuid, pid: body.pid };
      }
```

Replace with:

```typescript
      if (body?.status === 'ok') {
        return { ok: true, status: res.status, patientUuid: body.patient_uuid, pid: body.pid, apiCsrfToken: body.api_csrf_token };
      }
```

- [ ] **Step 4: Also handle the `launch` status (the session bridge returns `status: 'launch'` in embedded mode)**

Find (around line 64, inside the `.then` callback, just after the `'ok'` check):

```typescript
      return {
        ok: false,
        status: res.status,
        bridgeError:
```

Insert before it:

```typescript
      if (body?.status === 'launch') {
        return { ok: true, status: res.status, patientUuid: body.patient_uuid, pid: body.pid, apiCsrfToken: body.api_csrf_token };
      }

```

- [ ] **Step 5: Type-check**

Run:

```bash
cd patient-dashboard-spa && npx tsc --noEmit
```

Expected: No errors.

- [ ] **Step 6: Commit**

```bash
git add patient-dashboard-spa/src/auth/sessionBridgeFlight.ts
git commit -m "feat(session-bridge-ts): expose apiCsrfToken from session bridge response"
```

---

### Task 3: Create the ClinicalCopilot React wrapper component

This component injects the vanilla JS widget's CSS and JS into the DOM, configured with the patient's legacy PID and CSRF token.

**Files:**
- Create: `patient-dashboard-spa/src/components/ClinicalCopilot.tsx`

- [ ] **Step 1: Create the component file**

Create `patient-dashboard-spa/src/components/ClinicalCopilot.tsx` with the following content:

```tsx
import { useEffect, useRef } from 'react';
import { useAuth } from 'react-oidc-context';
import { fetchSessionBridgeOnce } from '../auth/sessionBridgeFlight';

interface ClinicalCopilotProps {
  pid: string;
}

const MODULE_BASE = '/interface/modules/custom_modules/oe-module-clinical-copilot/public';

export function ClinicalCopilot({ pid }: ClinicalCopilotProps) {
  const auth = useAuth();
  const cleanedUp = useRef(false);

  useEffect(() => {
    if (!pid || !auth.user?.access_token) return;

    cleanedUp.current = false;
    let rootEl: HTMLDivElement | null = null;
    let cssLink: HTMLLinkElement | null = null;
    let utilsScript: HTMLScriptElement | null = null;
    let mainScript: HTMLScriptElement | null = null;

    async function inject() {
      const bridge = await fetchSessionBridgeOnce(auth.user!.access_token!);
      if (cleanedUp.current) return;

      const csrfToken = bridge.apiCsrfToken ?? '';

      // Guard against StrictMode double-mount
      const existing = document.getElementById('clinical-copilot-root');
      if (existing) {
        // Widget already exists — reinit with current patient
        // eslint-disable-next-line @typescript-eslint/no-explicit-any
        const copilot = (window as any).ClinicalCopilot;
        if (copilot?.reinit) {
          copilot.reinit(pid, csrfToken);
        } else {
          existing.dataset.pid = pid;
          existing.dataset.apiCsrf = csrfToken;
        }
        return;
      }

      // Create root div
      rootEl = document.createElement('div');
      rootEl.id = 'clinical-copilot-root';
      rootEl.dataset.pid = pid;
      rootEl.dataset.apiCsrf = csrfToken;
      rootEl.dataset.webRoot = '';
      document.body.appendChild(rootEl);

      // Inject CSS
      cssLink = document.createElement('link');
      cssLink.id = 'clinical-copilot-css';
      cssLink.rel = 'stylesheet';
      cssLink.href = `${MODULE_BASE}/css/copilot-chat.css`;
      document.head.appendChild(cssLink);

      // Inject utils script, then main script on load
      utilsScript = document.createElement('script');
      utilsScript.src = `${MODULE_BASE}/js/copilot-chat-utils.js`;
      utilsScript.onload = () => {
        if (cleanedUp.current) return;
        mainScript = document.createElement('script');
        mainScript.src = `${MODULE_BASE}/js/copilot-chat.js`;
        document.body.appendChild(mainScript);
      };
      utilsScript.onerror = () => {
        if (cleanedUp.current) return;
        mainScript = document.createElement('script');
        mainScript.src = `${MODULE_BASE}/js/copilot-chat.js`;
        document.body.appendChild(mainScript);
      };
      document.body.appendChild(utilsScript);
    }

    inject();

    return () => {
      cleanedUp.current = true;
      if (rootEl) { rootEl.remove(); rootEl = null; }
      if (cssLink) { cssLink.remove(); cssLink = null; }
      if (utilsScript) { utilsScript.remove(); utilsScript = null; }
      if (mainScript) { mainScript.remove(); mainScript = null; }
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      delete (window as any).ClinicalCopilot;
      // eslint-disable-next-line @typescript-eslint/no-explicit-any
      delete (window as any).CopilotChatUtils;
    };
  }, [pid, auth.user?.access_token]);

  // This component renders nothing — the widget manages its own DOM on document.body.
  return null;
}
```

- [ ] **Step 2: Type-check**

Run:

```bash
cd patient-dashboard-spa && npx tsc --noEmit
```

Expected: No errors.

- [ ] **Step 3: Commit**

```bash
git add patient-dashboard-spa/src/components/ClinicalCopilot.tsx
git commit -m "feat(copilot): add ClinicalCopilot React wrapper component"
```

---

### Task 4: Render the copilot on the dashboard page

Add `<ClinicalCopilot>` to `PatientDashboardPage` so the widget appears when the dashboard loads with a resolved legacy PID.

**Files:**
- Modify: `patient-dashboard-spa/src/pages/PatientDashboardPage.tsx`

- [ ] **Step 1: Add the import (after line 17)**

In `patient-dashboard-spa/src/pages/PatientDashboardPage.tsx`, find:

```typescript
import { LegacyFrameModal } from '../components/LegacyFrameModal';
```

Add after it:

```typescript
import { ClinicalCopilot } from '../components/ClinicalCopilot';
```

- [ ] **Step 2: Render the component (before the closing `</>` on line 229)**

Find:

```tsx
    {modalSrc && (
      <LegacyFrameModal
        src={modalSrc.src}
        title={modalSrc.title}
        onClose={closeModal}
      />
    )}
    </>
```

Replace with:

```tsx
    {modalSrc && (
      <LegacyFrameModal
        src={modalSrc.src}
        title={modalSrc.title}
        onClose={closeModal}
      />
    )}
    {legacyPidQuery.data && <ClinicalCopilot pid={legacyPidQuery.data} />}
    </>
```

- [ ] **Step 3: Type-check**

Run:

```bash
cd patient-dashboard-spa && npx tsc --noEmit
```

Expected: No errors.

- [ ] **Step 4: Build the SPA**

Run:

```bash
export NVM_DIR="$HOME/.nvm" && [ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh" && nvm use 20
cd patient-dashboard-spa && VITE_BASE_PATH=/patient-dashboard/ npm run build
```

Expected: Build succeeds with `dist/` output.

- [ ] **Step 5: Deploy to Docker**

Run:

```bash
cd docker/development-easy
docker compose cp ../../patient-dashboard-spa/dist/. openemr:/var/www/localhost/htdocs/openemr/patient-dashboard/
```

- [ ] **Step 6: Manual verification**

1. Open `https://localhost:9300/` and log in as `admin`/`pass`
2. Select a patient from the finder
3. Verify the copilot floating panel appears in the bottom-right corner of the dashboard
4. Click "Brief me on this patient" — verify a response appears with citations
5. Navigate to the Issues tab — verify the copilot disappears
6. Navigate back to the dashboard — verify the copilot reappears

- [ ] **Step 7: Commit**

```bash
git add patient-dashboard-spa/src/pages/PatientDashboardPage.tsx
git commit -m "feat(dashboard): render clinical copilot widget on patient dashboard page"
```
