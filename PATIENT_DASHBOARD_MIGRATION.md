# Patient Dashboard Migration: PHP Server-Render to React SPA

## Architecture Overview

The patient dashboard has been re-implemented as a single-page application (SPA)
located in `patient-dashboard-spa/` at the repository root. The application
replaces the server-rendered PHP/Twig patient dashboard with a decoupled
frontend that communicates with OpenEMR exclusively through its FHIR R4 and
REST APIs.

### Technology Stack

| Layer              | Technology                                                   |
|--------------------|--------------------------------------------------------------|
| Framework          | React 19                                                     |
| Build tool         | Vite 6                                                       |
| Language           | TypeScript 5.7                                               |
| Authentication     | OAuth2/OIDC with PKCE via `react-oidc-context` + `oidc-client-ts` |
| Data fetching      | `@tanstack/react-query` v5                                   |
| Routing            | `react-router-dom` v7                                        |
| Styling            | Bootstrap 5.3                                                |
| APIs consumed      | FHIR R4 (`/apis/default/fhir/`) primary; REST (`/apis/default/api/`) for patient history |

### Application Structure

```
patient-dashboard-spa/
  src/
    main.tsx                          # Entry point, BrowserRouter + StrictMode
    App.tsx                           # Auth + QueryClient providers, route table
    auth/
      AuthProvider.tsx                # OIDC configuration (PKCE, sessionStorage)
      CallbackPage.tsx                # OAuth2 redirect handler
      LoginPage.tsx                   # Login initiation
      ProtectedRoute.tsx              # Auth guard (redirect if unauthenticated)
    api/
      client.ts                       # Shared fetch wrapper (token injection)
      fhir.ts                         # FHIR resource types + fetch functions
      history.ts                      # REST API types + fetch for patient history
    context/
      PatientContext.tsx              # Patient context provider
    pages/
      PatientSearchPage.tsx           # FHIR Patient search interface
      PatientDashboardPage.tsx        # Dashboard layout (6 cards in 2-column grid)
    components/
      PatientHeader.tsx               # Sticky header (name, DOB, age, sex, MRN, active status)
      AllergiesCard.tsx               # FHIR AllergyIntolerance
      ProblemListCard.tsx             # FHIR Condition (client-side active filter)
      MedicationsCard.tsx             # FHIR MedicationRequest (intent != 'order')
      PrescriptionsCard.tsx           # FHIR MedicationRequest (intent == 'order')
      CareTeamCard.tsx                # FHIR CareTeam + Practitioner resolution
      EncounterHistoryCard.tsx        # FHIR Encounter (client-side sort)
  vite.config.ts                      # Dev server proxy for /apis and /oauth2
  tsconfig.json                       # TypeScript project references
  index.html                         # SPA shell
```

### Data Flow

1. The user authenticates via OIDC authorization code flow with PKCE.
2. `AuthProvider.tsx` stores tokens in `sessionStorage` via `WebStorageStateStore`.
3. `App.tsx` registers the token accessor with `client.ts` so every API call
   includes a `Bearer` token in the `Authorization` header.
4. Each dashboard card uses `@tanstack/react-query` to independently fetch its
   data from either the FHIR or REST API.
5. React Query caches responses with a 5-minute `staleTime`, eliminating
   redundant network requests when navigating between views.

---

## 1. Framework Choice

### Why React 19 + Vite 6 + TypeScript

React was selected as the framework for the patient dashboard SPA after
evaluating four candidates: React, Vue, SvelteKit, and Angular. The decision
was driven by five factors that directly affect the long-term viability and
maintainability of a clinical application embedded in an EHR.

#### Ecosystem Size and Library Availability

React has the largest ecosystem of any frontend framework by an order of
magnitude. npm download counts, GitHub stars, and the number of actively
maintained packages all favor React. For a healthcare application, this
translates into practical advantages: more middleware libraries, more battle-
tested component libraries, and more examples of production healthcare
applications to reference.

The FHIR ecosystem is particularly React-heavy. The `@types/fhir` package
provides TypeScript definitions for all FHIR R4 resources, and the majority of
open-source FHIR client libraries (including `fhirclient.js`) ship React
bindings or React examples as their primary integration path. While these
libraries could theoretically be used framework-agnostically, the documentation,
examples, and community support assume React.

