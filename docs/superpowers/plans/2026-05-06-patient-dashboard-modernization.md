# Patient Dashboard Modernization (AgentForge W2 Surprise Challenge)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Reimplement the OpenEMR patient dashboard presentation layer as a standalone modern SPA that loads all clinical data from existing OpenEMR **FHIR R4** (and OAuth2/OIDC) APIs—no backend changes, UX aligned with the current demographics dashboard.

**Architecture:** A TypeScript SPA (recommended: **React 19 + Vite 6**) built as static assets, optionally embedded behind a thin PHP “shell” route in a custom module for same-origin deployment during demos. Data reads go to both `GET /apis/default/fhir/...` (FHIR R4) and `GET /apis/default/api/...` (standard REST) with Bearer tokens from SMART/OIDC. Prefer FHIR endpoints for clinical cards; fall back to the standard REST API where FHIR creates an impedance mismatch (e.g., the medications vs. prescriptions split). Map API JSON to view models that mirror the existing Twig cards under `templates/patient/card/` for visual parity.

**Tech Stack:** Vite, React, TypeScript, `react-oidc-context` / `oidc-client-ts` (PKCE), `@tanstack/react-query` for caching, CSS aligned with Bootstrap 4.6 tokens already used in OpenEMR (or duplicate spacing from existing cards).

---

## Challenge checklist (from PDF)

| Requirement | Implementation anchor |
|-------------|----------------------|
| OAuth2 / OpenID Connect | SMART app registration + Authorization Code + PKCE; see `Documentation/api/AUTHENTICATION.md`, `Documentation/api/SMART_ON_FHIR.md`. Use `react-oidc-context` / `oidc-client-ts` (browser-compatible); do NOT use `openid-client` (server-side only). |
| Patient header | `Patient` resource: name, birthDate, gender, identifiers (MRN), `active` |
| Allergies | `AllergyIntolerance?patient=Patient/{id}` |
| Problem list | `Condition?patient=Patient/{id}` (filter `clinicalStatus` client-side; server does not support this search param) |
| Medications | Combine `MedicationRequest` (+ verify list meds coverage in your OpenEMR dataset); align with dashboard’s med vs Rx split |
| Prescriptions | `MedicationRequest` (and optionally `MedicationDispense` if shown separately in legacy UI) |
| Care Team | `CareTeam?patient=Patient/{id}` (+ resolve `Practitioner` / `Organization` references) |
| One extra section | Pick one: `Encounter`, `Observation` (vitals), `Immunization`, `Appointment`, or `DocumentReference` (notes)—whichever matches your parity story |
| Written defense | **`PATIENT_DASHBOARD_MIGRATION.md`** at repo root (framework choice, gains vs PHP, tradeoffs)—graded deliverable |

---

## Reference implementation (parity targets)

Study these before building UI so layout and fields match “May 2025 UX” baseline:

| Area | Primary files |
|------|----------------|
| Dashboard route | `interface/patient_file/summary/demographics.php` |
| Header | `interface/patient_file/summary/dashboard_header.php`, `templates/patient/dashboard_header.html.twig` |
| Cards | `templates/patient/card/allergies.html.twig`, `medical_problems.html.twig`, `medication.html.twig`, `rx.html.twig`, `manage_care_team.html.twig`, etc. |
| Menu entry | `interface/main/tabs/menu/menus/patient_menus/standard.json` (`demographics.php`) |

FHIR base URL pattern (dev): `https://localhost:9300/apis/default/fhir` — see `FHIR_README.md`, full reference `Documentation/api/FHIR_API.md`.

---

## Suggested repo layout

Pick **one** integration style (both satisfy “modern framework + APIs only”):

**Option A — Standalone folder (simplest for demos)**

| Path | Responsibility |
|------|----------------|
| `patient-dashboard-spa/` (repo root) | Vite app: `src/`, `index.html`, env-based `VITE_FHIR_BASE`, `VITE_OIDC_*` |
| `PATIENT_DASHBOARD_MIGRATION.md` | Framework defense (required) |

**Option B — Custom module wrapper (fits OpenEMR packaging)**

| Path | Responsibility |
|------|----------------|
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/` | Built SPA (`npm run build` output) |
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/src/` | PHP shim: optional route that serves `index.html` + passes no PHI (patient id only via FHIR after auth) |
| `PATIENT_DASHBOARD_MIGRATION.md` | Framework defense (required) |

