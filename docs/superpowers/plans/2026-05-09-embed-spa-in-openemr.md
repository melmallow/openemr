# Embed Patient Dashboard SPA in OpenEMR — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Serve the Patient Dashboard SPA from within the OpenEMR webroot at `/patient-dashboard/` so it loads seamlessly when a patient is selected, using silent OIDC authorization code flow against the existing PHP session.

**Architecture:** The SPA's Vite build output is copied into the OpenEMR Docker image at `/var/www/localhost/htdocs/openemr/patient-dashboard/`. Apache serves the static files and an `.htaccess` handles SPA fallback routing. The SPA detects its embedded context at runtime and uses OIDC authorization code flow (instead of password grant) — the user's existing PHP session causes the OAuth server to auto-approve. Patient context is passed from OpenEMR's PHP session via the existing session bridge. The standalone Railway deployment is preserved unchanged.

**Tech Stack:** React 19, Vite 6, oidc-client-ts, react-oidc-context, Apache httpd, Docker multi-stage build, OpenEMR OAuth2 server

---

## File Map

| Action | File | Responsibility |
|--------|------|----------------|
| Modify | `patient-dashboard-spa/vite.config.ts` | Conditional `base` path via `VITE_BASE_PATH` env var |
| Modify | `patient-dashboard-spa/src/auth/oidcSettings.ts` | Dual auth mode: detect embedded vs standalone, configure accordingly |
| Modify | `patient-dashboard-spa/src/auth/ProtectedRoute.tsx` | Auto `signinRedirect()` in embedded mode instead of login page redirect |
| Modify | `patient-dashboard-spa/src/auth/CallbackPage.tsx` | Handle error state in embedded mode (no login page to fall back to) |
| Modify | `patient-dashboard-spa/src/App.tsx` | Hide Navbar in embedded mode; conditional root redirect |
| Modify | `interface/session_bridge.php` | Return `patient_uuid` in JSON response when patient is set in session |
| Modify | `interface/main/tabs/js/frame_proxies.js` | Redirect patient selection to `/patient-dashboard/` |
| Modify | `Dockerfile` | Add Node build stage for SPA; copy dist to webroot |
| Create | `patient-dashboard-spa/.htaccess` | SPA fallback routing for Apache |
| Create | `docker/register-embedded-oauth-client.php` | One-time OAuth client registration script |

---

### Task 1: Conditional Vite `base` Path

**Files:**
- Modify: `patient-dashboard-spa/vite.config.ts`

The SPA must build with `base: '/patient-dashboard/'` when embedded (so asset URLs like `/patient-dashboard/assets/main.js` resolve correctly) but `base: '/'` for standalone. We use a build-time env var.

- [ ] **Step 1: Update vite.config.ts to read VITE_BASE_PATH**

```typescript
// patient-dashboard-spa/vite.config.ts
import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

const openemrDevTarget =
  process.env.VITE_OPENEMR_PROXY_TARGET ?? 'https://127.0.0.1:9300'

export default defineConfig({
  plugins: [react()],
  base: process.env.VITE_BASE_PATH || '/',
  server: {
    port: 5173,
    proxy: {
      '/apis': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/oauth2': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/public': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/interface': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/library': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
      '/controller.php': {
        target: openemrDevTarget,
        changeOrigin: true,
        secure: false,
      },
    },
  },
})
```

- [ ] **Step 2: Verify standalone build still works**

Run: `cd patient-dashboard-spa && npm run build`
Expected: Build succeeds. Check `dist/index.html` — asset paths should start with `/assets/` (no `/patient-dashboard/` prefix).

- [ ] **Step 3: Verify embedded build works**

Run: `cd patient-dashboard-spa && VITE_BASE_PATH=/patient-dashboard/ npm run build`
Expected: Build succeeds. Check `dist/index.html` — asset paths should start with `/patient-dashboard/assets/`.

- [ ] **Step 4: Commit**

```bash
git add patient-dashboard-spa/vite.config.ts
git commit -m "feat(dashboard-spa): add conditional VITE_BASE_PATH for embedded builds"
```

---

### Task 2: Dual Auth Mode in oidcSettings

**Files:**
- Modify: `patient-dashboard-spa/src/auth/oidcSettings.ts`

