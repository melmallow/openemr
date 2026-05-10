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

$_GET['site'] = 'default';
$ignoreAuth = true;
require_once '/var/www/localhost/htdocs/openemr/interface/globals.php';

// The client_id must match VITE_OIDC_EMBEDDED_CLIENT_ID build arg / env var.
$clientId = getenv('VITE_OIDC_EMBEDDED_CLIENT_ID');
if (empty($clientId) || !is_string($clientId)) {
    echo "register-embedded-oauth-client: VITE_OIDC_EMBEDDED_CLIENT_ID not set — skipping.\n";
    exit(0);
}

// Determine the site address for the redirect URI.
$siteAddr = $GLOBALS['site_addr_oath'] ?? '';
if (empty($siteAddr)) {
    $siteAddr = 'https://localhost:9300';
}
$embeddedRedirect = rtrim((string) $siteAddr, '/') . '/patient-dashboard/callback';

// Also support the standalone SPA URL if it differs from the embedded one.
$standaloneRedirect = getenv('PATIENT_DASHBOARD_SPA_URL');
$redirectUri = $embeddedRedirect;
if (!empty($standaloneRedirect) && is_string($standaloneRedirect)) {
    $redirectUri .= '|' . rtrim($standaloneRedirect, '/') . '/callback';
}

$grantTypes = 'authorization_code|password';
$scopes = 'openid fhirUser offline_access api:fhir api:oemr'
    . ' user/Patient.rs user/AllergyIntolerance.rs user/Condition.rs'
    . ' user/MedicationRequest.rs user/CareTeam.rs user/Encounter.rs'
    . ' user/Practitioner.rs user/Observation.rs user/history.rs';

// Check if client already exists.
$existing = sqlQuery("SELECT client_id FROM oauth_clients WHERE client_id = ?", [$clientId]);
if (!empty($existing['client_id'])) {
    // Update redirect_uri, grant_types, scope, and public client flags to ensure they stay current.
    sqlStatement(
        "UPDATE oauth_clients SET redirect_uri = ?, grant_types = ?, scope = ?, is_confidential = 0, is_enabled = 1, skip_ehr_launch_authorization_flow = 1 WHERE client_id = ?",
        [$redirectUri, $grantTypes, $scopes, $clientId]
    );
    echo "register-embedded-oauth-client: updated client_id={$clientId}, redirect_uri={$redirectUri}\n";
    exit(0);
}

sqlStatement(
    "INSERT INTO oauth_clients "
    . "(client_id, client_role, client_name, redirect_uri, grant_types, scope, is_confidential, register_date, site_id, is_enabled, skip_ehr_launch_authorization_flow) "
    . "VALUES (?, 'users', 'Patient Dashboard SPA', ?, ?, ?, 0, NOW(), 'default', 1, 1)",
    [$clientId, $redirectUri, $grantTypes, $scopes]
);

echo "register-embedded-oauth-client: registered client_id={$clientId}, redirect_uri={$redirectUri}\n";