---

## Phase 0 — Environment & API readiness

- [ ] Enable **Standard REST API** and **FHIR API** in OpenEMR: Administration → Config → Connectors (per `API_README.md`).
- [ ] Set **Site Address** for OAuth redirects (`Documentation/api/AUTHENTICATION.md`).
- [ ] Register a SMART/OAuth client for your SPA redirect URI:

```bash
curl -X POST 'https://localhost:9300/oauth2/default/registration' \
  -H 'Content-Type: application/json' \
  --data '{
    "client_name": "Patient Dashboard SPA",
    "redirect_uris": ["http://localhost:5173/callback"],
    "scope": "openid fhirUser offline_access patient/Patient.rs patient/AllergyIntolerance.rs patient/Condition.rs patient/MedicationRequest.rs patient/CareTeam.rs patient/Encounter.rs"
  }'
```

- [ ] Extend `scope` string to include whichever resource types your “extra section” needs (e.g. `patient/Observation.rs`, `patient/Immunization.rs`).
- [ ] Confirm metadata: `curl -s 'https://localhost:9300/apis/default/fhir/metadata' | head`

---

## Phase 1 — SPA scaffold & OIDC

### Task 1: Create Vite + React + TS project

**Files:**
- Create: `patient-dashboard-spa/package.json`, `vite.config.ts`, `tsconfig.json`, `src/main.tsx`, `src/App.tsx`

- [ ] **Step 1:** `npm create vite@latest patient-dashboard-spa -- --template react-ts`
- [ ] **Step 2:** Add dependencies: `react-router-dom`, `@tanstack/react-query`, `react-oidc-context` (wraps `oidc-client-ts`), `bootstrap` (optional, for parity)
- [ ] **Step 3:** Add `.env.development`:

```bash
VITE_OIDC_ISSUER=https://localhost:9300/oauth2/default
VITE_OIDC_CLIENT_ID=<from_registration>
VITE_FHIR_BASE=https://localhost:9300/apis/default/fhir
VITE_REST_BASE=https://localhost:9300/apis/default/api
```

- [ ] **Step 4:** Implement PKCE login: redirect to authorize endpoint, handle `/callback`, store tokens in memory + sessionStorage (avoid localStorage for refresh tokens unless required).
- [ ] **Step 5:** `npm run dev` — verify you receive `access_token` and can call `/fhir/Patient` with `Authorization: Bearer`.

### Task 2: Patient context selection

The legacy dashboard assumes an active `pid` from OpenEMR session; the SPA must pick a patient explicitly unless you implement **EHR launch** (`launch` + `launch_context`—advanced).

- [ ] **Step 1:** Minimal flow: search page → `GET /fhir/Patient?name=` or use known test Patient id from dev DB.
- [ ] **Step 2:** Store selected `patientId` (FHIR logical id) in router state or React context.

---

## Phase 2 — Patient header

### Task 3: Header component

**Files:**
- Create: `patient-dashboard-spa/src/components/PatientHeader.tsx`
- Create: `patient-dashboard-spa/src/api/fhir.ts` (fetch wrapper with Bearer)

- [ ] **Step 1:** `GET /fhir/Patient/{id}` — map:

  - Name: `name[0].text` or `family` + `given`
  - DOB: `birthDate`
  - Sex: `gender` (FHIR); note legacy UI may show administrative sex—document mapping)
  - MRN: first `identifier` where `type.coding` or system matches site convention (inspect payload from your instance)
  - Active: `active` boolean

- [ ] **Step 2:** Match typography/layout to `templates/patient/dashboard_header.html.twig` (sticky bar, key lines).

---

## Phase 3 — Clinical cards (FHIR + REST API)

Use `react-query` with keys like `['allergies', patientId]`.

### Task 4: Allergies card

- [ ] `GET AllergyIntolerance?patient=Patient/{id}` — table rows: substance/reaction/criticality/onset when present.

### Task 5: Problem list card

- [ ] `GET Condition?patient=Patient/{id}` — display `code.text`, onset, recorder. **Note:** OpenEMR's FHIR Condition endpoint does not support the `clinical-status` search parameter; filter active conditions client-side by checking `resource.clinicalStatus.coding[0].code === 'active'`.

### Task 6: Medications card