Detect whether the SPA is running embedded (path starts with `/patient-dashboard/`) or standalone. Embedded mode uses authorization code flow with a different client ID and redirect URI. Standalone mode keeps the current password grant behavior.

- [ ] **Step 1: Add embedded mode detection and dual settings**

```typescript
// patient-dashboard-spa/src/auth/oidcSettings.ts
import { WebStorageStateStore } from 'oidc-client-ts';
import type { UserManagerSettings } from 'oidc-client-ts';

/**
 * Returns true when the SPA is served from within the OpenEMR webroot
 * at /patient-dashboard/ (embedded mode).
 */
export function isEmbeddedMode(): boolean {
  return (
    typeof window !== 'undefined' &&
    window.location.pathname.startsWith('/patient-dashboard/')
  );
}

function resolveIssuer(): string {
  const fromEnv = import.meta.env.VITE_OIDC_ISSUER?.trim();
  if (fromEnv) {
    return fromEnv;
  }
  if (typeof window !== 'undefined') {
    return `${window.location.origin}/oauth2/default`;
  }
  return 'https://localhost:9300/oauth2/default';
}

const SCOPES =
  'openid fhirUser offline_access api:fhir api:oemr user/Patient.rs user/AllergyIntolerance.rs user/Condition.rs user/MedicationRequest.rs user/CareTeam.rs user/Encounter.rs user/Practitioner.rs user/Observation.rs';

export function createUserManagerSettings(): UserManagerSettings {
  const authority = resolveIssuer();

  if (isEmbeddedMode()) {
    // Embedded: authorization code flow — user already has a PHP session,
    // OAuth server auto-approves.
    const origin = window.location.origin;
    return {
      authority,
      client_id: import.meta.env.VITE_OIDC_EMBEDDED_CLIENT_ID as string ||
        import.meta.env.VITE_OIDC_CLIENT_ID as string,
      redirect_uri: `${origin}/patient-dashboard/callback`,
      response_type: 'code',
      scope: SCOPES,
      automaticSilentRenew: true,
      userStore: new WebStorageStateStore({ store: window.sessionStorage }),
    };
  }

  // Standalone: password grant with explicit login form.
  const redirectOrigin =
    typeof window !== 'undefined' ? window.location.origin : 'http://localhost:5173';
  return {
    authority,
    client_id: import.meta.env.VITE_OIDC_CLIENT_ID as string,
    redirect_uri: `${redirectOrigin}/callback`,
    response_type: 'code',
    scope: SCOPES,
    automaticSilentRenew: true,
    userStore: new WebStorageStateStore({ store: window.sessionStorage }),
  };
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/auth/oidcSettings.ts
git commit -m "feat(dashboard-spa): dual auth mode — authorization code for embedded, password grant for standalone"
```

---

### Task 3: ProtectedRoute Auto-Redirect for Embedded Mode

**Files:**
- Modify: `patient-dashboard-spa/src/auth/ProtectedRoute.tsx`

In embedded mode, when the user is not authenticated, automatically trigger `signinRedirect()` instead of navigating to the login page. The user already has a PHP session, so the OAuth server will auto-approve.

- [ ] **Step 1: Update ProtectedRoute to auto-redirect in embedded mode**

```typescript
// patient-dashboard-spa/src/auth/ProtectedRoute.tsx
import { useEffect, useRef } from 'react';
import { useAuth } from 'react-oidc-context';
import { Navigate } from 'react-router-dom';
import type { ReactNode } from 'react';
import { isEmbeddedMode } from './oidcSettings';

interface ProtectedRouteProps {
  children: ReactNode;
}

export function ProtectedRoute({ children }: ProtectedRouteProps) {
  const auth = useAuth();
  const redirectingRef = useRef(false);

  useEffect(() => {
    if (isEmbeddedMode() && !auth.isLoading && !auth.isAuthenticated && !redirectingRef.current) {
      redirectingRef.current = true;
      auth.signinRedirect();
    }
  }, [auth]);

  if (auth.isLoading) {
    return (
      <div className="d-flex justify-content-center align-items-center vh-100">
        <div className="spinner-border text-primary" role="status">
          <span className="sr-only">Loading...</span>
        </div>
      </div>
    );
  }

  if (!auth.isAuthenticated) {
    if (isEmbeddedMode()) {
      // Waiting for signinRedirect to complete — show spinner
      return (
        <div className="d-flex justify-content-center align-items-center vh-100">
          <div className="spinner-border text-primary" role="status">
            <span className="sr-only">Redirecting to sign in...</span>
          </div>
        </div>
      );
    }
    return <Navigate to="/login" replace />;
  }

  return <>{children}</>;
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/auth/ProtectedRoute.tsx
git commit -m "feat(dashboard-spa): auto signinRedirect in embedded mode ProtectedRoute"
```