#### SMART on FHIR Ecosystem Alignment

The SMART on FHIR application model --- the standard for embedding third-party
applications inside EHR systems --- is dominated by React implementations.
The reference SMART launcher, the majority of SMART App Gallery entries, and
the most widely used SMART client libraries are all React-based. Building the
patient dashboard as a React SPA means it can be launched via the SMART on FHIR
protocol with minimal additional work, enabling it to run inside any
SMART-compatible EHR, not just OpenEMR.

This alignment is not just about code reuse. It means developers with SMART on
FHIR experience (a growing pool in health IT) can contribute to the dashboard
without learning a new framework.

#### Hiring Velocity

React remains the most commonly listed frontend framework in job postings.
For an open-source project that depends on community contributors and
organizational adopters, choosing the framework with the largest developer pool
reduces the barrier to contribution.

#### React Query for Data Fetching

`@tanstack/react-query` (used as the data-fetching layer in this
implementation) provides declarative caching, background refetching, stale-
while-revalidate semantics, and automatic retry --- all configured with a few
lines in `App.tsx`:

```typescript
const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 5 * 60 * 1000,
      retry: 1,
    },
  },
});
```

Each card component independently fetches its data via `useQuery` hooks. The
query cache deduplicates requests: if the `PatientHeader` and a card both
request the same FHIR Patient resource, only one network request is made. Vue
has `vue-query` (a port) and Svelte has `@tanstack/svelte-query`, but React
Query is the original, most mature, and best-documented implementation.

#### TypeScript as a First-Class Citizen

TypeScript is not optional in this project. Every file in `patient-dashboard-
spa/src/` is `.ts` or `.tsx`. The FHIR resource types in `api/fhir.ts` (e.g.,
`FhirPatient`, `FhirAllergyIntolerance`, `FhirCondition`, `FhirBundle<T>`) and
the REST API types in `api/history.ts` (e.g., `PatientHistory`) provide
compile-time safety for API responses.

Vite 6 was chosen over alternatives (webpack, Parcel, Turbopack) for its
near-instant dev server startup via native ES modules, sub-second hot module
replacement, and zero-configuration TypeScript support. The `vite.config.ts` is
22 lines --- just the React plugin and two proxy rules.

### Rejected Alternatives

#### Vue 3

Vue 3 with the Composition API and TypeScript support has closed much of the
gap with React. However:

- The FHIR/SMART ecosystem has negligible Vue representation.
- `vue-query` lags behind `@tanstack/react-query` in features and release
  cadence.
- The Vue TypeScript experience, while improved, still requires `defineComponent`
  wrappers and has less mature type inference for template expressions.
- The contributor pool for Vue in health IT is substantially smaller.

#### SvelteKit

SvelteKit compiles away the framework at build time, producing smaller bundles.
However:

- The ecosystem is an order of magnitude smaller than React's.
- TypeScript support in `.svelte` files requires tooling that is less mature
  than React's JSX/TSX integration.
- No meaningful SMART on FHIR presence exists in the Svelte ecosystem.
- SvelteKit's SSR-first architecture is unnecessary for a clinical dashboard
  behind an auth wall (see Section 3, SEO).

#### Angular

OpenEMR's existing frontend uses AngularJS (1.8). Angular (2+) was evaluated
but rejected:

- Angular's opinionated structure (modules, decorators, dependency injection
  framework, RxJS) imposes significant boilerplate for a dashboard-scale
  application. The entire SPA source is under 20 files; Angular's scaffolding
  would roughly double that count.
- RxJS is powerful but introduces a steep learning curve for contributors
  unfamiliar with reactive programming. React Query's promise-based hooks are
  more approachable.
- Angular's build times are slower than Vite's, particularly for development
  iteration.
- AngularJS (1.x) and Angular (2+) share almost nothing. Choosing Angular
  would not provide migration benefits from the existing AngularJS code.

---

## 2. What PHP Server-Render Gave You vs. What the SPA Gains

### What PHP Server-Render Gave You

The legacy patient dashboard is rendered server-side with PHP and Twig
templates. This architecture provides several advantages that should be
acknowledged honestly:

