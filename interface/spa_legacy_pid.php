<?php

/**
 * Resolve numeric patient pid from FHIR Patient.uuid for the patient dashboard SPA.
 *
 * Standard REST /api/patient requires ACL that SMART bearer tokens may not satisfy; this
 * endpoint uses the normal PHP session (established via session_bridge.php) instead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/globals.php';

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Services\PatientService;

header('Content-Type: application/json');

if (!AclMain::aclCheckCore('patients', 'demo')) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit;
}

$uuid = filter_input(INPUT_GET, 'uuid', FILTER_DEFAULT) ?? '';
if (!is_string($uuid) || $uuid === '' || !UuidRegistry::isValidStringUUID($uuid)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid patient uuid']);
    exit;
}

$pid = (new PatientService())->getPidByUuid(UuidRegistry::uuidToBytes($uuid));
if (!is_int($pid) && !is_string($pid)) {
    http_response_code(404);
    echo json_encode(['error' => 'Patient not found']);
    exit;
}

$pidInt = is_int($pid) ? $pid : (int) $pid;
if ($pidInt <= 0) {
    http_response_code(404);
    echo json_encode(['error' => 'Patient not found']);
    exit;
}

echo json_encode(['pid' => (string) $pidInt]);