---

### Task 4: Update CallbackPage for Embedded Mode

**Files:**
- Modify: `patient-dashboard-spa/src/auth/CallbackPage.tsx`

In embedded mode, the "Return to Login" button makes no sense. Show a "Try Again" button that re-triggers `signinRedirect()` instead.

- [ ] **Step 1: Update CallbackPage error handling for embedded mode**

```typescript
// patient-dashboard-spa/src/auth/CallbackPage.tsx
import { useEffect } from 'react';
import { useAuth } from 'react-oidc-context';
import { useNavigate } from 'react-router-dom';
import { isEmbeddedMode } from './oidcSettings';

export function CallbackPage() {
  const auth = useAuth();
  const navigate = useNavigate();

  useEffect(() => {
    if (!auth.isLoading && auth.isAuthenticated) {
      navigate('/', { replace: true });
    }
  }, [auth.isLoading, auth.isAuthenticated, navigate]);

  if (auth.error) {
    return (
      <div className="d-flex justify-content-center align-items-center vh-100">
        <div className="text-center">
          <h2>Authentication Error</h2>
          <p className="text-danger">{auth.error.message}</p>
          {isEmbeddedMode() ? (
            <button
              className="btn btn-primary"
              onClick={() => auth.signinRedirect()}
            >
              Try Again
            </button>
          ) : (
            <button
              className="btn btn-primary"
              onClick={() => navigate('/login', { replace: true })}
            >
              Return to Login
            </button>
          )}
        </div>
      </div>
    );
  }

  return (
    <div className="d-flex justify-content-center align-items-center vh-100">
      <div className="text-center">
        <div className="spinner-border text-primary" role="status">
          <span className="sr-only">Loading...</span>
        </div>
        <p className="mt-3">Completing sign-in...</p>
      </div>
    </div>
  );
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/auth/CallbackPage.tsx
git commit -m "feat(dashboard-spa): update CallbackPage error handling for embedded mode"
```

---

### Task 5: Hide Navbar in Embedded Mode

**Files:**
- Modify: `patient-dashboard-spa/src/App.tsx`

When embedded inside OpenEMR, the SPA's own Navbar (with Calendar, Finder, Admin menus, etc.) should be hidden — the user already has OpenEMR's native top nav. Also, the default route `/` should redirect to the patient context (obtained from session bridge) rather than `/patients`.

- [ ] **Step 1: Update Navbar to hide in embedded mode**

In the `Navbar` function in `patient-dashboard-spa/src/App.tsx`, add an early return at the top:

```typescript
// Add this import at the top of App.tsx
import { isEmbeddedMode } from './auth/oidcSettings';
```

Then in the `Navbar` function, add after the existing early-return check (line ~221):

```typescript
function Navbar() {
  const auth = useAuth();
  const location = useLocation();
  const [openMenu, setOpenMenu] = useState<string | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const navRef = useRef<HTMLElement>(null);
  const navigate = useNavigate();

  // Hide navbar when embedded inside OpenEMR (user has OpenEMR's native nav)
  if (isEmbeddedMode()) {
    return null;
  }

  // ... rest of the Navbar function stays the same
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): hide SPA navbar when embedded in OpenEMR"
```

---

### Task 6: Extend Session Bridge to Return Patient UUID

**Files:**
- Modify: `interface/session_bridge.php`

When the session bridge is called and a patient is already set in the PHP session (`$_SESSION['pid']`), include the patient's FHIR UUID in the JSON response. This lets the SPA know which patient to load without a separate API call.

- [ ] **Step 1: Read the current session_bridge.php**

Read `interface/session_bridge.php` to understand the current response format. The file returns `{"status":"ok"}` on success.

- [ ] **Step 2: Modify session_bridge.php to include patient context**

Add patient UUID lookup before the two JSON response points (the "already valid session" path around line 152 and the "new session" path around line 175). Add this helper function after the `use` statements (around line 25):