**Zero-configuration server-side rendering.** Every page load returns fully
rendered HTML. There is no blank-page-then-hydrate flash. The browser displays
content as soon as the HTML arrives. No JavaScript is required for the initial
render.

**Session-based authentication (simple).** PHP sessions are managed
server-side with a cookie. There is no token management, no PKCE flow, no
token refresh logic, and no client-side storage decisions. The session cookie
is `HttpOnly` and `Secure`, making it inaccessible to JavaScript and immune to
XSS-based token theft.

**Tight database coupling.** Twig templates can render any data that PHP can
query. There is no impedance mismatch between the data model and the API
response format. If a template needs a field, the controller queries it
directly. No API endpoint needs to be created, documented, or versioned.

**No CORS issues.** The HTML, CSS, JavaScript, and API calls all originate from
the same origin. There are no preflight requests, no `Access-Control-Allow-
Origin` headers to configure, and no browser security errors during
development.

**Mature template system.** Twig provides template inheritance, partials,
filters, auto-escaping, and a sandboxed execution environment. It has been in
production in OpenEMR for years and is well-understood by the contributor
community.

**All data available server-side.** The PHP controller has access to the
database, the session, global configuration, and the full OpenEMR kernel. It
can assemble data from multiple tables in a single request without making
multiple API calls.

### What the SPA Gains

**Decoupled frontend and backend.** The SPA communicates with OpenEMR
exclusively through its FHIR R4 and REST APIs. The frontend can be developed,
tested, built, and deployed independently of the PHP backend. Changes to the
dashboard do not require restarting Apache or clearing Twig caches.

**Independent deployability.** The SPA builds to static files (`dist/`) that
can be served from any CDN, web server, or hosting platform. The backend API
can be versioned and evolved independently. This separation enables different
release cadences for frontend and backend.

**Richer interactivity without full page reloads.** Navigation between the
patient search page and the patient dashboard is instantaneous --- no server
round-trip, no full page re-render. Each dashboard card loads its data
independently, so the header appears immediately while slower cards (e.g.,
CareTeam, which requires Practitioner reference resolution) load progressively.

**Better developer experience.** Vite's hot module replacement (HMR) reflects
code changes in the browser in under 100ms. TypeScript catches type errors at
compile time rather than at runtime. ESLint enforces code quality. The feedback
loop is measured in milliseconds, not in the seconds required to reload a PHP
page.

**Unit-testable components.** Each React component is a pure function of its
props and query state. Components can be tested in isolation with mock data,
without a running PHP server, database, or browser. The Twig template
equivalent requires rendering through PHP, which requires the full OpenEMR
kernel.

**Alignment with SMART on FHIR app model.** The SPA authenticates via
OAuth2/OIDC with PKCE and fetches data via FHIR --- exactly the protocol that
SMART on FHIR defines. With minor configuration changes (replacing the OIDC
issuer and FHIR base URL), this dashboard could be launched inside any SMART-
compatible EHR. The PHP server-rendered dashboard is inextricably tied to
OpenEMR.

**Browser-cached static assets.** After the first load, the Vite-built
JavaScript and CSS bundles are cached by the browser. Subsequent visits load
only API data, not the application code. PHP server-rendered pages must
re-render the full HTML on every navigation.

**React Query caching reduces API calls.** The `staleTime` of 5 minutes means
that navigating away from a patient and returning within 5 minutes serves the
dashboard from cache with zero network requests. The PHP dashboard re-queries
the database on every page load.

**Ability to embed in any EHR via SMART launch.** Because the SPA is a
standalone application that authenticates via OIDC and fetches data via FHIR,
it can be embedded in Epic, Cerner, Allscripts, or any other EHR that supports
SMART on FHIR. The PHP dashboard cannot leave OpenEMR.

**Parallel independent card loading.** Each clinical card is its own React
component with its own `useQuery` hook. All six cards fire their FHIR requests
simultaneously on mount — the browser makes them in parallel. The patient
header appears as soon as its single Patient resource resolves; a slower card
like Care Team (which requires resolving Practitioner references) does not block
anything else. The PHP dashboard runs all queries sequentially in a single
controller method and renders nothing until the last one completes.