- [ ] `GET MedicationRequest?patient=Patient/{id}&status=active` — dosageInstruction, authoredOn.
- [ ] Cross-check legacy `templates/patient/card/medication.html.twig` for columns. OpenEMR splits “list meds” vs “prescriptions” in the legacy UI. If both map to `MedicationRequest` in FHIR and cannot be distinguished, fall back to the **standard REST API**: `GET /api/patient/{pid}/medication` for list meds and `GET /api/patient/{pid}/prescription` for Rx. The requirements PDF explicitly allows both REST and FHIR APIs. Document the approach in `PATIENT_DASHBOARD_MIGRATION.md`.

### Task 7: Prescriptions card

- [ ] If legacy distinguishes Rx refill workflow, mirror columns from `templates/patient/card/rx.html.twig`. Prefer the standard REST API endpoint `GET /api/patient/{pid}/prescription` if FHIR `MedicationRequest` conflates list meds and prescriptions. Use `MedicationDispense` only if the legacy UI shows pharmacy/dispense status.

### Task 8: Care Team card

- [ ] `GET CareTeam?patient=Patient/{id}` — expand participant members; resolve `Practitioner.name` via secondary GETs per participant reference. **Note:** OpenEMR does not support `_include` on CareTeam; individual `GET Practitioner/{id}` calls are required to resolve names.

---

## Phase 4 — One additional section (pick one)

| Choice | FHIR endpoint |
|--------|----------------|
| Encounter history | `Encounter?patient=Patient/{id}` (sort client-side by `period.start`; `_sort` is not supported) |
| Vitals | `Observation?patient=Patient/{id}&category=vital-signs` |
| Lab results | `Observation?patient=Patient/{id}&category=laboratory` |
| Immunizations | `Immunization?patient=Patient/{id}` |
| Appointments | `Appointment?patient=Patient/{id}` |
| Notes | `DocumentReference?patient=Patient/{id}&category=clinical-notes` (note: plural `clinical-notes`, not `clinical-note`) |

- [ ] Implement one section with loading/error/empty states consistent with other cards.

---

## Phase 5 — Quality, parity, documentation

### Task 9: Parity pass

- [ ] Side-by-side: legacy `demographics.php` vs SPA for the same patient—column headers, ordering, empty states.
- [ ] Capture screenshots for appendix in `PATIENT_DASHBOARD_MIGRATION.md` (optional but persuasive).

### Task 10: `PATIENT_DASHBOARD_MIGRATION.md` (graded)

Must explicitly cover:

1. **Framework choice** — why React+Vite+TS (ecosystem, hiring velocity, FHIR typings, React Query) vs alternatives you rejected (Vue, SvelteKit, Angular).
2. **What PHP server-render gave you** vs **what SPA gains** — DX, testability, SMART ecosystem alignment, bundle caching.
3. **Tradeoffs** — SEO irrelevant here; token handling complexity; CORS; duplicate authorization logic; FHIR impedance mismatch vs legacy SQL-shaped Twig data; rationale for using standard REST API alongside FHIR where parity required it (medications/prescriptions split).
4. **Security** — PKCE, token storage choice, no PHI in logs.

### Task 11: Build & handoff

- [ ] `npm run build` — verify production bundle runs against HTTPS dev OpenEMR.
- [ ] README section: how graders run the app locally (env vars, OAuth client registration).

---

## Self-review (spec coverage)

| PDF requirement | Planned phase |
|-----------------|---------------|
| OAuth2/OIDC | Phase 1 |
| Patient header | Phase 2 |
| Five clinical cards via FHIR + REST API | Phase 3 |
| Extra section | Phase 4 |
| Migration defense doc | Phase 5 |
| No backend changes | Enforced—read-only via FHIR + standard REST APIs |

**Gaps to resolve during implementation:** Exact MRN identifier system URI for your OpenEMR site. The medications vs. prescriptions split is addressed by allowing the standard REST API (`/api/patient/{pid}/medication` and `/api/patient/{pid}/prescription`) as a fallback when FHIR `MedicationRequest` conflates both.

---

## Execution handoff

**Plan saved to:** `docs/superpowers/plans/2026-05-06-patient-dashboard-modernization.md`

**Execution options:**

1. **Subagent-driven** — one subagent per phase/task; review between merges.
2. **Inline** — execute sequentially in this workspace with checkpoints after Phase 1 and Phase 3.

Which approach do you want?
