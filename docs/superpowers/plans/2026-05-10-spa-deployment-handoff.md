# Patient Dashboard SPA - Deployment Status (May 10, 2026)

## What's Working
- **SPA dashboard loads** with patient data (allergies, medical problems, prescriptions, medications, vitals)
- **Clinical Co-Pilot widget** appears with patient context
- **Patient header** shows correct patient info
- **OAuth authentication** is fully configured and functional
- **SPA works when loaded directly** at `https://openemr-production-f23e.up.railway.app/patient-dashboard/`

## What's Not Working
- **First patient selection** from the finder still loads the old `demographics.php` dashboard. User must click the patient name in the header to load the SPA.
- The `setPatient()` → `setTimeout(loadCurrentPatient, 200)` auto-redirect we added doesn't trigger reliably. The 200ms delay may be too short (demographics.php hasn't finished calling `setPatient` yet), or `setPatient` is called for the same patient and hits the early-return branch (lines 29-35 of `frame_proxies.js`).

## Root Cause of the Blank Screen
The SPA's OIDC auth flow fails silently when loaded in a **newly created** iframe (first patient selection). It works when loaded in an iframe that **already had a PHP page** loaded (clicking patient name in header re-navigates the existing iframe). The exact browser-level cause is unclear — likely related to session cookie availability or OIDC state management in fresh iframe contexts.

## Key Files Modified

| File | What Changed |
|------|-------------|
| `Dockerfile` | Added COPY for `dynamic_finder.php`, `main_screen.php`, `session_bridge.php`, `finder.html.twig`, `interface/new/` |
| `docker/register-embedded-oauth-client.php` | OAuth client registration (pipe separators for redirect_uri/grant_types, correct scopes, `skip_ehr_launch_authorization_flow=1`) |
| `interface/main/finder/dynamic_finder.php` | Reverted to `demographics.php?set_pid=X` (direct SPA navigation caused blank screen) |
| `interface/main/tabs/js/frame_proxies.js` | Added `setTimeout(loadCurrentPatient, 200)` in `setPatient()` (not working reliably) |
| `interface/main/tabs/js/tabs_view_model.js` | `loadCurrentPatient()` navigates to `/patient-dashboard/` |
| `templates/patient_finder/finder.html.twig` | Reverted to `demographics.php?set_pid=X` |
| `patient-dashboard-spa/src/auth/oidcSettings.ts` | Removed invalid `user/history.rs` scope |

## Database Changes Applied Directly on Railway

```sql
UPDATE oauth_clients SET
  redirect_uri = 'https://openemr-production-f23e.up.railway.app/patient-dashboard/callback|https://patient-dashboard-spa-production.up.railway.app/callback',
  grant_types = 'authorization_code|password',
  scope = 'openid fhirUser offline_access api:fhir api:oemr user/Patient.rs user/AllergyIntolerance.rs user/Condition.rs user/MedicationRequest.rs user/CareTeam.rs user/Encounter.rs user/Practitioner.rs user/Observation.rs',
  is_confidential = 0,
  is_enabled = 1,
  skip_ehr_launch_authorization_flow = 1
WHERE client_id = 'patient-dashboard-spa-prod';

UPDATE globals SET gl_value = 'https://openemr-production-f23e.up.railway.app' WHERE gl_name = 'site_addr_oath';
```

## Next Steps to Fix First-Click Navigation
1. **Debug the `setTimeout` approach** — increase delay or use the iframe `load` event instead of `setTimeout`
2. **Investigate the iframe OIDC issue** — figure out why the OIDC redirect fails in a fresh iframe (check browser Network tab for the `/interface/session_bridge.php` request from the iframe, verify the PHP session cookie is sent)
3. **Alternative approach** — pre-create the "pat" iframe with a blank or lightweight PHP page before navigating to the SPA, so the iframe context is established

## Deploy Commands
```bash
# OpenEMR (from repo root)
railway link --project artistic-flexibility --service openemr --environment production
cd ~/openemr && railway up
```