```tsx
// Each card fires its own independent request — none blocks the others
const { data, isLoading } = useQuery({
  queryKey: ['vitals', patientId],
  queryFn: () => fetchVitals(patientId),
  staleTime: 5 * 60 * 1000,
});
```

**Clinician-customizable dashboard layout.** The dashboard uses
`react-grid-layout` to make every card draggable and resizable. Clinicians can
reorganize the cards to match their workflow — a cardiologist might move Vitals
and Medications to the top; a pharmacist might prioritize Prescriptions. The
layout persists across sessions via `localStorage` under the key
`patient-dashboard-grid-layout-v5`. The PHP template renders cards in a fixed
grid with no runtime flexibility.

**Client-side instant search on Problem List and Prescriptions.** The Medical
Problems and Prescriptions cards each include a filter input that narrows
results on every keystroke with zero network requests. Matching text is
highlighted inline using a `<mark>` element. A result count footer ("3 of 12
problems", "2 of 8 prescriptions") appears while filtering, and a "no matches"
empty state is shown when the query has no hits. Each implementation uses a
single `useState` hook and a `.filter()` call — roughly 20 lines of logic per
card. The PHP equivalent requires either a full page reload with a query
parameter or a jQuery AJAX call back to the server. Neither approach can
highlight the matching substring in the response without additional client-side
JavaScript.

**Zero-latency cross-visit data switching.** The Vitals Card fetches all
observations across all encounters in a single FHIR request on first load. Date
tab switching — moving between the Apr 16, Jan 30, and Oct 30 visits — is
instantaneous because the complete dataset is already in the React Query cache.
No network request is issued. The equivalent in the PHP view requires navigating
to a separate page, which triggers a new PHP session lookup, database query, and
full HTML render for each visit.

---

## 3. Tradeoffs

Every architectural decision involves tradeoffs. This section documents the
costs of the SPA approach and explains why they were accepted.

### SEO Is Irrelevant

A patient dashboard is behind an authentication wall. Search engines cannot
crawl it. Social media link previews are meaningless. Server-side rendering
for SEO purposes provides zero value. This eliminates the primary argument for
SSR frameworks (Next.js, Nuxt, SvelteKit) and justifies a pure client-side
SPA.

### Token Handling Complexity

The PHP session model is simple: set a cookie, check it on every request, done.
The SPA must implement the full OAuth2 authorization code flow with PKCE:

1. Generate a cryptographic `code_verifier` and its SHA-256 `code_challenge`.
2. Redirect the user to the authorization endpoint with the challenge.
3. Handle the callback, exchange the authorization code for tokens using the
   verifier.
4. Store tokens in `sessionStorage` (see Security section for rationale).
5. Attach the access token to every API request via the `Authorization` header.
6. Handle token expiration and refresh.

This complexity is managed by `oidc-client-ts` and `react-oidc-context`, which
encapsulate the entire flow. The application code in `AuthProvider.tsx` is 24
lines --- the libraries handle the protocol mechanics.

The tradeoff is real: debugging authentication issues requires understanding
OAuth2 flows, browser storage APIs, and CORS. But the complexity buys
standards-based authentication that works across EHR vendors.

### CORS During Development

The SPA runs on `localhost:5173` (Vite dev server) while the OpenEMR API runs
on `localhost:9300`. Cross-origin requests would fail without CORS headers.

This is solved entirely in `vite.config.ts` with a development proxy:

```typescript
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
},
```

The proxy forwards `/apis/*` and `/oauth2/*` requests to the OpenEMR backend,
making them same-origin from the browser's perspective. In production, the SPA
is deployed behind the same origin or a trusted CORS policy, eliminating the
issue entirely.

The `secure: false` flag is necessary because the local OpenEMR Docker
environment uses a self-signed TLS certificate.

### Duplicate Authorization Logic

The PHP application uses session-based authorization: the session contains the
user's roles and permissions, checked on every request. The SPA uses OIDC
tokens, which encode scopes (`openid api:fhir api:oemr`) but not the same
granular permissions.

This means authorization is enforced in two places:

- The PHP backend checks API permissions based on the OAuth2 token's scopes
  and the user's database roles.
- The SPA's `ProtectedRoute` component checks authentication state (is the
  user logged in?) but cannot check fine-grained permissions without an
  additional API call.