```php
/**
 * Look up the FHIR UUID for the patient currently set in the PHP session.
 *
 * @return array{patient_uuid?: string, pid?: string}
 */
function resolveSessionPatient(): array
{
    $session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
    $pid = $session->get('pid');
    if (!is_numeric($pid) || ((int) $pid) <= 0) {
        return [];
    }
    $pidInt = (int) $pid;
    $row = \OpenEMR\Common\Database\QueryUtils::querySingleRow(
        'SELECT uuid FROM patient_data WHERE pid = ?',
        [$pidInt]
    );
    if (!is_array($row) || empty($row['uuid'])) {
        return ['pid' => (string) $pidInt];
    }
    $uuidString = \OpenEMR\Common\Uuid\UuidRegistry::uuidToString($row['uuid']);
    return ['pid' => (string) $pidInt, 'patient_uuid' => $uuidString];
}
```

Then update both JSON response points. For the "already valid session" path (around line 152), change:

```php
    echo json_encode(['status' => 'ok']);
```

to:

```php
    echo json_encode(array_merge(['status' => 'ok'], resolveSessionPatient()));
```

And for the "new session" path (around line 175), change:

```php
echo json_encode(['status' => 'ok']);
```

to:

```php
echo json_encode(array_merge(['status' => 'ok'], resolveSessionPatient()));
```

- [ ] **Step 3: Commit**

```bash
git add interface/session_bridge.php
git commit -m "feat(session-bridge): return patient_uuid in response when patient is set in session"
```

---

### Task 7: Patient Selection Redirect to SPA

**Files:**
- Modify: `interface/main/tabs/js/frame_proxies.js`

When a user selects a patient, OpenEMR currently loads `demographics.php` in the "pat" tab. We redirect to `/patient-dashboard/` instead so the SPA loads. The SPA gets the patient context from the session bridge.

- [ ] **Step 1: Read frame_proxies.js to find setPatient()**

Read `interface/main/tabs/js/frame_proxies.js`. The `setPatient()` function (around line 27-54) is called when a patient is selected. It calls `loadFrame2` to navigate the "enc" tab. The patient summary is loaded separately by `loadCurrentPatient()` in `tabs_view_model.js:283-289`, which navigates the "pat" tab to `demographics.php`.

- [ ] **Step 2: Read tabs_view_model.js to find loadCurrentPatient()**

Read `interface/main/tabs/js/tabs_view_model.js` around line 283. The `loadCurrentPatient()` function loads `demographics.php` in the "pat" tab.

- [ ] **Step 3: Modify loadCurrentPatient() to navigate to the SPA**

In `interface/main/tabs/js/tabs_view_model.js`, find the `loadCurrentPatient` function. Change the target URL from `demographics.php` to `/patient-dashboard/`:

Find the line that looks like:
```javascript
tabNavigation.loadFrame2('dem1', 'pat', webroot_url + '/interface/patient_file/summary/demographics.php?set_pid=' + pid);
```

Replace with:
```javascript
tabNavigation.loadFrame2('dem1', 'pat', webroot_url + '/patient-dashboard/');
```

The SPA will read the patient from the PHP session (pid is already set in the session by the time this runs), so no URL parameters are needed.

- [ ] **Step 4: Commit**

```bash
git add interface/main/tabs/js/tabs_view_model.js
git commit -m "feat(tabs): redirect patient selection to /patient-dashboard/ SPA"
```

---

### Task 8: Apache .htaccess for SPA Fallback Routing

**Files:**
- Create: `patient-dashboard-spa/.htaccess`

Client-side routing in the SPA means URLs like `/patient-dashboard/patient/abc123` need to serve `index.html`. Apache must fall back to `index.html` for any path under `/patient-dashboard/` that doesn't match a static file.

This `.htaccess` file will be copied into the Docker image alongside the SPA dist files.

- [ ] **Step 1: Create the .htaccess file**

```apache
# patient-dashboard-spa/.htaccess
# SPA fallback: serve index.html for any request that doesn't match a static file.
# This enables client-side routing (React Router).
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteBase /patient-dashboard/

    # If the request is for an existing file or directory, serve it directly.
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d

    # Otherwise, serve index.html for client-side routing.
    RewriteRule ^ index.html [L]
</IfModule>
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/.htaccess
git commit -m "feat(dashboard-spa): add .htaccess for Apache SPA fallback routing"
```

