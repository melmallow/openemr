# Embed Patient Dashboard SPA in OpenEMR

**Date:** 2026-05-09
**Status:** Draft
**Branch:** feat/modernize-fe-framework

## Problem

The Patient Dashboard SPA is deployed as a separate Railway service with its own URL and login page. The requirement "Authentication — Login via OAuth2/OpenID Connect" must be satisfied while providing a seamless experience where the SPA appears as part of OpenEMR itself — not a separate application. The standalone deployment is preserved as a backup.

## Decisions

| Decision | Choice | Rationale |
|----------|--------|-----------|
| Navigation | Replace patient summary | SPA loads when a patient is selected, replacing `demographics.php` |
| Patient context | Session-based | SPA reads patient from PHP session via existing session bridge |
| Auth flow | Silent OIDC authorization code | User already has a PHP session; OAuth authorize auto-approves; no login form shown |
| Asset serving | Copy built files into OpenEMR webroot | Simplest; mirrors how OpenEMR serves other frontend assets |
| Standalone deploy | Preserved | Separate Railway service stays as-is for backup/demo with explicit login |

## Architecture

### How It Works

```
User logs into OpenEMR (PHP session cookie set)
    |
    v
User selects a patient (left nav / search)
    |
    v
OpenEMR navigates to /patient-dashboard/ (instead of demographics.php)
    |
    v
SPA loads (static files served by Apache from webroot)
    |
    v
SPA detects no OAuth token in sessionStorage
    |
    v
SPA initiates OIDC authorization code flow:
  GET /oauth2/default/authorize?client_id=...&response_type=code&redirect_uri=/patient-dashboard/callback&scope=...
    |
    v
OpenEMR OAuth server sees valid PHP session -> auto-approves
    |
    v
Redirects back: /patient-dashboard/callback?code=XXXX
    |
    v
SPA exchanges code for access_token (POST /oauth2/default/token)
    |
    v
SPA calls session_bridge.php with Bearer token (already built)
    -> Establishes session variables, gets patient pid/uuid from session
    |
    v
SPA renders patient dashboard with FHIR/REST data
```

### Dual Auth Mode

The SPA must support two auth flows from the same codebase:

1. **Embedded (OpenEMR webroot):** Silent OIDC authorization code flow. No login form. The user already has a PHP session. The SPA detects this context and uses `response_type=code` with a redirect.

2. **Standalone (Railway):** Password grant with explicit login form. Current behavior, unchanged.

**Detection:** The SPA determines its context at runtime:
- If `window.location.pathname` starts with `/patient-dashboard/`, it is embedded. Use authorization code flow.
- Otherwise (standalone, e.g., running on its own domain), use the password grant login page.

This avoids build-time flags or separate bundles — one build, two behaviors.

### OAuth Client Registration

The embedded flow requires an OAuth client registered with:
- `grant_types`: `authorization_code`
- `redirect_uri`: `https://<openemr-host>/patient-dashboard/callback`
- Same scopes as the standalone client (minus `user/history.rs`)
- `is_confidential`: 1

This is a separate client from the standalone `patient-dashboard-spa-prod` client. It will be inserted into `oauth_clients` as part of deployment setup (same pattern as the existing client).

### Patient Selection Redirect

When a patient is selected in the legacy tab system, OpenEMR calls `loadFrame2('dem1', 'pat', 'patient_file/summary/demographics.php?...')`. This navigates the `pat` tab iframe to the demographics page.

**Change:** Modify the patient selection handler to navigate to `/patient-dashboard/` instead. The SPA will read the selected patient from the PHP session (via session bridge) rather than from URL parameters.

The specific integration point is in the left nav / patient search result handler. The SPA loads in the existing `pat` tab iframe — no new tab mechanism needed.

## File Changes

### 1. OpenEMR Dockerfile (modify)

Add a Node build stage that:
- Copies `patient-dashboard-spa/` into the build context
- Runs `npm ci && npm run build`
- Copies `dist/` contents to `/var/www/localhost/htdocs/openemr/patient-dashboard/`

The SPA's static files are then served by Apache like any other asset.

### 2. Vite Config (modify `patient-dashboard-spa/vite.config.ts`)

Set `base: '/patient-dashboard/'` so that built asset paths (JS, CSS) resolve correctly when served from a subdirectory. This only affects the production build — dev server stays at `/`.

**Consideration:** The standalone deploy serves from `/` (root). The `base` config needs to be conditional:
- Use an environment variable: `base: process.env.VITE_BASE_PATH || '/'`
- Embedded build sets `VITE_BASE_PATH=/patient-dashboard/`
- Standalone build leaves it unset (defaults to `/`)