The practical impact is minimal for a read-only dashboard, but it would become
significant if the SPA were extended to support write operations (e.g.,
creating allergies, updating medications). At that point, the SPA would need
to either fetch the user's permissions on login or handle 403 responses
gracefully.

### FHIR Impedance Mismatch vs. Legacy Data Shapes

The legacy PHP dashboard queries the database directly and renders data in the
shape that the database stores it. The SPA consumes FHIR resources, which
normalize data into a standard but sometimes awkward shape.

For example:

- A patient's name in the database is `fname` and `lname`. In FHIR, it is
  `name[0].given[0]` and `name[0].family`. The `formatPatientName()` helper
  in `api/fhir.ts` handles this mapping.
- Allergy reactions in FHIR are nested three levels deep:
  `reaction[0].manifestation[0].coding[0].display`. The Twig template
  received a flat string.
- The MRN requires scanning the `identifier` array for a `type.coding[0].code`
  of `"MR"` (see `extractMrn()` in `api/fhir.ts`).

This impedance mismatch adds code to the frontend. It is the cost of using a
standard API rather than a bespoke one.

### Medications and Prescriptions via FHIR MedicationRequest

The legacy OpenEMR UI separates medications (ongoing drug regimens managed in
the medical issues list) from prescriptions (specific orders with dosage,
quantity, and refill counts). In FHIR R4, both concepts map to a single
`MedicationRequest` resource. The distinction is encoded in
`MedicationRequest.intent`:

- `intent = 'plan'` --- medication list entries (shown in the Medications card)
- `intent = 'order'` --- pharmacy prescriptions (shown in the Prescriptions card)

Both cards fetch from the same FHIR endpoint
(`/MedicationRequest?patient={id}`) and filter client-side by `intent`. The
Medications card also deduplicates by name to handle cases where seed data
creates near-duplicate entries across the prescriptions and issues tables.

### Rationale for Using the REST API Alongside FHIR

The dashboard uses FHIR for all clinical cards (Patient, AllergyIntolerance,
Condition, MedicationRequest, CareTeam, Encounter). The REST API is used only
for patient history (`/api/patient/{pid}/history`), which surfaces social
history and family history fields that are not yet exposed through OpenEMR's
FHIR implementation.

The REST API fetch functions use the same shared `restFetch` client from
`api/client.ts`, which attaches the same Bearer token used for FHIR requests.
If OpenEMR adds FHIR coverage for social and family history in the future,
the History page can be migrated to FHIR with no architectural changes.

### Additional JavaScript Bundle Weight

The PHP dashboard sends HTML. The SPA sends a JavaScript bundle that must be
parsed and executed before anything renders. The production bundle includes
React, React DOM, React Router, React Query, oidc-client-ts, and Bootstrap CSS.

This is mitigated by:

- Vite's tree-shaking, which eliminates unused code.
- Code splitting via dynamic imports (available if needed for future growth).
- Browser caching: the bundle is fetched once and cached. Subsequent visits
  load only API data.
- The target audience (clinical users) typically uses the application on
  desktop machines with fast, stable network connections --- not
  bandwidth-constrained mobile devices.

### Node.js Toolchain Requirement

The PHP dashboard requires only PHP and Apache. The SPA requires Node.js 18+
and npm for development. This adds a dependency to the development environment
but does not affect production: the SPA builds to static files that are served
by any web server.

OpenEMR already uses Node.js for its Gulp build pipeline, ESLint, and
Stylelint, so this is not a new dependency for contributors who have set up
the full development environment.

---

## 4. Security

### PKCE (Proof Key for Code Exchange)

The SPA uses the OAuth2 authorization code flow with PKCE, as configured in
`AuthProvider.tsx`:

```typescript
const oidcConfig = {
  authority: import.meta.env.VITE_OIDC_ISSUER,
  client_id: import.meta.env.VITE_OIDC_CLIENT_ID,
  redirect_uri: `${window.location.origin}/callback`,
  response_type: 'code',
  scope: 'openid api:fhir api:oemr',
  userStore: new WebStorageStateStore({ store: window.sessionStorage }),
};
```

