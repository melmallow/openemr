# Patient Dashboard Modernization (Custom Module) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver a modern patient dashboard as an OpenEMR custom module that preserves current UX while sourcing all data from OpenEMR OAuth2/OIDC and FHIR APIs.

**Architecture:** Build a React + TypeScript SPA inside a custom module, expose a module route that serves the SPA shell, and use OAuth2/OIDC PKCE for tokens. The module does not add business APIs; it only hosts frontend assets and optional route glue while data reads come from `/apis/default/fhir/*`.

**Tech Stack:** OpenEMR custom module framework, PHP 8.2 route bootstrap, React 19, Vite 6, TypeScript, TanStack Query, OIDC PKCE client.

---

## File Structure

| File | Responsibility |
|------|----------------|
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/module.json` | Module metadata and registration |
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/src/Bootstrap.php` | Registers module routes for SPA shell |
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/index.php` | SPA host page entrypoint |
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/app/` | Built SPA static assets |
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/` | React source, build config, package scripts |
| `interface/modules/custom_modules/oe-module-patient-dashboard-modern/README.md` | Local setup and run instructions |
| `PATIENT_DASHBOARD_MIGRATION.md` | Required framework decision and tradeoff defense |

---

### Task 1: Scaffold custom module skeleton

**Files:**
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/module.json`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/src/Bootstrap.php`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/index.php`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/README.md`

- [ ] **Step 1: Create module directory tree**

Run:
```bash
mkdir -p interface/modules/custom_modules/oe-module-patient-dashboard-modern/{src,public,frontend}
```
Expected: folders created with no error.

- [ ] **Step 2: Add module metadata**

Create `module.json` with module name, version, and bootstrap class path matching conventions used by `oe-module-clinical-copilot` and `oe-module-dashboard-context`.

- [ ] **Step 3: Add Bootstrap route registration**

In `src/Bootstrap.php`, register a GET route such as `/patient-dashboard-modern` to return `public/index.php`.

- [ ] **Step 4: Add shell entrypoint**

In `public/index.php`, output the SPA container (`<div id="root"></div>`) and include built asset paths from `public/app/`.

- [ ] **Step 5: Verify module discovery**

Run:
```bash
php -l interface/modules/custom_modules/oe-module-patient-dashboard-modern/src/Bootstrap.php && php -l interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/index.php
```
Expected: `No syntax errors detected` for both files.

---

### Task 2: Scaffold frontend app inside the module

**Files:**
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/package.json`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/vite.config.ts`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/main.tsx`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/App.tsx`

- [ ] **Step 1: Initialize React + TS app**

Run:
```bash
cd interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend && npm create vite@latest . -- --template react-ts
```
Expected: Vite template files generated.

- [ ] **Step 2: Add runtime dependencies**

Run:
```bash
cd interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend && npm install @tanstack/react-query react-router-dom react-oidc-context
```
Expected: dependency install completes.

- [ ] **Step 3: Configure Vite output to module public path**

Set `build.outDir` to `../public/app` and configure base path to load from module route.

- [ ] **Step 4: Build and verify assets land in module public**

Run:
```bash
cd interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend && npm run build
```
Expected: hashed JS/CSS files written under `public/app/assets`.

---

### Task 3: Implement OAuth2/OIDC PKCE bootstrap

**Files:**
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/auth/oidc.ts`
- Modify: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/main.tsx`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/.env.example`

- [ ] **Step 1: Define environment contract**

Add `.env.example`:
```bash
VITE_OIDC_AUTHORITY=https://localhost:9300/oauth2/default
VITE_OIDC_CLIENT_ID=replace_with_registered_client_id
VITE_OIDC_REDIRECT_URI=https://localhost:9300/interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/callback
VITE_FHIR_BASE=https://localhost:9300/apis/default/fhir
```

- [ ] **Step 2: Configure OIDC provider**

Implement `oidc.ts` with Authorization Code + PKCE, `openid profile fhirUser` plus patient read scopes for required resources.

- [ ] **Step 3: Wire auth gate in app bootstrap**

Wrap app root in OIDC context and route unauthenticated users to login.

- [ ] **Step 4: Verify token retrieval**

Run:
```bash
cd interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend && npm run dev
```
Expected: login redirect succeeds and access token appears in runtime auth state.

---

### Task 4: Build FHIR client and patient context flow