### 3. SPA Auth Logic (modify `patient-dashboard-spa/src/auth/`)

**`oidcSettings.ts`:** Update `createUserManagerSettings()` to support authorization code flow:
- Detect embedded context via `window.location.pathname.startsWith('/patient-dashboard/')`
- If embedded: set `redirect_uri` to `/patient-dashboard/callback`, use the embedded client ID
- If standalone: keep current settings (password grant client)

**`AuthProvider.tsx` or `App.tsx`:** In embedded mode:
- Skip rendering the login page
- Trigger `signinRedirect()` automatically when no token is present
- Handle the callback route (`/patient-dashboard/callback`) to complete the code exchange

**`LoginPage.tsx`:** Only rendered in standalone mode. No changes needed.

### 4. SPA Routing (modify `patient-dashboard-spa/src/App.tsx`)

Add a `/callback` route that handles the OIDC redirect:
- Receives `?code=...` from the OAuth server
- `oidc-client-ts` handles the code exchange automatically via `signinRedirectCallback()`
- After token is obtained, redirect to the main dashboard

### 5. Patient Context from Session (modify or new)

After the OIDC token is obtained, the SPA calls `session_bridge.php` (already built). The session bridge establishes `$_SESSION['pid']`.

Add an endpoint or extend the session bridge response to return the current patient's UUID so the SPA can load FHIR data. Options:
- Extend `session_bridge.php` to return `{ status: 'ok', patient_uuid: '...' }` when a patient is set in the session
- Or add a simple REST call: `GET /apis/default/api/patient/current` (if one exists)

The SPA then uses this UUID for FHIR queries.

### 6. Patient Selection Handler (modify legacy JS)

Modify the function that handles patient selection to navigate to `/patient-dashboard/` instead of `demographics.php`. The key integration point is where `loadFrame2` is called with the `dem1`/`pat` target.

Files to investigate:
- `interface/main/tabs/js/frame_proxies.js` — `setPatient()`, `loadFrame2()`
- `interface/main/tabs/main.php` — default tab URLs

### 7. Apache Config (may need `.htaccess` or config change)

Ensure that requests to `/patient-dashboard/*` that don't match a static file fall back to `/patient-dashboard/index.html` (SPA client-side routing). Options:
- Add an `.htaccess` in the `patient-dashboard/` directory with a rewrite rule
- Or add a `<Directory>` block in the Apache config

```apache
<Directory "/var/www/localhost/htdocs/openemr/patient-dashboard">
    FallbackResource /patient-dashboard/index.html
</Directory>
```

## What Does NOT Change

- **Standalone Railway SPA service** — stays deployed, same URL, same login page, same OAuth client
- **SPA components** — `PatientHeader`, `IssuesPage`, `LegacyFrame`, `LegacyFrameModal`, etc. all stay the same
- **Session bridge** (`session_bridge.php`) — already built and working
- **FHIR/REST API client** (`api/client.ts`) — still uses Bearer tokens, still calls same endpoints
- **Legacy OpenEMR** — all other pages continue working. Only the patient summary redirect changes.
- **`patient-dashboard-spa/Dockerfile`** — standalone container stays unchanged

## Testing

### Manual Verification

1. Log into OpenEMR at the Railway URL
2. Select a patient from the left nav
3. Verify the SPA loads (not the legacy demographics page)
4. Verify patient data displays (header, issues, medications)
5. Verify legacy iframe modals still work (e.g., editing an issue)
6. Verify the standalone SPA at its own Railway URL still works independently

### Edge Cases

- **No patient selected:** SPA should show a message or redirect back if no patient is in the session
- **Token expiry:** `oidc-client-ts` `automaticSilentRenew` should handle token refresh
- **Session expiry:** If the PHP session expires, the OAuth authorize endpoint will fail; SPA should redirect to OpenEMR login
- **Browser refresh:** SPA reloads at `/patient-dashboard/`; token is in `sessionStorage`; if expired, silent re-auth triggers

## Deployment

### Railway (OpenEMR service)

The OpenEMR Dockerfile change means deploying OpenEMR automatically includes the SPA:

```bash
railway link --project artistic-flexibility --service openemr --environment production
cd ~/openemr && railway up
```

After deploy, register the embedded OAuth client in the database (one-time setup, same as the standalone client).

### Railway (Standalone SPA — unchanged)

```bash
railway link --project artistic-flexibility --service patient-dashboard-spa --environment production
cd patient-dashboard-spa && railway up . --path-as-root
```