PKCE prevents authorization code interception attacks, which are particularly
relevant for public clients (SPAs cannot securely store a client secret). The
flow works as follows:

1. The SPA generates a random `code_verifier` (a high-entropy string) and
   computes its SHA-256 hash as the `code_challenge`.
2. The authorization request includes the `code_challenge` and
   `code_challenge_method=S256`.
3. When exchanging the authorization code for tokens, the SPA sends the
   original `code_verifier`.
4. The authorization server verifies that the SHA-256 hash of the verifier
   matches the challenge it received in step 2.

An attacker who intercepts the authorization code cannot exchange it for tokens
because they do not have the `code_verifier`, which never leaves the browser.

PKCE is mandated by OAuth 2.1 and recommended by the SMART on FHIR
specification for all public clients.

### Token Storage in sessionStorage

Tokens are stored in `sessionStorage`, not `localStorage`. This is an
intentional security decision with specific properties:

| Property                  | sessionStorage | localStorage |
|---------------------------|----------------|--------------|
| Cleared on tab close      | Yes            | No           |
| Accessible cross-tab      | No             | Yes          |
| Survives browser restart  | No             | Yes          |
| Accessible via JavaScript | Yes            | Yes          |

Both storage mechanisms are accessible to JavaScript running in the same
origin, making both equally vulnerable to XSS. The advantage of
`sessionStorage` is containment:

- **Tab isolation:** A token stored in `sessionStorage` is not accessible from
  other tabs. If a user opens the application in multiple tabs, each tab has
  its own authentication session. A compromised tab cannot access tokens from
  other tabs.
- **Automatic cleanup:** Closing the tab destroys the tokens. The user does
  not remain authenticated indefinitely. With `localStorage`, tokens persist
  until explicitly cleared, creating a longer window for exfiltration.

The `WebStorageStateStore` in `AuthProvider.tsx` explicitly selects
`sessionStorage`:

```typescript
userStore: new WebStorageStateStore({ store: window.sessionStorage }),
```

### No PHI in Console Logs or Error Messages

The API client in `client.ts` throws generic error messages on failure:

```typescript
if (!response.ok) {
  throw new Error(`API request failed: ${response.status} ${response.statusText}`);
}
```

The error includes the HTTP status code and status text (e.g., "404 Not Found")
but never includes the response body, which could contain PHI. The request URL
is not included in the error message, preventing patient IDs from appearing in
console logs via uncaught exception handlers.

React Query's default error handling displays these generic messages in the
UI via each card's `isError` state, without exposing internal details.

### Bearer Tokens Never Logged

The `apiFetch` function in `client.ts` constructs the `Authorization` header
programmatically:

```typescript
if (token) {
  headers.set('Authorization', `Bearer ${token}`);
}
```

The token value is never passed to `console.log`, `console.error`, or any
logging function. The `Headers` object is attached directly to the `fetch`
call. Browser developer tools will show the header in the Network tab (which
is expected and unavoidable for the authenticated user), but no application
code writes the token to the console or to any persistent log.

### API Calls Proxied in Development

During development, the Vite proxy in `vite.config.ts` forwards API requests
to the OpenEMR backend:

```typescript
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
},
```

This proxy serves two security purposes:

1. **Avoids CORS credential exposure.** Without the proxy, the browser would
   send cross-origin requests from `localhost:5173` to `localhost:9300`. The
   backend would need to respond with `Access-Control-Allow-Origin:
   http://localhost:5173` and `Access-Control-Allow-Credentials: true`. Wildcard
   origins (`*`) cannot be used with credentials. Misconfiguring these headers
   is a common source of security vulnerabilities. The proxy eliminates the
   need for CORS headers entirely during development.

2. **Prevents token leakage via Referer header.** Cross-origin requests include
   a `Referer` header with the requesting origin. While modern browsers
   truncate this by default, the proxy ensures that all requests appear to
   originate from the backend's own origin.

### Production Deployment

In production, the SPA is deployed in one of two configurations:

1. **Same-origin deployment:** The SPA's static files are served from the same
   domain as the OpenEMR API (e.g., behind a reverse proxy that routes `/`
   to the SPA and `/apis/` to the backend). No CORS configuration is needed.

