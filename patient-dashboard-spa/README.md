# Patient Dashboard SPA

Modern React reimplementation of the OpenEMR patient dashboard, consuming FHIR R4 and standard REST APIs.

## Prerequisites

- Node.js 20+ (use `nvm use` — `.nvmrc` included)
- A running OpenEMR instance with APIs enabled (Administration > Config > Connectors)

## Quick Start

```bash
cd patient-dashboard-spa
nvm use           # Switch to Node 20
npm install
npm run dev       # Starts at http://localhost:5173
```

## Environment Variables

Copy `.env.development` and configure:

- `VITE_OIDC_ISSUER` — OpenEMR OAuth2 issuer URL (e.g., `https://localhost:9300/oauth2/default`)
- `VITE_OIDC_CLIENT_ID` — OAuth client ID from registration
- `VITE_FHIR_BASE` — FHIR API base URL
- `VITE_REST_BASE` — Standard REST API base URL

## OAuth Client Registration

Before the SPA can authenticate, register an OAuth client with your OpenEMR instance:

```bash
curl -k -X POST 'https://localhost:9300/oauth2/default/registration' \
  -H 'Content-Type: application/json' \
  --data '{
    "client_name": "Patient Dashboard SPA",
    "redirect_uris": ["http://localhost:5173/callback"],
    "scope": "openid fhirUser offline_access patient/Patient.rs patient/AllergyIntolerance.rs patient/Condition.rs patient/MedicationRequest.rs patient/CareTeam.rs patient/Encounter.rs api:oemr api:fhir"
  }'
```

Copy the returned `client_id` into your `.env.development`.

## Production Build

```bash
npm run build     # Output in dist/
```

## Architecture

- `src/auth/` — OAuth2/OIDC with PKCE via react-oidc-context
- `src/api/` — FHIR and REST API fetch wrappers
- `src/components/` — Clinical card components
- `src/pages/` — Patient search and dashboard pages
- `src/context/` — React context for patient state