---

### Task 9: Dockerfile — Add Node Build Stage for SPA

**Files:**
- Modify: `Dockerfile`

Add a Node.js build stage to the OpenEMR Dockerfile that builds the SPA with `VITE_BASE_PATH=/patient-dashboard/` and copies the output to the webroot. Also copy the `.htaccess` for SPA routing.

- [ ] **Step 1: Read the current Dockerfile**

Read `Dockerfile` to understand the current structure. It's a single-stage build `FROM openemr/openemr:flex`.

- [ ] **Step 2: Add the Node build stage**

Insert a Node build stage before the existing `FROM openemr/openemr:flex` line:

```dockerfile
# --- Stage 1: Build the Patient Dashboard SPA ---
FROM node:20-alpine AS spa-build
WORKDIR /spa
COPY patient-dashboard-spa/package*.json ./
RUN npm ci
COPY patient-dashboard-spa/ .

# Build args for SPA configuration
ARG VITE_FHIR_BASE=/apis/default/fhir
ARG VITE_REST_BASE=/apis/default/api
ARG VITE_OIDC_ISSUER=
ARG VITE_OIDC_CLIENT_ID
ARG VITE_OIDC_EMBEDDED_CLIENT_ID
ARG VITE_BASE_PATH=/patient-dashboard/

ENV VITE_FHIR_BASE=${VITE_FHIR_BASE}
ENV VITE_REST_BASE=${VITE_REST_BASE}
ENV VITE_OIDC_ISSUER=${VITE_OIDC_ISSUER}
ENV VITE_OIDC_CLIENT_ID=${VITE_OIDC_CLIENT_ID}
ENV VITE_OIDC_EMBEDDED_CLIENT_ID=${VITE_OIDC_EMBEDDED_CLIENT_ID}
ENV VITE_BASE_PATH=${VITE_BASE_PATH}

RUN npm run build

# --- Stage 2: OpenEMR application ---
FROM openemr/openemr:flex

# Copy the clinical copilot module into the container
COPY interface/modules/custom_modules/oe-module-clinical-copilot \
     /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-clinical-copilot

# Copy the Patient Dashboard SPA into the webroot
COPY --from=spa-build /spa/dist/ /var/www/localhost/htdocs/openemr/patient-dashboard/
COPY patient-dashboard-spa/.htaccess /var/www/localhost/htdocs/openemr/patient-dashboard/.htaccess

# Pre-configure sqlconf.php so openemr.sh skips the full reinstall on every deploy
COPY docker/sqlconf.php /var/www/localhost/htdocs/openemr/sites/default/sqlconf.php

# Auto-enable the copilot module and seed data on every container start
COPY docker/enable-copilot-module.php /var/www/localhost/htdocs/enable-copilot-module.php
COPY docker/seed-data.php /var/www/localhost/htdocs/seed-data.php

# OAuth client registration for embedded SPA
COPY docker/register-embedded-oauth-client.php /var/www/localhost/htdocs/register-embedded-oauth-client.php

# Run module enablement, data seeding, and OAuth client registration in background while openemr.sh starts Apache
CMD ["sh", "-c", "(sleep 10 && php /var/www/localhost/htdocs/enable-copilot-module.php >> /tmp/copilot-enable.log 2>&1 && php /var/www/localhost/htdocs/seed-data.php >> /tmp/seed-data.log 2>&1 && php /var/www/localhost/htdocs/register-embedded-oauth-client.php >> /tmp/oauth-client.log 2>&1) & exec ./openemr.sh"]
```

- [ ] **Step 3: Commit**

```bash
git add Dockerfile
git commit -m "feat(docker): add Node build stage for embedded Patient Dashboard SPA"
```

---

### Task 10: OAuth Client Registration Script

**Files:**
- Create: `docker/register-embedded-oauth-client.php`

Register an OAuth client for the embedded authorization code flow. This is idempotent — it checks if the client already exists before inserting.

- [ ] **Step 1: Read an existing registration script for reference**

Read `docker/seed-data.php` to understand the pattern for boot-time PHP scripts.

- [ ] **Step 2: Create the registration script**