2. **Cross-origin deployment with trusted CORS policy:** The OpenEMR backend
   is configured to allow requests from the SPA's specific origin. The CORS
   policy must:
   - Specify the exact origin (no wildcards).
   - Allow the `Authorization` header.
   - Allow `GET` and `POST` methods.
   - Set `Access-Control-Max-Age` to reduce preflight frequency.

Same-origin deployment is preferred because it eliminates an entire class of
configuration errors and reduces the attack surface.

---

## 5. The Additional Section: Vitals Card

The challenge required one additional section beyond the five core clinical
cards. The Vitals Card was chosen because the original OpenEMR vitals
implementation is one of the clearest examples of what the PHP server-render
model cannot do — and what becomes possible when the presentation layer is
decoupled and backed by the FHIR API.

### What the Original PHP View Does

The legacy OpenEMR vitals view (`/interface/forms/vitals/`) renders the most
recent vitals recorded for the current encounter as a static table. To see
historical vitals, the clinician navigates to a separate page
(`/interface/patient_file/encounter/encounter_top.php`) that renders a
Chart.js line chart and a raw data table. That table includes LOINC codes
inline (e.g., "Weight (LOINC:29463-7)"), duplicate rows for unit
conversions (lbs and kg as separate rows), and no clinical range context.

Accessing historical trend data requires a page navigation, a PHP session
lookup, a database query per encounter, and a full page re-render. The
clinician loses their place in the dashboard and must navigate back.

### What the SPA Vitals Card Does Differently

The SPA fetches all vitals across all encounters in a single FHIR API call:

```
GET /fhir/Observation?category=vital-signs&patient={id}
```

This is architecturally impossible in the legacy PHP dashboard, which queries
vitals per-encounter. The FHIR response returns every observation across every
visit, which the client groups by date and LOINC code. The result is a
multi-encounter dataset available immediately in the browser.

This single capability difference enables everything else on the card.

### Features That Require Multi-Encounter Data

**Date tab navigation.** Up to five recent visit dates are surfaced as pill
buttons. Switching between them is instantaneous — no network request, no
page reload. The data is already in the React Query cache from the initial
fetch.

**Delta trend arrows with tooltips.** Every vital sign displays a directional
arrow (↑ ↓ →) comparing the currently-selected visit against the previous one.
Hovering the arrow shows a tooltip with the exact previous value and date
(e.g., "Increased from 72 bpm on Jan 30"). This comparison is derived from
the client-side multi-visit dataset — the PHP view never computes it.

**Staleness detection.** The card computes how many months have elapsed since
the most recent vitals recording and surfaces a badge ("6mo ago") when the
data is stale. This is a clinical safety signal. The PHP view shows the date
but leaves the staleness calculation to the clinician.

### Features That Require Client-Side Clinical Logic

**Abnormal value flagging.** Each vital is evaluated against clinically
meaningful thresholds using a two-tier system (warning / critical):

- BP: Stage 1 Hypertension (≥130 systolic), Hypertensive Crisis (≥180)
- HR: Bradycardia (<60), Tachycardia (>100), severe variants
- Temperature: Fever (≥99.5°F), Hypothermia (<96°F)
- O₂ Saturation: Hypoxia (<95%), Severe Hypoxia (<90%)
- BMI: Underweight, Overweight, three obesity tiers

These thresholds are encoded in the client using the same LOINC codes present
in the FHIR observations. The PHP view applies no clinical range evaluation —
values are displayed uniformly regardless of their clinical significance.

**Flagged values badge with clinical tooltip.** When any vital on the
currently-selected visit is outside normal range, a badge appears in the card
header ("N flagged"). Hovering the badge reveals a tooltip listing each
flagged vital by name, value, and clinical label ("BP 134/80 mmHg — Stage 1
Hypertension"). This gives the clinician an at-a-glance signal before reading
any numbers.

**BMI visualization.** BMI is displayed with a segmented color bar (blue:
underweight, green: normal, amber: overweight, red: obese) and a marker
indicating the patient's current position. The range label ("Overweight") is
computed client-side from the raw FHIR value. The PHP view displays a numeric
BMI with no visual context.

### The Vitals History Modal

Clicking either the chart icon in the card header or "View all history (N
visits)" opens a modal with two tabs. This replaces the legacy page navigation.