**Files:**
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/api/fhirClient.ts`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/state/patientContext.tsx`
- Modify: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/App.tsx`

- [ ] **Step 1: Add authenticated FHIR fetch wrapper**

Implement `fhirClient.ts` to inject bearer token and parse OperationOutcome errors.

- [ ] **Step 2: Add patient selection source**

Implement a simple patient picker (`Patient?name=`) or URL `patientId` parameter route.

- [ ] **Step 3: Persist active patient in context**

Expose `patientId`, `setPatientId`, and reset-on-logout behavior.

- [ ] **Step 4: Verify patient fetch**

Use test call to `Patient/{id}` and confirm rendered identity fields in app.

---

### Task 5: Implement required dashboard sections with parity mapping

**Files:**
- Create: `frontend/src/components/PatientHeader.tsx`
- Create: `frontend/src/components/cards/AllergiesCard.tsx`
- Create: `frontend/src/components/cards/ProblemsCard.tsx`
- Create: `frontend/src/components/cards/MedicationsCard.tsx`
- Create: `frontend/src/components/cards/PrescriptionsCard.tsx`
- Create: `frontend/src/components/cards/CareTeamCard.tsx`
- Create: `frontend/src/components/cards/EncounterHistoryCard.tsx` (chosen extra section)

- [ ] **Step 1: Patient header**

Map from `Patient/{id}`: display name, DOB, gender, MRN identifier, active status.

- [ ] **Step 2: Allergies**

`AllergyIntolerance?patient=Patient/{id}` with reaction and criticality.

- [ ] **Step 3: Problems**

`Condition?patient=Patient/{id}&clinical-status=active`.

- [ ] **Step 4: Medications + prescriptions**

Use `MedicationRequest?patient=Patient/{id}` and split into two views by status/intent aligned to current dashboard semantics.

- [ ] **Step 5: Care team**

`CareTeam?patient=Patient/{id}` and resolve participant display names.

- [ ] **Step 6: Extra section**

Implement encounter history via `Encounter?patient=Patient/{id}&_sort=-date`.

- [ ] **Step 7: Visual parity pass**

Align headings, card ordering, spacing, and empty-state text with templates under `templates/patient/card/` and `templates/patient/dashboard_header.html.twig`.

---

### Task 6: Wire module route into patient navigation

**Files:**
- Modify: `interface/main/tabs/menu/menus/patient_menus/standard.json`
- Optional Modify (if site override used): `sites/default/documents/custom_menus/patient_menus/Custom.json`

- [ ] **Step 1: Add alternate dashboard URL entry**

Point dashboard menu target to module route in dev branch only (or add a second “Modern Dashboard” item during rollout).

- [ ] **Step 2: Preserve rollback path**

Keep legacy `demographics.php` link accessible for side-by-side validation.

- [ ] **Step 3: Validate tab launch**

Open patient chart and verify route loads module-hosted SPA in the patient tab context.

---

### Task 7: Testing and quality checks

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/README.md`
- Create: `interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend/src/__tests__/` (if test harness added)

- [ ] **Step 1: Frontend type/lint checks**

Run:
```bash
cd interface/modules/custom_modules/oe-module-patient-dashboard-modern/frontend && npm run build
```
Expected: successful production build.

- [ ] **Step 2: PHP syntax checks for module files**

Run:
```bash
php -l interface/modules/custom_modules/oe-module-patient-dashboard-modern/src/Bootstrap.php && php -l interface/modules/custom_modules/oe-module-patient-dashboard-modern/public/index.php
```
Expected: no syntax errors.

- [ ] **Step 3: Manual acceptance checklist**

Verify login, header, five required cards, encounter extra section, loading/empty/error states, and no backend schema changes.

---

### Task 8: Required defense document

**Files:**
- Create: `PATIENT_DASHBOARD_MIGRATION.md`

- [ ] **Step 1: Document framework decision**

Compare React module approach vs standalone and explain why module packaging is better for OpenEMR integration.

- [ ] **Step 2: Document gains**

State improvements in UI state handling, typed API contracts, and deployable frontend artifact model.

- [ ] **Step 3: Document tradeoffs**

Cover token complexity, build tooling overhead, and temporary duplication with legacy dashboard during migration.

- [ ] **Step 4: Document security posture**

PKCE flow, bearer handling, no PHI in logs, and scope minimization strategy.

---

## Self-review checklist

| Challenge requirement | Covered in task |
|----------------------|-----------------|
| OAuth2/OIDC auth | Task 3 |
| Patient header | Task 5, Step 1 |
| Allergies/problems/medications/prescriptions/care team | Task 5, Steps 2-5 |
| One extra section | Task 5, Step 6 (encounter history) |
| Framework defense doc | Task 8 |
| No backend rewrite | Tasks only add module hosting and frontend assets |

## Execution handoff

Plan complete and saved to `docs/superpowers/plans/2026-05-06-patient-dashboard-modernization-custom-module.md`. Two execution options:

1. **Subagent-Driven (recommended)** - Dispatch one subagent per task with review checkpoints.
2. **Inline Execution** - Execute tasks in this session in phases with checkpoints.

Which approach?