```php
<?php

/**
 * Register the embedded Patient Dashboard SPA OAuth client.
 *
 * Idempotent: skips if a client with the same client_id already exists.
 * Runs at container boot (via Dockerfile CMD).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

$ignoreAuth = true;
require_once __DIR__ . '/openemr/globals.php';

use OpenEMR\Common\Database\QueryUtils;

// The client_id must match VITE_OIDC_EMBEDDED_CLIENT_ID build arg / env var.
$clientId = getenv('VITE_OIDC_EMBEDDED_CLIENT_ID');
if (empty($clientId)) {
    echo "VITE_OIDC_EMBEDDED_CLIENT_ID not set — skipping embedded OAuth client registration.\n";
    exit(0);
}

// Check if client already exists.
$existing = QueryUtils::fetchSingleValue(
    'SELECT client_id FROM oauth_clients WHERE client_id = ?',
    'client_id',
    [$clientId]
);
if (!empty($existing)) {
    echo "Embedded OAuth client already registered (client_id={$clientId}).\n";
    exit(0);
}

// Determine the site address for the redirect URI.
$siteAddr = \OpenEMR\Core\OEGlobalsBag::getInstance()->getString('site_addr_oath');
if (empty($siteAddr)) {
    $siteAddr = 'https://localhost:9300';
}
$redirectUri = rtrim($siteAddr, '/') . '/patient-dashboard/callback';

$scopes = 'openid fhirUser offline_access api:fhir api:oemr user/Patient.rs user/AllergyIntolerance.rs user/Condition.rs user/MedicationRequest.rs user/CareTeam.rs user/Encounter.rs user/Practitioner.rs user/Observation.rs';

// Insert the client. The schema matches oauth_clients table.
$sql = "INSERT INTO oauth_clients "
    . "(client_id, client_role, client_name, redirect_uri, grant_types, scope, is_confidential, registration_date, site) "
    . "VALUES (?, 'users', 'Patient Dashboard SPA (Embedded)', ?, 'authorization_code', ?, 1, NOW(), 'default')";

QueryUtils::sqlInsert($sql, [$clientId, $redirectUri, $scopes]);

echo "Registered embedded OAuth client: client_id={$clientId}, redirect_uri={$redirectUri}\n";
```

- [ ] **Step 3: Commit**

```bash
git add docker/register-embedded-oauth-client.php
git commit -m "feat(docker): add idempotent embedded OAuth client registration script"
```

---

### Task 11: SPA Patient Context from Session Bridge

**Files:**
- Modify: `patient-dashboard-spa/src/App.tsx`

In embedded mode, after authentication completes, the SPA needs to call the session bridge to get the current patient UUID, then navigate to that patient's dashboard. This is the glue that connects the PHP session's patient context to the SPA's React Router.

- [ ] **Step 1: Add embedded patient resolution to AppRoutes**

In `patient-dashboard-spa/src/App.tsx`, update the `AppRoutes` component to resolve the patient from the session bridge when in embedded mode:

```typescript
// Add to imports at the top of App.tsx
import { fetchSessionBridgeOnce } from './auth/sessionBridgeFlight';

function AppRoutes() {
  const auth = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const resolvedPatientRef = useRef(false);

  useEffect(() => {
    setTokenAccessor(() => auth.user?.access_token);
  }, [auth.user]);

  // In embedded mode, resolve patient from session bridge after auth completes
  useEffect(() => {
    if (
      !isEmbeddedMode() ||
      !auth.isAuthenticated ||
      !auth.user?.access_token ||
      resolvedPatientRef.current
    ) {
      return;
    }

    // Only auto-resolve when on the root path (just authenticated)
    if (location.pathname !== '/' && location.pathname !== '/patient-dashboard/') {
      resolvedPatientRef.current = true;
      return;
    }

    resolvedPatientRef.current = true;

    fetchSessionBridgeOnce(auth.user.access_token).then((result) => {
      if (!result.ok) {
        console.error('Session bridge failed:', result.bridgeError);
        return;
      }
      // The session bridge now returns patient_uuid in the response.
      // We need to fetch it separately since fetchSessionBridgeOnce
      // doesn't return the body. Make a direct call.
      fetch('/interface/session_bridge.php', {
        method: 'POST',
        credentials: 'include',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          Authorization: `Bearer ${auth.user!.access_token}`,
        },
        body: `token=${encodeURIComponent(auth.user!.access_token)}`,
      })
        .then((res) => res.json())
        .then((data: { status?: string; patient_uuid?: string }) => {
          if (data.patient_uuid) {
            navigate(`/patient/${data.patient_uuid}`, { replace: true });
          }
        })
        .catch((err) => {
          console.error('Failed to resolve patient from session bridge:', err);
        });
    });
  }, [auth.isAuthenticated, auth.user, navigate, location.pathname]);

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
        <Route path="/patient/:patientId" element={<ProtectedRoute><PatientLayout /></ProtectedRoute>}>
          <Route index element={<PatientDashboardPage />} />
          <Route path="issues" element={<IssuesPage />} />
          <Route path="history" element={<HistoryPage />} />
          <Route path=":tab" element={<LegacyTabPage />} />
        </Route>
      </Routes>
    </>
  );
}
```