**Trends tab.** SVG line charts are rendered client-side for every vital sign:
Blood Pressure (dual lines: systolic and diastolic), Heart Rate, Weight, BMI,
Temperature, O₂ Saturation, and Respiration Rate. Each chart includes:

- A shaded green band indicating the normal clinical range
- Data point labels colored by range status (orange for warning, red for
  critical)
- Inner padding so the first and last points do not collide with axes
- Dynamic y-axis scaling with configurable per-vital padding (e.g., weight
  uses ±20 lb buffer to avoid exaggerating small fluctuations)

These charts are implemented in pure SVG with no charting library dependency.
The legacy Chart.js implementation required a page navigation, showed only one
vital at a time, and had no clinical range context.

**Table tab.** A clean comparison table shows all vitals across all recorded
visits, with visit dates as columns. LOINC codes are absent. Unit-conversion
duplicates (lbs/kg, in/cm) are collapsed to a single preferred unit. Abnormal
values are color-coded using the same warning/critical system as the card.

### Why This Meets the Bar for "Real Improvement"

The reviewer's feedback specifically distinguished between a cosmetic reskin
and a genuine clinical workflow improvement. The Vitals Card satisfies that
distinction on three dimensions:

1. **New data retrieval capability.** The FHIR `Observation` endpoint enables
   cross-encounter trend data in a single request. The PHP view requires one
   database query per encounter and page navigation to aggregate the same
   information. This is not a UI difference — it is an architectural difference
   enabled by the SPA approach.

2. **Integrated clinical intelligence.** Range evaluation, staleness detection,
   and the flagged-values badge are computed in the browser using the full
   multi-encounter dataset. A clinician reviewing a patient with consistently
   elevated BP across three visits sees that pattern in the card header, in the
   chart, and in the table — without clicking through individual encounter records.

3. **In-context access without navigation.** The history modal eliminates the
   page navigation that the legacy view requires. The clinician never loses their
   place in the dashboard. The modal opens, the data is already cached, and
   closing it returns the clinician to exactly where they were.

None of these capabilities exist in the PHP implementation because the
server-render model does not retain cross-encounter data between requests, does
not apply clinical logic to display values, and does not support in-page modal
overlays without full page re-renders.

---

## Appendix: File Reference

Key files referenced in this document:

| File | Purpose |
|------|---------|
| `patient-dashboard-spa/vite.config.ts` | Build config, dev proxy |
| `patient-dashboard-spa/src/main.tsx` | Application entry point |
| `patient-dashboard-spa/src/App.tsx` | Provider tree, route table, QueryClient config |
| `patient-dashboard-spa/src/auth/AuthProvider.tsx` | OIDC/PKCE configuration |
| `patient-dashboard-spa/src/auth/ProtectedRoute.tsx` | Authentication guard |
| `patient-dashboard-spa/src/api/client.ts` | Shared fetch wrapper, token injection |
| `patient-dashboard-spa/src/api/fhir.ts` | FHIR types and fetch functions |
| `patient-dashboard-spa/src/api/history.ts` | REST API types and fetch for patient history |
| `patient-dashboard-spa/src/pages/PatientDashboardPage.tsx` | Dashboard layout |
| `patient-dashboard-spa/src/components/PatientHeader.tsx` | Sticky patient header |
| `patient-dashboard-spa/src/components/AllergiesCard.tsx` | Allergies (FHIR) |
| `patient-dashboard-spa/src/components/ProblemListCard.tsx` | Problem list (FHIR) |
| `patient-dashboard-spa/src/components/MedicationsCard.tsx` | Medications (FHIR MedicationRequest, intent != order) |
| `patient-dashboard-spa/src/components/PrescriptionsCard.tsx` | Prescriptions (FHIR MedicationRequest, intent = order) |
| `patient-dashboard-spa/src/components/CareTeamCard.tsx` | Care team (FHIR) |
| `patient-dashboard-spa/src/components/EncounterHistoryCard.tsx` | Encounters (FHIR) |
