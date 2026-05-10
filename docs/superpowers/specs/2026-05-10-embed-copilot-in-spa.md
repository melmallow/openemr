# Embed Clinical Copilot Widget in Patient Dashboard SPA

## Goal

Load the existing vanilla JS clinical copilot chat widget inside the React patient dashboard SPA on the main dashboard page only. No changes to the copilot's JS, CSS, or backend.

## Constraints

- Embed as-is: no React rewrite of the widget
- Fixed bottom-right floating panel (same as current OpenEMR behavior)
- Dashboard page only (`/patient/:id/`)
- Auth via existing PHP session + CSRF token (no Bearer token changes)
- Script injection in useEffect, cleanup on unmount

## Architecture

```
PatientDashboardPage
  └── <ClinicalCopilot pid={legacyPid} />
        └── useEffect:
              1. Ensure PHP session via session bridge (already done by SPA auth flow)
              2. Get CSRF token from session bridge response (csrf_token field)
              3. Create #clinical-copilot-root div on document.body with data attributes
              4. Inject copilot-chat.css <link>
              5. Inject copilot-chat-utils.js <script>, then copilot-chat.js on load
        └── cleanup on unmount:
              Remove #clinical-copilot-root, <link>, <script> tags
```

## Data Attributes on #clinical-copilot-root

The vanilla JS widget reads these on initialization:

| Attribute | Value | Source |
|-----------|-------|--------|
| `data-pid` | Legacy numeric patient ID (e.g., `1`) | `resolveLegacyPid()` result, passed as prop |
| `data-api-csrf` | CSRF token string | Session bridge response |
| `data-web-root` | OpenEMR web root (e.g., `""` or `"/openemr"`) | Detect from `window.location` or env |

## CSRF Token

The copilot's API endpoints require an `APICSRFTOKEN` header on every request. The widget reads this from `data-api-csrf` on the root element, falling back to `top.api_csrf_token_js`.

The SPA's session bridge (`/interface/session_bridge.php`) already establishes the PHP session and initializes CSRF keys. Add the CSRF token value to the session bridge JSON response so the SPA can pass it to the widget.

### session_bridge.php change

Add `csrf_token` to the JSON response alongside `status`, `pid`, and `patient_uuid`:

```php
echo json_encode(array_merge(
    ['status' => 'ok', 'csrf_token' => CsrfUtils::collectCsrfToken()],
    $resolveSessionPatient()
));
```

This applies to all three response points in the file (session-already-valid, new-session, and launch-token paths).

## ClinicalCopilot.tsx Component

### Props

```typescript
interface ClinicalCopilotProps {
  pid: string; // Legacy numeric patient ID
}
```

### Behavior

1. On mount, check if `#clinical-copilot-root` already exists (guard against double-mount in StrictMode). If so, skip injection.
2. Fetch CSRF token: use the session bridge response already cached by `fetchSessionBridgeOnce()`. If not available, call session bridge to get it.
3. Create root div, append to `document.body` (not the React tree — the widget uses fixed positioning).
4. Set data attributes: `data-pid`, `data-api-csrf`, `data-web-root`.
5. Inject CSS `<link>` element for `copilot-chat.css`.
6. Inject `<script>` for `copilot-chat-utils.js`. On its `load` event, inject `<script>` for `copilot-chat.js`.
7. On unmount, remove: root div, link element, both script elements. Call `window.ClinicalCopilot?.destroy?.()` if available.

### Script/CSS paths

```
/interface/modules/custom_modules/oe-module-clinical-copilot/public/css/copilot-chat.css
/interface/modules/custom_modules/oe-module-clinical-copilot/public/js/copilot-chat-utils.js
/interface/modules/custom_modules/oe-module-clinical-copilot/public/js/copilot-chat.js
```

### Edge cases

- **React StrictMode double-mount**: Guard with `document.getElementById('clinical-copilot-root')` check before creating.
- **Navigation away and back**: On remount, widget re-initializes. Conversation state persists in sessionStorage (keyed by conversation ID), so chat history survives.
- **Embedded mode**: When SPA runs inside OpenEMR iframe, the widget should still work since it's appended to the SPA's document.body (not `top.document`). The `top.restoreSession()` calls in copilot-chat.js will reach the parent frame's session restore — this is fine since the PHP session is shared.

## PatientDashboardPage.tsx Change

Import and render `<ClinicalCopilot>` when `legacyPid` is resolved:

```tsx
{legacyPid && <ClinicalCopilot pid={legacyPid} />}
```

The page already resolves `legacyPid` via a React Query hook.

## sessionBridgeFlight.ts Change

Add `csrf_token` to the `BridgeResult` type so it's available to consumers:

```typescript
type BridgeResult = {
  ok: boolean;
  status: number;
  bridgeError?: string;
  patientUuid?: string;
  pid?: string;
  csrfToken?: string;  // added
};
```

Parse it from the response JSON and include in the returned object.

## Files to Create

| File | Purpose |
|------|---------|
| `patient-dashboard-spa/src/components/ClinicalCopilot.tsx` | React wrapper component |

## Files to Modify

| File | Change |
|------|--------|
| `interface/session_bridge.php` | Add `csrf_token` to JSON responses |
| `patient-dashboard-spa/src/auth/sessionBridgeFlight.ts` | Add `csrfToken` to BridgeResult type |
| `patient-dashboard-spa/src/pages/PatientDashboardPage.tsx` | Render `<ClinicalCopilot>` |

## Files NOT Modified

- `copilot-chat.js` — no changes
- `copilot-chat-utils.js` — no changes
- `copilot-chat.css` — no changes
- Any copilot backend PHP (controller, services, etc.) — no changes

## Testing

- Load dashboard at `https://localhost:9300/patient-dashboard/` with a patient selected
- Verify copilot floating panel appears bottom-right
- Send a chat message, confirm response renders with citations
- Navigate to Issues or History tab, confirm copilot disappears
- Navigate back to dashboard, confirm copilot reappears with conversation preserved
- Verify pre-visit briefing loads automatically