- [ ] **Step 2: Commit**

```bash
git add patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): resolve patient context from session bridge in embedded mode"
```

---

### Task 12: Update sessionBridgeFlight to Return Body Data

**Files:**
- Modify: `patient-dashboard-spa/src/auth/sessionBridgeFlight.ts`

The `fetchSessionBridgeOnce` function currently discards the response body (only returns `ok` and `status`). Update it to also return the parsed body so callers can access `patient_uuid`.

- [ ] **Step 1: Update BridgeResult type and parsing**

```typescript
// patient-dashboard-spa/src/auth/sessionBridgeFlight.ts

type BridgeResult = {
  ok: boolean;
  status: number;
  bridgeError?: string;
  patientUuid?: string;
  pid?: string;
};

const inflightByToken = new Map<string, Promise<BridgeResult>>();

function buildSessionBridgeUrl(): string {
  const path = '/interface/session_bridge.php';
  const site = import.meta.env.VITE_OPENEMR_SITE_ID?.trim();
  if (!site) {
    return path;
  }
  return `${path}?site=${encodeURIComponent(site)}`;
}

function parseBridgeResponse(text: string): {
  status?: string;
  error?: string;
  patient_uuid?: string;
  pid?: string;
} | null {
  try {
    return JSON.parse(text) as {
      status?: string;
      error?: string;
      patient_uuid?: string;
      pid?: string;
    };
  } catch {
    return null;
  }
}

export function fetchSessionBridgeOnce(accessToken: string): Promise<BridgeResult> {
  const existing = inflightByToken.get(accessToken);
  if (existing) {
    return existing;
  }

  const promise = fetch(buildSessionBridgeUrl(), {
    method: 'POST',
    credentials: 'include',
    headers: {
      'Content-Type': 'application/x-www-form-urlencoded',
      Authorization: `Bearer ${accessToken}`,
    },
    body: `token=${encodeURIComponent(accessToken)}`,
  })
    .then(async (res): Promise<BridgeResult> => {
      const text = await res.text().catch(() => '');
      const body = parseBridgeResponse(text);

      if (!res.ok) {
        return {
          ok: false,
          status: res.status,
          bridgeError: body?.error ?? `HTTP ${res.status}`,
        };
      }

      if (body?.status === 'ok') {
        return {
          ok: true,
          status: res.status,
          patientUuid: body.patient_uuid,
          pid: body.pid,
        };
      }

      return {
        ok: false,
        status: res.status,
        bridgeError:
          body?.error ??
          'Session bridge returned a non-JSON or unexpected body. Ensure /interface is routed to OpenEMR (dev: Vite proxy; prod: reverse-proxy), not the SPA.',
      };
    })
    .catch(() => ({ ok: false, status: 0 }))
    .finally(() => {
      inflightByToken.delete(accessToken);
    });

  inflightByToken.set(accessToken, promise);
  return promise;
}
```

- [ ] **Step 2: Simplify App.tsx patient resolution**

Now that `fetchSessionBridgeOnce` returns `patientUuid`, simplify the patient resolution in `AppRoutes` (from Task 11). Replace the double-fetch with:

```typescript
  // In embedded mode, resolve patient from session bridge after auth completes
  useEffect(() => {
    if (
      !isEmbeddedMode() ||
      !auth.isAuthenticated ||
      !auth.user?.access_token ||
      resolvedPatientRef.current
    ) {
      return;
    }

    if (location.pathname !== '/' && location.pathname !== '/patient-dashboard/') {
      resolvedPatientRef.current = true;
      return;
    }

    resolvedPatientRef.current = true;

    fetchSessionBridgeOnce(auth.user.access_token).then((result) => {
      if (result.ok && result.patientUuid) {
        navigate(`/patient/${result.patientUuid}`, { replace: true });
      } else if (!result.ok) {
        console.error('Session bridge failed:', result.bridgeError);
      }
    });
  }, [auth.isAuthenticated, auth.user, navigate, location.pathname]);
```

- [ ] **Step 3: Commit**

```bash
git add patient-dashboard-spa/src/auth/sessionBridgeFlight.ts patient-dashboard-spa/src/App.tsx
git commit -m "feat(dashboard-spa): return patient_uuid from session bridge flight, simplify patient resolution"
```

---

### Task 13: Railway Build Args Configuration

**Files:**
- No code changes — Railway dashboard / CLI configuration

Set the build args on the Railway `openemr` service so the embedded SPA builds with the correct OAuth client IDs and base path.

- [ ] **Step 1: Generate a new client_id for the embedded OAuth client**

Run this locally to generate a random client_id string:

```bash
openssl rand -base64 32 | tr -d '/+=' | head -c 43
```

Save the output — this will be `VITE_OIDC_EMBEDDED_CLIENT_ID`.

- [ ] **Step 2: Set Railway build variables**

```bash
railway link --project artistic-flexibility --service openemr --environment production
railway variables set VITE_OIDC_CLIENT_ID=<standalone-client-id>
railway variables set VITE_OIDC_EMBEDDED_CLIENT_ID=<generated-embedded-client-id>
railway variables set VITE_OIDC_ISSUER=https://openemr-production-f23e.up.railway.app/oauth2/default
railway variables set VITE_BASE_PATH=/patient-dashboard/
```

Replace `<standalone-client-id>` with the existing client ID from the standalone deployment and `<generated-embedded-client-id>` with the value from Step 1.

- [ ] **Step 3: Commit a note (optional)**

No code to commit — this is infrastructure configuration.

---

### Task 14: Deploy and Verify

**Files:**
- No new code changes

- [ ] **Step 1: Commit all changes and push**

```bash
git add -A
git status
git push origin feat/modernize-fe-framework
```

- [ ] **Step 2: Deploy OpenEMR to Railway**

```bash
railway link --project artistic-flexibility --service openemr --environment production
cd ~/openemr && railway up
```

Wait for the deploy to complete. Watch the build logs to verify the Node stage builds the SPA successfully.

- [ ] **Step 3: Verify the embedded SPA loads**

1. Go to `https://openemr-production-f23e.up.railway.app/` and log in
2. Select a patient from the left nav
3. Verify the "pat" tab loads `/patient-dashboard/` (the SPA) instead of `demographics.php`
4. Verify the SPA shows patient data (header, issues, medications)
5. Verify legacy iframe modals still work (e.g., clicking "Edit" on an issue)

- [ ] **Step 4: Verify the standalone SPA still works**

1. Go to the standalone SPA Railway URL
2. Log in with the password grant form
3. Verify it loads and displays patient data as before

- [ ] **Step 5: Verify OAuth auto-approve flow**

1. Open browser dev tools Network tab
2. Select a patient in OpenEMR
3. Watch for the OIDC redirect chain: `/oauth2/default/authorize` → `/patient-dashboard/callback?code=...` → token exchange
4. Verify the redirect happens without showing a login or consent screen

---

## Appendix: Environment Variables Reference

| Variable | Embedded Build | Standalone Build | Purpose |
|----------|---------------|-----------------|---------|
| `VITE_BASE_PATH` | `/patient-dashboard/` | `/` (default) | Vite `base` for asset URL prefixes |
| `VITE_OIDC_CLIENT_ID` | Set | Set | Standalone OAuth client ID (password grant) |
| `VITE_OIDC_EMBEDDED_CLIENT_ID` | Set | Not needed | Embedded OAuth client ID (authorization code) |
| `VITE_OIDC_ISSUER` | Set (or empty for same-origin) | Set (or empty) | OIDC issuer URL |
| `VITE_FHIR_BASE` | `/apis/default/fhir` | `/apis/default/fhir` | FHIR API base path |
| `VITE_REST_BASE` | `/apis/default/api` | `/apis/default/api` | REST API base path |
